<?php

namespace App\Http\Requests\MasterData;

class AdmissionChannelWriteRequest extends MasterDataWriteRequest
{
    public function rules(): array
    {
        return ['channel_name' => $this->uniqueName('admission_channels', 'channel_name', 100)];
    }
}
