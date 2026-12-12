<?php

namespace App\Database;

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Fluent;
use RuntimeException;

/**
 * A baseline migration for one table.
 *
 * On a database without the table it creates it. On one that already has it
 * (built from a SQL dump, or by the migrations the baseline replaced) it only
 * adds the columns, indexes and foreign keys it lacks. It never changes or
 * drops an existing column, so no data is lost; a column whose type differs
 * from the definition is left as it is.
 *
 * Declare indexes as commands ($table->index(...), ->unique(...)) rather
 * than ->index() on a column, so a missing one can be found by name. Change
 * the schema later with a new, ordinary migration.
 */
abstract class TableMigration extends Migration
{
    protected string $table;

    abstract protected function define(Blueprint $table): void;

    public function up(): void
    {
        if (Schema::hasTable($this->table)) {
            $this->addMissing();
        } else {
            Schema::create($this->table, fn (Blueprint $table) => $this->define($table));
        }
    }

    public function down(): void
    {
        Schema::dropIfExists($this->table);
    }

    /** created_at/created_by/updated_at/updated_by, as most tables have them. */
    protected function auditColumns(Blueprint $table, int $actorLength = 150): void
    {
        $table->timestamp('created_at');
        $table->string('created_by', $actorLength);
        $table->timestamp('updated_at');
        $table->string('updated_by', $actorLength);
    }

    public function tableName(): string
    {
        return $this->table;
    }

    /**
     * The table as defined, without touching the database. `$as` builds the
     * same definition under another table name (used by schema:diff).
     */
    public function definition(?string $as = null): Blueprint
    {
        return new Blueprint(
            Schema::getConnection(),
            $as ?? $this->table,
            fn (Blueprint $table) => $this->define($table),
        );
    }

    private function addMissing(): void
    {
        $definition = $this->definition();

        $existingColumns = Schema::getColumnListing($this->table);
        $missingColumns = array_filter(
            $definition->getColumns(),
            fn (Fluent $column) => ! in_array($column->name, $existingColumns, true),
        );

        $existingIndexes = array_column(Schema::getIndexes($this->table), 'name');
        $existingForeignKeys = array_column(Schema::getForeignKeys($this->table), 'name');
        $missingIndexes = [];
        $missingForeignKeys = [];

        foreach ($definition->getCommands() as $command) {
            if (in_array($command->name, ['index', 'unique'], true) && ! in_array($command->index, $existingIndexes, true)) {
                $missingIndexes[] = $command;
            }

            if ($command->name === 'foreign' && ! in_array($command->index, $existingForeignKeys, true)) {
                $missingForeignKeys[] = $command;
            }
        }

        if ($missingColumns !== [] || $missingIndexes !== []) {
            Schema::table($this->table, function (Blueprint $table) use ($missingColumns, $missingIndexes) {
                foreach ($missingColumns as $column) {
                    $attributes = $column->getAttributes();
                    $table->addColumn($attributes['type'], $attributes['name'], Arr::except($attributes, ['type', 'name']));
                }

                foreach ($missingIndexes as $index) {
                    $table->{$index->name}($index->columns, $index->index);
                }
            });
        }

        foreach ($missingForeignKeys as $foreign) {
            $this->addForeignKey($foreign);
        }
    }

    /** Adds a foreign key, first refusing if existing rows would break it. */
    private function addForeignKey(Fluent $foreign): void
    {
        $column = $foreign->columns[0];
        $orphans = DB::table($this->table)
            ->whereNotNull($column)
            ->whereNotIn($column, DB::table($foreign->on)->select($foreign->references))
            ->count();

        if ($orphans > 0) {
            throw new RuntimeException(
                "{$orphans} rows of {$this->table}.{$column} point to {$foreign->on} rows that do not exist. Fix or delete them before migrating."
            );
        }

        Schema::table($this->table, function (Blueprint $table) use ($foreign) {
            $table->foreign($foreign->columns, $foreign->index)
                ->references($foreign->references)
                ->on($foreign->on);
        });
    }
}
