<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** قسط استرجاع: مبلغ الشركة هترده للعميل في معاد محدد */
class AgriRefundInstallment extends BaseModel
{
    public const OPEN = ['pending', 'partial'];

    protected $guarded = ['id'];

    protected $casts = [
        'due_date' => 'date',
        'paid_at' => 'datetime',
        'amount' => 'decimal:2',
        'paid_amount' => 'decimal:2',
    ];

    public function contract(): BelongsTo
    {
        return $this->belongsTo(AgriContract::class, 'agri_contract_id');
    }

    public function refunds(): HasMany
    {
        return $this->hasMany(AgriContractRefund::class, 'agri_refund_installment_id')->orderBy('id');
    }

    public function remaining(): float
    {
        return round((float) $this->amount - (float) $this->paid_amount, 2);
    }
}
