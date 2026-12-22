<?php

namespace App\Http\Controllers\Api;

use App\Http\Requests\MasterData\StudentSubStatusWriteRequest;
use App\Models\StudentSubStatus;
use Illuminate\Database\Eloquent\Model;

class StudentSubStatusController extends MasterDataController
{
    protected string $modelClass = StudentSubStatus::class;

    protected string $nameField = 'sub_status_name';

    protected string $writeRequestClass = StudentSubStatusWriteRequest::class;

    /** @param StudentSubStatus $item */
    protected function responseData(Model $item): array
    {
        return [
            ...parent::responseData($item),
            'student_status_id' => $item->student_status_id,
            'student_status_name' => $item->studentStatus?->status_name,
        ];
    }
}
