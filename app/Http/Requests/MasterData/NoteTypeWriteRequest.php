<?php

namespace App\Http\Requests\MasterData;

class NoteTypeWriteRequest extends MasterDataWriteRequest
{
    public function rules(): array
    {
        return ['note' => $this->uniqueName('note_types', 'note', 255)];
    }
}
