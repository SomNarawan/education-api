<?php

namespace App\Http\Requests;

use App\Constants\Status;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** Turning a record (a high school or master data) on or off. */
class UpdateStatusRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'status' => [
                'required',
                'string',
                Rule::in(Status::activeStatuses()),
            ],
        ];
    }
}
