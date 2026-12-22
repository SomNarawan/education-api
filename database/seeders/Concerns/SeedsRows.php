<?php

namespace Database\Seeders\Concerns;

use RuntimeException;

trait SeedsRows
{
    /**
     * @return list<array<string, string|int>> the rows of database/data/{$table}.csv
     */
    private function readCsv(string $table): array
    {
        $path = database_path("data/{$table}.csv");
        $handle = fopen($path, 'r');

        if ($handle === false) {
            throw new RuntimeException("Cannot read {$path}");
        }

        $header = fgetcsv($handle, escape: '\\');
        $rows = [];

        while (($values = fgetcsv($handle, escape: '\\')) !== false) {
            $row = array_combine($header, $values);
            $row['id'] = (int) $row['id'];
            $rows[] = $row;
        }

        fclose($handle);

        return $rows;
    }

    private function auditRow(array $row): array
    {
        return [
            ...$row,
            'created_at' => now(),
            'created_by' => 'system',
            'updated_at' => now(),
            'updated_by' => 'system',
        ];
    }
}
