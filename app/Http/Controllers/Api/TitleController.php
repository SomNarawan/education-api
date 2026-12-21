<?php

namespace App\Http\Controllers\Api;

use App\Http\Requests\MasterData\TitleWriteRequest;
use App\Http\Responses\TitleResponse;
use App\Models\Title;
use Illuminate\Database\Eloquent\Model;

class TitleController extends MasterDataController
{
    protected string $modelClass = Title::class;

    protected string $nameField = 'title_name_th';

    protected string $writeRequestClass = TitleWriteRequest::class;

    protected function responseData(Model $item): array
    {
        return (new TitleResponse($item))->resolve();
    }
}
