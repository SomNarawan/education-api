<?php

namespace App\Database;

/**
 * A migration that removes tables or indexes nothing uses any more, so
 * schema:diff can tell that migrate will drop them.
 */
interface DropsUnusedSchema
{
    /** @return list<string> */
    public function droppedTables(): array;

    /** @return array<string, list<string>> index names by table */
    public function droppedIndexes(): array;
}
