<?php

namespace App\Services\Concerns;

use Illuminate\Database\Eloquent\Builder;

trait SearchesByKeyword
{
    /**
     * @return array<int, string>
     */
    private function words(string $text): array
    {
        return preg_split('/\s+/', trim($text), -1, PREG_SPLIT_NO_EMPTY);
    }

    /**
     * Adds "any of the columns contains the value". `%` and `_` in the value
     * match literally; `!` is the escape character because both MySQL and
     * SQLite accept it in an ESCAPE clause.
     *
     * @param  array<int, string>  $columns
     */
    private function whereAnyLike(Builder $query, array $columns, string $value): Builder
    {
        $pattern = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $value).'%';

        return $query->where(function (Builder $subQuery) use ($columns, $pattern): void {
            foreach ($columns as $column) {
                $subQuery->orWhereRaw("{$column} like ? escape '!'", [$pattern]);
            }
        });
    }
}
