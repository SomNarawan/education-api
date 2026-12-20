<?php

namespace App\Http\Responses;

use App\Services\Syncs\SyncResultDetails;
use Illuminate\Http\Resources\Json\JsonResource;

class SyncResponse extends JsonResource
{
    public function toArray($request): array
    {
        return [
            'id' => $this->id,
            'sync_type' => $this->sync_type,
            'sync_type_name' => $this->whenHas('sync_type_name'),
            'inserted_count' => $this->inserted_count,
            'updated_count' => $this->updated_count,
            'inactivated_count' => $this->inactivated_count,
            'skipped_count' => $this->skipped_count,
            'status' => $this->status,
            'error_message' => $this->error_message,
            // What was updated, what was not and why; null when the type was
            // never synced.
            'result' => $this->status === null ? null : SyncResultDetails::describe(
                (int) $this->sync_type,
                $this->status,
                (int) $this->inserted_count,
                (int) $this->updated_count,
                (int) $this->inactivated_count,
                (int) $this->skipped_count,
                $this->error_message,
            ),
            'created_at' => $this->created_at,
            'created_by' => $this->created_by,
            'updated_at' => $this->updated_at,
            'updated_by' => $this->updated_by,
            'academic_year_results' => $this->when(
                isset($this->academic_year_results),
                $this->academic_year_results,
            ),
            'skip_reasons' => $this->when(
                isset($this->skip_reasons),
                $this->skip_reasons,
            ),
            // Study plan syncs only: whether CMIS had a newer plan.
            'plan_changed' => $this->when(
                isset($this->plan_changed),
                fn () => (bool) $this->plan_changed,
            ),
        ];
    }
}
