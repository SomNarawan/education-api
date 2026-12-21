<?php

namespace App\Http\Controllers\Api;

use App\Http\Requests\MasterData\AdmissionChannelWriteRequest;
use App\Models\AdmissionChannel;

class AdmissionChannelController extends MasterDataController
{
    protected string $modelClass = AdmissionChannel::class;

    protected string $nameField = 'channel_name';

    protected string $writeRequestClass = AdmissionChannelWriteRequest::class;
}
