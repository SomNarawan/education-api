<?php

namespace App\Http\Controllers\Api;

use App\Models\StudentSubStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\Rule;

class StudentSubStatusController extends MasterDataController
{
    protected string $modelClass = StudentSubStatus::class;

    protected string $nameField = 'sub_status_name';

    protected int $nameMaxLength = 50;

    /**
     * The main status is chosen once, on create: moving a sub status would
     * leave its students with one that is not under their own status.
     */
    protected function writeRules(?int $ignoreId = null): array
    {
        $statusId = $ignoreId === null
            ? request()->integer('student_status_id')
            : StudentSubStatus::query()->whereKey($ignoreId)->value('student_status_id');

        return [
            ...($ignoreId === null
                ? ['student_status_id' => ['required', 'integer', 'exists:student_statuses,id']]
                : []),
            'sub_status_name' => [
                'required',
                'string',
                "max:{$this->nameMaxLength}",
                Rule::unique('student_sub_statuses', 'sub_status_name')
                    ->where('student_status_id', $statusId)
                    ->ignore($ignoreId),
            ],
        ];
    }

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
