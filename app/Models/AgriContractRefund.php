<?php

namespace App\Models;
use App\Traits\HasCreatorActor;
class AgriContractRefund extends BaseModel
{
    use HasCreatorActor;
    protected $guarded = ['id'];

    protected $casts = [
        'amount' => 'decimal:2',
        'refunded_at' => 'datetime',
        'cheque_date' => 'date',
    ];

    public function contract()
    {
        return $this->belongsTo(AgriContract::class, 'agri_contract_id');
    }

    public function refundInstallment()
    {
        return $this->belongsTo(AgriRefundInstallment::class, 'agri_refund_installment_id');
    }

    public function treasury()
    {
        return $this->belongsTo(Treasury::class);
    }

    public function createdBy()
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
