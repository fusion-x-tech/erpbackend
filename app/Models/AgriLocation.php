<?php

namespace App\Models;

class AgriLocation extends BaseModel
{
    protected $guarded = ['id'];

    protected $casts = [
        'active' => 'boolean',
        'total_feddan' => 'decimal:3',
    ];

    public function branch()
    {
        return $this->belongsTo(Branch::class);
    }

    public function plots()
    {
        return $this->hasMany(AgriContractPlot::class, 'agri_location_id');
    }

    /** Feddans reserved by active (non-cancelled) contracts. */
    public function usedFeddan(): float
    {
        return (float) $this->plots()
            ->whereHas('contract', fn ($q) => $q->where('status', 'active'))
            ->sum('feddan');
    }

    public function availableFeddan(): float
    {
        return round((float) $this->total_feddan - $this->usedFeddan(), 3);
    }
}
