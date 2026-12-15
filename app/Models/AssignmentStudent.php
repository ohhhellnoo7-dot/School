<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AssignmentStudent extends Model
{
    public $timestamps = false;

    protected $guarded = [];

    public function student()
    {
        return $this->belongsTo(Student::class);
    }
}
