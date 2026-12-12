<?php

namespace App\Console\Commands;

use App\Database\DropsUnusedSchema;
use App\Database\TableMigration;
use Illuminate\Console\Command;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use ReflectionProperty;

/**
 * Compares the database with the tables the migrations define.
 *
 * Each difference is shown with what `php artisan migrate` does about it:
 * what is missing is added and the unused tables and indexes listed in a
 * DropsUnusedSchema migration are dropped, but anything else (an extra table,
 * column, index or foreign key, or a column whose type, nullability, default
 * or collation differs) stays as it is and needs a decision. Exits with 1
 * when such a difference remains.
 *
 * Column details come from building each defined table, columns only, as an
 * empty temporary table named schema_diff_tmp_N in the same database, so the
 * comparison uses the server's own types and defaults; it is dropped again
 * at once. Nothing else is changed.
 */
class SchemaDiff extends Command
{
    protected $signature = 'schema:diff';

    protected $description = 'Compare the database with the tables the migrations define';

    private const TEMP_PREFIX = 'schema_diff_tmp_';

    /** @var list<array{table: string, sign: string, text: string, fixed: bool}> */
    private array $differences = [];

    public function handle(): int
    {
        [$definitions, $droppedTables, $droppedIndexes] = $this->readMigrations();
        $existingTables = $this->existingTables();

        foreach ($definitions as $table => $migration) {
            if (! in_array($table, $existingTables, true)) {
                $this->note($table, '+', 'table is missing', true);

                continue;
            }

            $this->compareColumns($migration);
            $this->compareIndexes($migration, $droppedIndexes[$table] ?? []);
            $this->compareForeignKeys($migration);
        }

        foreach (array_diff($existingTables, array_keys($definitions), ['migrations']) as $table) {
            in_array($table, $droppedTables, true)
                ? $this->note($table, 'x', 'unused table, migrate drops it', true)
                : $this->note($table, '-', 'table has no migration', false);
        }

        return $this->report();
    }

    /**
     * @return array{0: array<string, TableMigration>, 1: list<string>, 2: array<string, list<string>>}
     */
    private function readMigrations(): array
    {
        $definitions = [];
        $droppedTables = [];
        $droppedIndexes = [];
        $files = glob(database_path('migrations/*.php')) ?: [];
        sort($files);

        foreach ($files as $file) {
            $migration = require $file;

            if ($migration instanceof TableMigration) {
                $definitions[$migration->tableName()] = $migration;
            }

            if ($migration instanceof DropsUnusedSchema) {
                $droppedTables = [...$droppedTables, ...$migration->droppedTables()];
                $droppedIndexes = array_merge_recursive($droppedIndexes, $migration->droppedIndexes());
            }
        }

        return [$definitions, $droppedTables, $droppedIndexes];
    }

    /** @return list<string> */
    private function existingTables(): array
    {
        $tables = Schema::getTableListing(Schema::getCurrentSchemaName(), schemaQualified: false);

        return array_values(array_filter(
            $tables,
            fn (string $table) => ! str_starts_with($table, self::TEMP_PREFIX),
        ));
    }

    private function compareColumns(TableMigration $migration): void
    {
        $table = $migration->tableName();
        $expected = $this->keyByName($this->definedColumns($migration));
        $actual = $this->keyByName(Schema::getColumns($table));

        foreach ($expected as $name => $column) {
            if (! isset($actual[$name])) {
                $this->note($table, '+', "column {$name} {$column['type']} is missing", true);

                continue;
            }

            $changes = [];

            foreach (['type', 'nullable', 'default', 'auto_increment', 'collation'] as $attribute) {
                if ($column[$attribute] !== $actual[$name][$attribute]) {
                    $changes[] = sprintf(
                        '%s is %s, migration says %s',
                        $attribute,
                        $this->show($actual[$name][$attribute]),
                        $this->show($column[$attribute]),
                    );
                }
            }

            if ($changes !== []) {
                $this->note($table, '~', "column {$name}: ".implode('; ', $changes), false);
            }
        }

        foreach (array_diff_key($actual, $expected) as $name => $column) {
            $this->note($table, '-', "column {$name} {$column['type']} has no migration", false);
        }
    }

    /**
     * The defined columns as the server reports them, read from an empty
     * copy of the table built from the definition (columns only).
     */
    private function definedColumns(TableMigration $migration): array
    {
        $temporary = self::TEMP_PREFIX.substr(md5($migration->tableName()), 0, 8);
        $blueprint = $migration->definition($temporary);

        // Keep the columns only: index and foreign key names are unique per
        // database on some servers and would clash with the real table's.
        (new ReflectionProperty(Blueprint::class, 'commands'))->setValue($blueprint, []);
        $blueprint->create();

        Schema::dropIfExists($temporary);

        try {
            $blueprint->build();

            return Schema::getColumns($temporary);
        } finally {
            Schema::dropIfExists($temporary);
        }
    }

