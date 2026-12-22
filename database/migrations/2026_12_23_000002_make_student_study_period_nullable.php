<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

/**
 * A student who has left has no study year, semester or period, so the
 * create_students file defines them as nullable. A database built from an
 * older dump has them NOT NULL, which makes saving such a student fail. Does
 * nothing on a new database.
 */
return new class extends Migration
{
    private const COLUMNS = ['study_year', 'study_semester', 'study_period'];

    public function up(): void
    {
        $notNull = collect(Schema::getColumns('students'))
            ->filter(fn (array $column): bool => in_array($column['name'], self::COLUMNS, true) && ! $column['nullable'])
            ->pluck('name');

        if ($notNull->isEmpty()) {
            return;
        }

        Schema::table('students', function ($table) use ($notNull): void {
            foreach ($notNull as $name) {
                $name === 'study_period'
                    ? $table->string($name, 100)->nullable()->change()
                    : $table->integer($name)->nullable()->change();
            }
        });
    }

    /** The create_* file defines the columns as nullable too. */
    public function down(): void {}
};
