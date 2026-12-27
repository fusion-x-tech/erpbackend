<?php

namespace App\Models;
use App\Traits\HasCreatorActor; 
class AgriInstallmentPayment extends BaseModel
{

use HasCreatorActor;

    protected $guarded = ['id'];

    protected $casts = [
        'paid_at' => 'datetime',
        'amount' => 'decimal:2',
    ];

    public function contract()
    {
        return $this->belongsTo(AgriContract::class, 'agri_contract_id');
    }

    public function installment()
    {
        return $this->belongsTo(AgriInstallment::class, 'agri_installment_id');
    }

    public function createdBy()
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
