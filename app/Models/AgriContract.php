<?php

namespace App\Models;

class AgriContract extends BaseModel
{
    protected $guarded = ['id'];

    protected $casts = [
        'start_date' => 'date',
        'budget' => 'decimal:2',
        'paid_amount' => 'decimal:2',
        'crops_total' => 'decimal:2',
        'services_total' => 'decimal:2',
        'grand_total' => 'decimal:2',
    ];

    public function customer()
    {
        return $this->belongsTo(Customer::class);
    }

    public function salesRepresentative()
    {
        return $this->belongsTo(SalesRepresentative::class);
    }

    public function branch()
    {
        return $this->belongsTo(Branch::class);
    }

    public function treasury()
    {
        return $this->belongsTo(Treasury::class);
    }

    public function currency()
    {
        return $this->belongsTo(Currency::class);
    }

    public function plots()
    {
        return $this->hasMany(AgriContractPlot::class, 'agri_contract_id');
    }

    public function crops()
    {
        return $this->hasMany(AgriContractCrop::class, 'agri_contract_id');
    }

    public function services()
    {
        return $this->hasMany(AgriContractService::class, 'agri_contract_id');
    }

    public function installments()
    {
        return $this->hasMany(AgriInstallment::class, 'agri_contract_id')->orderBy('sequence');
    }

    public function refunds()
    {
        return $this->hasMany(AgriContractRefund::class, 'agri_contract_id')->orderBy('refunded_at')->orderBy('id');
    }
}
