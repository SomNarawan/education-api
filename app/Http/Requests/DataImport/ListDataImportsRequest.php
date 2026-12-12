<?php

namespace App\Http\Requests\DataImport;

use Illuminate\Foundation\Http\FormRequest;

class ListDataImportsRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'type' => ['required', 'string', 'max:50', 'exists:import_types,type'],
        ];
    }
}
