<?php

namespace App\Http\Controllers\Api;

use App\Models\StudentStatus;
use Illuminate\Database\Eloquent\Model;

class StudentStatusController extends MasterDataController
{
    protected string $modelClass = StudentStatus::class;

    protected string $nameField = 'status_name';

    protected int $nameMaxLength = 50;

    /** A fixed list: the table has no status or audit columns. */
    protected function responseData(Model $item): array
    {
        return $item->only(['id', 'status_name']);
    }
}
