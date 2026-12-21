<?php

namespace App\Http\Requests\MasterData;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Unique;

/** Adding or editing a master data record. */
abstract class MasterDataWriteRequest extends FormRequest
{
    /** @return list<mixed> */
    protected function uniqueName(string $table, string $field, int $maxLength): array
    {
        return ['required', 'string', "max:{$maxLength}", $this->unique($table, $field)];
    }

    /** Unique in the table, apart from the record being edited. */
    protected function unique(string $table, string $field): Unique
    {
        return Rule::unique($table, $field)->ignore($this->recordId());
    }

    /** The record being edited, or null when adding one. */
    protected function recordId(): ?int
    {
        $id = $this->route('id');

        return $id === null ? null : (int) $id;
    }
}
