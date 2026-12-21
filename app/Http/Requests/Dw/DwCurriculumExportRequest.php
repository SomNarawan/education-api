<?php

namespace App\Http\Requests\Dw;

use Illuminate\Foundation\Http\FormRequest;

class DwCurriculumExportRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'include_cmis' => ['sometimes', 'boolean'],
        ];
    }

    public function includeCmis(): bool
    {
        return $this->has('include_cmis')
            ? $this->boolean('include_cmis')
            : true;
    }
}
