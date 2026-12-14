<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Daily submission-compliance counts per program and section (see `compliance:snapshot`). */
class ComplianceSnapshot extends Model
{
    protected $fillable = [
        'snapshot_date', 'school_year_id', 'semester', 'program', 'section',
        'required', 'on_time', 'late', 'not_submitted', 'not_yet_due',
    ];

    protected $casts = ['snapshot_date' => 'date'];
}
