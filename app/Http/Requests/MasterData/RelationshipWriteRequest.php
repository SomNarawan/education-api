<?php

namespace App\Http\Requests\MasterData;

class RelationshipWriteRequest extends MasterDataWriteRequest
{
    public function rules(): array
    {
        return ['relationship_name' => $this->uniqueName('relationships', 'relationship_name', 50)];
    }
}
