<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Dean-set due date for one TG/LB item or one EQ term (TOS + TOQ) in a school year + semester. */
class SubmissionDeadline extends Model
{
    protected $fillable = ['school_year_id', 'semester', 'item', 'due_at', 'set_by'];

    protected $casts = ['due_at' => 'datetime'];

    public function schoolYear()
    {
        return $this->belongsTo(SchoolYear::class);
    }

    public function setter()
    {
        return $this->belongsTo(User::class, 'set_by');
    }
}
