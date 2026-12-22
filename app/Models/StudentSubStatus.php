<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The reason under a student status, e.g. ลาออก under พ้นสภาพนิสิต.
 */
class StudentSubStatus extends Model
{
    protected $table = 'student_sub_statuses';

    protected $fillable = [
        'student_status_id',
        'sub_status_name',
        'status',
        'created_by',
        'updated_by',
    ];

    protected $casts = [
        'student_status_id' => 'integer',
    ];

    public function studentStatus(): BelongsTo
    {
        return $this->belongsTo(StudentStatus::class, 'student_status_id');
    }
}
