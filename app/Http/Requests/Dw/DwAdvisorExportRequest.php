<?php

namespace App\Http\Requests\Dw;

use Illuminate\Foundation\Http\FormRequest;

class DwAdvisorExportRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'include_cmis' => ['sometimes', 'boolean'],
        ];
    }

    public function includeCmis(): bool
    {
        return $this->boolean('include_cmis', false);
    }
}
