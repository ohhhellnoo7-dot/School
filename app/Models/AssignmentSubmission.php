<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AssignmentSubmission extends Model
{
    protected $fillable = ['student_id', 'pdf', 'filename'];
    protected $hidden = ['pdf'];

    public function student()
    {
        return $this->belongsTo(Student::class);
    }
}
