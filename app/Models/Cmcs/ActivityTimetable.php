<?php

namespace App\Models\Cmcs;

use App\Traits\LogsActivity;
use Illuminate\Database\Eloquent\Model;

class ActivityTimetable extends Model
{
    use LogsActivity;

    protected $table = 'cmcs_activity_timetable';

    protected $fillable = [
        'company_id',
        'branch_id',
        'location_id',
        'activity_id',
        'performed_on',
        'created_by',
    ];

    protected $casts = [
        'performed_on' => 'date',
    ];

    public function location()
    {
        return $this->belongsTo(Location::class);
    }

    public function activity()
    {
        return $this->belongsTo(Activity::class);
    }

    public function scopeForCompany($query, $companyId)
    {
        return $query->where('company_id', $companyId);
    }
}
