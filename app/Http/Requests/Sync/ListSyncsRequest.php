<?php

namespace App\Http\Requests\Sync;

use App\Constants\Status;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ListSyncsRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'sync_type' => ['nullable', 'integer', 'min:1'],
            'status' => ['nullable', 'string', Rule::in(Status::syncStatuses())],
        ];
    }
}
