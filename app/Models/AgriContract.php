<?php

namespace App\Models;

use App\Traits\HasCreatorActor;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class AgriContract extends BaseModel
{
    use HasCreatorActor;

    protected $guarded = ['id'];

    protected $casts = [
        'start_date' => 'date',
        'first_due_date' => 'date',
        'services_first_due_date' => 'date',
        'budget' => 'decimal:2',
        'paid_amount' => 'decimal:2',
        'crops_total' => 'decimal:2',
        'services_total' => 'decimal:2',
        'services_down_amount' => 'decimal:2',
        'grand_total' => 'decimal:2',
        'returned_total' => 'decimal:2',
        'down_payment_info' => 'array',
        'services_payment_info' => 'array',
        'refund_closes_contract' => 'boolean',
        // بيانات ارتجاع الأرض المفتوح، وnull لو مفيش
        'land_return_info' => 'array',
    ];

    public function customer(): BelongsTo { return $this->belongsTo(Customer::class); }
    public function salesRepresentative(): BelongsTo { return $this->belongsTo(SalesRepresentative::class); }
    public function branch(): BelongsTo { return $this->belongsTo(Branch::class); }
    public function treasury(): BelongsTo { return $this->belongsTo(Treasury::class); }
    public function currency(): BelongsTo { return $this->belongsTo(Currency::class); }

    /** Legacy relation: filled only when the creator is a User. */
    public function createdBy(): BelongsTo { return $this->belongsTo(User::class, 'created_by'); }

    public function plots(): HasMany { return $this->hasMany(AgriContractPlot::class, 'agri_contract_id'); }
    public function crops(): HasMany { return $this->hasMany(AgriContractCrop::class, 'agri_contract_id'); }
    public function services(): HasMany { return $this->hasMany(AgriContractService::class, 'agri_contract_id'); }

    public function installments(): HasMany
    {
        return $this->hasMany(AgriInstallment::class, 'agri_contract_id')->orderBy('sequence');
    }

    public function installmentPayments(): HasMany
    {
        return $this->hasMany(AgriInstallmentPayment::class, 'agri_contract_id');
    }

    public function refundInstallments(): HasMany
    {
        return $this->hasMany(AgriRefundInstallment::class, 'agri_contract_id')->orderBy('sequence');
    }

    /** عقود شغالة ومستنيين منها تحصيل (مش في طريقها للإلغاء) */
    public function scopeCollectible(Builder $query): Builder
    {
        return $query->where($this->qualifyColumn('status'), 'active')->where($this->qualifyColumn('refund_closes_contract'), false);
    }

    public function landReturns(): HasMany
    {
        return $this->hasMany(AgriLandReturn::class, 'agri_contract_id')
            ->latest('return_date')
            ->latest('id');
    }

    public function refunds(): HasMany
    {
        return $this->hasMany(AgriContractRefund::class, 'agri_contract_id')
            ->orderBy('refunded_at')->orderBy('id');
    }
}