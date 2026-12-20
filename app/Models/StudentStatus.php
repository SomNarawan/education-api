<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class StudentStatus extends Model
{
    protected $table = 'student_statuses';

    public $timestamps = false;

    protected $fillable = [
        'status_name',
    ];
}
