<?php

namespace App\Http\Requests\MasterData;

class TitleWriteRequest extends MasterDataWriteRequest
{
    private const FIELDS = ['title_abbr_th', 'title_abbr_en', 'title_name_th', 'title_name_en'];

    public function rules(): array
    {
        $rules = [];

        foreach (self::FIELDS as $field) {
            $rules[$field] = $this->uniqueName('titles', $field, 50);
        }

        return $rules;
    }
}
