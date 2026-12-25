<?php

namespace App\Models;

class AgriContractService extends BaseModel
{
    protected $guarded = ['id'];

    protected $casts = [
        'price' => 'decimal:2',
    ];

    public function contract()
    {
        return $this->belongsTo(AgriContract::class, 'agri_contract_id');
    }

    public function service()
    {
        return $this->belongsTo(AgriService::class, 'agri_service_id');
    }
}
