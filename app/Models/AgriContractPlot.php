<?php

namespace App\Models;

class AgriContractPlot extends BaseModel
{
    protected $guarded = ['id'];

    protected $casts = [
        'feddan' => 'decimal:3',
    ];

    public function contract()
    {
        return $this->belongsTo(AgriContract::class, 'agri_contract_id');
    }

    public function location()
    {
        return $this->belongsTo(AgriLocation::class, 'agri_location_id');
    }

    public function crops()
    {
        return $this->hasMany(AgriContractCrop::class, 'agri_contract_plot_id');
    }
}
