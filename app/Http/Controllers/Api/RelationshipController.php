<?php

namespace App\Http\Controllers\Api;

use App\Http\Requests\MasterData\RelationshipWriteRequest;
use App\Models\Relationship;

class RelationshipController extends MasterDataController
{
    protected string $modelClass = Relationship::class;

    protected string $nameField = 'relationship_name';

    protected string $writeRequestClass = RelationshipWriteRequest::class;
}