    /** @param  list<string>  $dropped */
    private function compareIndexes(TableMigration $migration, array $dropped): void
    {
        $table = $migration->tableName();
        $expected = $this->definedIndexes($migration->definition());
        $actual = [];

        // The primary key goes by its flag: SQLite names it sqlite_autoindex_*.
        foreach (Schema::getIndexes($table) as $index) {
            $actual[$index['primary'] ? 'primary' : strtolower($index['name'])] = $index;
        }

        foreach ($expected as $name => $index) {
            $columns = implode(', ', $index['columns']);

            if (! isset($actual[$name])) {
                $this->note($table, '+', "{$index['kind']} {$name} ({$columns}) is missing", true);
            } elseif ($actual[$name]['columns'] !== $index['columns'] || (bool) $actual[$name]['unique'] !== $index['unique']) {
                $this->note($table, '~', sprintf(
                    'index %s is %s(%s), migration says %s(%s)',
                    $name,
                    $actual[$name]['unique'] ? 'unique ' : '',
                    implode(', ', $actual[$name]['columns']),
                    $index['unique'] ? 'unique ' : '',
                    $columns,
                ), false);
            }
        }

        $dropped = array_map('strtolower', $dropped);

        // MySQL adds an index named after a foreign key whose column has no
        // index of its own; it comes with the foreign key, not as an extra.
        $foreignKeyIndexes = [];

        foreach ($migration->definition()->getCommands() as $command) {
            if ($command->name === 'foreign') {
                $foreignKeyIndexes[strtolower($command->index)] = (array) $command->columns;
            }
        }

        foreach (array_diff_key($actual, $expected) as $name => $index) {
            if (($foreignKeyIndexes[$name] ?? null) === $index['columns']) {
                continue;
            }

            $columns = implode(', ', $index['columns']);
            in_array($name, $dropped, true)
                ? $this->note($table, 'x', "index {$index['name']} ({$columns}) is unused, migrate drops it", true)
                : $this->note($table, '-', "index {$index['name']} ({$columns}) has no migration", false);
        }
    }

    /**
     * Indexes by lower-case name: declared ones, plus the primary key of an
     * auto-increment or ->primary() column.
     *
     * @return array<string, array{kind: string, columns: list<string>, unique: bool}>
     */
    private function definedIndexes(Blueprint $definition): array
    {
        $indexes = [];

        foreach ($definition->getColumns() as $column) {
            if ($column->autoIncrement || $column->primary) {
                $indexes['primary'] = ['kind' => 'primary key', 'columns' => [$column->name], 'unique' => true];
            }
        }

        foreach ($definition->getCommands() as $command) {
            $kind = match ($command->name) {
                'primary' => 'primary key',
                'unique' => 'unique index',
                'index' => 'index',
                default => null,
            };

            if ($kind !== null) {
                $name = $command->name === 'primary' ? 'primary' : strtolower($command->index);
                $indexes[$name] = ['kind' => $kind, 'columns' => (array) $command->columns, 'unique' => $command->name !== 'index'];
            }
        }

        return $indexes;
    }

    /**
     * Foreign keys are matched by what they link (some servers keep no
     * names), and reported by the defined name.
     */
    private function compareForeignKeys(TableMigration $migration): void
    {
        $table = $migration->tableName();
        $signature = fn (array $columns, string $on, array $references) => implode(',', $columns).'>'.$on.'.'.implode(',', $references);
        $expected = [];
        $actual = [];

        foreach ($migration->definition()->getCommands() as $command) {
            if ($command->name === 'foreign') {
                $expected[$signature((array) $command->columns, $command->on, (array) $command->references)] = $command;
            }
        }

        foreach (Schema::getForeignKeys($table) as $key) {
            $actual[$signature($key['columns'], $key['foreign_table'], $key['foreign_columns'])] = $key;
        }

        foreach (array_diff_key($expected, $actual) as $link => $command) {
            $this->note($table, '+', "foreign key {$command->index} ({$link}) is missing", true);
        }

        foreach (array_diff_key($actual, $expected) as $link => $key) {
            $this->note($table, '-', 'foreign key '.($key['name'] ?? '').' ('.$link.') has no migration', false);
        }
    }

    private function note(string $table, string $sign, string $text, bool $fixed): void
    {
        $this->differences[] = compact('table', 'sign', 'text', 'fixed');
    }

    private function report(): int
    {
        if ($this->differences === []) {
            $this->info('The database matches the migrations.');

            return self::SUCCESS;
        }

        $this->line('<fg=green>+</> migrate adds   <fg=yellow>x</> migrate drops   <fg=red>-</> extra, kept   <fg=red>~</> different, kept');

        foreach (collect($this->differences)->groupBy('table') as $table => $differences) {
            $this->newLine();
            $this->line("<options=bold>{$table}</>");

            foreach ($differences as $difference) {
                $color = $difference['fixed'] ? ($difference['sign'] === '+' ? 'green' : 'yellow') : 'red';
                $this->line("  <fg={$color}>{$difference['sign']}</> {$difference['text']}");
            }
        }

        $remaining = collect($this->differences)->where('fixed', false)->count();
        $fixed = count($this->differences) - $remaining;

        $this->newLine();
        $this->line("{$fixed} difference(s) that migrate fixes.");

        if ($remaining === 0) {
            $this->info('Nothing remains after migrate.');

            return self::SUCCESS;
        }

        $this->warn("{$remaining} difference(s) remain after migrate and need a decision.");

        return self::FAILURE;
    }

    /** @return array<string, array<string, mixed>> */
    private function keyByName(array $items): array
    {
        return collect($items)->keyBy('name')->all();
    }

    private function show(mixed $value): string
    {
        return match (true) {
            $value === null => 'null',
            is_bool($value) => $value ? 'yes' : 'no',
            default => (string) $value,
        };
    }
}
