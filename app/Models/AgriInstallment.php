<?php

namespace App\Models;

class AgriInstallment extends BaseModel
{
    protected $guarded = ['id'];

    protected $casts = [
        'due_date' => 'date',
        'paid_at' => 'datetime',
        'promised_at' => 'datetime',
        'amount' => 'decimal:2',
        'paid_amount' => 'decimal:2',
        'is_extension' => 'boolean',
    ];

    public function contract()
    {
        return $this->belongsTo(AgriContract::class, 'agri_contract_id');
    }

    public function payments()
    {
        return $this->hasMany(AgriInstallmentPayment::class, 'agri_installment_id')->orderBy('paid_at')->orderBy('id');
    }

    public function remaining(): float
    {
        return round((float) $this->amount - (float) $this->paid_amount, 2);
    }
}
