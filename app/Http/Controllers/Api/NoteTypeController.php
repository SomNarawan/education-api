<?php

namespace App\Http\Controllers\Api;

use App\Http\Requests\MasterData\NoteTypeWriteRequest;
use App\Models\NoteType;

class NoteTypeController extends MasterDataController
{
    protected string $modelClass = NoteType::class;

    protected string $nameField = 'note';

    protected string $writeRequestClass = NoteTypeWriteRequest::class;
}
