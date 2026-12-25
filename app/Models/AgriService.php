<?php

namespace App\Models;

class AgriService extends BaseModel
{
    protected $guarded = ['id'];

    protected $casts = [
        'active' => 'boolean',
    ];

    public function contractServices()
    {
        return $this->hasMany(AgriContractService::class, 'agri_service_id');
    }
}
