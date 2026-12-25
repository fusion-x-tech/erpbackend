<?php

namespace App\Models;

class AgriContractCrop extends BaseModel
{
    protected $guarded = ['id'];

    protected $casts = [
        'feddan' => 'decimal:3',
        'total_price' => 'decimal:2',
    ];

    public function contract()
    {
        return $this->belongsTo(AgriContract::class, 'agri_contract_id');
    }

    public function plot()
    {
        return $this->belongsTo(AgriContractPlot::class, 'agri_contract_plot_id');
    }

    public function product()
    {
        return $this->belongsTo(Product::class);
    }
}
