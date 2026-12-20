<?php

namespace App\Http\Requests\Dw;

use Illuminate\Foundation\Http\FormRequest;

class DwIncrementalExportRequest extends FormRequest
{
    public function rules(): array
    {
        $maxPerPage = max(1, (int) config('dw_api.max_per_page', 500));

        return [
            'after_id' => ['sometimes', 'integer', 'min:0'],
            'per_page' => ['sometimes', 'integer', 'min:1', "max:{$maxPerPage}"],
            'updated_since' => ['sometimes', 'date'],
            'include_deleted' => ['sometimes', 'boolean'],
        ];
    }

    public function afterId(): int
    {
        return $this->integer('after_id', 0);
    }

    public function perPage(): int
    {
        return $this->integer('per_page', (int) config('dw_api.default_per_page', 200));
    }

    public function updatedSince(): ?string
    {
        $value = $this->validated('updated_since');

        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }

    public function includeDeleted(): bool
    {
        return $this->has('include_deleted')
            ? $this->boolean('include_deleted')
            : true;
    }
}
