<?php

namespace App\Models\Cmcs;

use App\Traits\LogsActivity;
use Illuminate\Database\Eloquent\Model;
use Vinkla\Hashids\Facades\Hashids;

class Location extends Model
{
    use LogsActivity;

    protected $table = 'cmcs_locations';

    protected $fillable = [
        'company_id',
        'branch_id',
        'created_by',
        'name',
    ];

    protected static function booted(): void
    {
        static::addGlobalScope('id_asc', function ($query) {
            $query->orderBy($query->getModel()->getQualifiedKeyName());
        });
    }

    public function activities()
    {
        return $this->belongsToMany(Activity::class, 'cmcs_location_activities', 'location_id', 'activity_id')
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
