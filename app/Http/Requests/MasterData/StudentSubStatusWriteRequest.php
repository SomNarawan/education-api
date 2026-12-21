<?php

namespace App\Http\Requests\MasterData;

use App\Models\StudentSubStatus;

/**
 * The main status is chosen once, on create: moving a sub status would leave
 * its students with one that is not under their own status.
 */
class StudentSubStatusWriteRequest extends MasterDataWriteRequest
{
    public function rules(): array
    {
        $id = $this->recordId();

        if ($id === null) {
            return [
                'student_status_id' => ['required', 'integer', 'exists:student_statuses,id'],
                'sub_status_name' => $this->nameRules($this->integer('student_status_id')),
            ];
        }

        $statusId = StudentSubStatus::query()->whereKey($id)->value('student_status_id');

        return ['sub_status_name' => $this->nameRules((int) $statusId)];
    }

    /** Two main statuses may each have a sub status of the same name. */
    private function nameRules(int $statusId): array
    {
        return [
            'required',
            'string',
            'max:50',
            $this->unique('student_sub_statuses', 'sub_status_name')
                ->where('student_status_id', $statusId),
        ];
    }
}
