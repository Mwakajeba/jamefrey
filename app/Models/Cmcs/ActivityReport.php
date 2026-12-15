<?php

namespace App\Models\Cmcs;

use App\Models\User;
use App\Traits\LogsActivity;
use Illuminate\Database\Eloquent\Model;

class ActivityReport extends Model
{
    use LogsActivity;

    protected $table = 'cmcs_activity_reports';

    protected $fillable = [
        'company_id',
        'branch_id',
        'location_id',
        'activity_id',
        'report_date',
        'ticked_by',
        'ticked_at',
    ];

    protected $casts = [
        'report_date' => 'date',
        'ticked_at' => 'datetime',
    ];

    public function location()
    {
        return $this->belongsTo(Location::class);
    }

    public function activity()
    {
        return $this->belongsTo(Activity::class);
    }

    public function tickedBy()
    {
        return $this->belongsTo(User::class, 'ticked_by');
    }

    public function scopeForCompany($query, $companyId)
    {
        return $query->where('company_id', $companyId);
    }
}
