<?php

namespace App\Models\Cmcs;

use App\Traits\LogsActivity;
use Illuminate\Database\Eloquent\Model;
use Vinkla\Hashids\Facades\Hashids;

class Activity extends Model
{
    use LogsActivity;

    protected $table = 'cmcs_activities';

    protected $fillable = [
        'company_id',
        'branch_id',
        'created_by',
        'code',
        'description',
        'unit_price',
        'unit_cost',
    ];

    protected $casts = [
        'unit_price' => 'decimal:2',
        'unit_cost' => 'decimal:2',
    ];

    public function company()
    {
        return $this->belongsTo(\App\Models\Company::class);
    }

    public function locations()
    {
        return $this->belongsToMany(Location::class, 'cmcs_location_activities', 'activity_id', 'location_id')
            ->withPivot(['frequency_per_month', 'distance_metres'])
            ->withTimestamps();
    }

    public function scopeForCompany($query, $companyId)
    {
        return $query->where('company_id', $companyId);
    }

    public function getEncodedIdAttribute()
    {
        return Hashids::encode($this->id);
    }
}
