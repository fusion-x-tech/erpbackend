<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;

class AgriLocation extends BaseModel
{
    protected $guarded = ['id'];

    protected $casts = [
        'active' => 'boolean',
        'total_feddan' => 'decimal:3',
    ];

    protected static function booted(): void
    {
        parent::booted();
        // أرض من غير فرع تبقى مشتركة لكل فروع الشركة
        static::addGlobalScope('branch', function (Builder $builder): void {
            $user = auth()->user();
            $branchId = $user?->branch_id ?: (app()->bound('currentBranchId') ? app('currentBranchId') : null);
            if ($user && !static::userHasAllBranchAccess($user) && $branchId) {
                $column = $builder->getModel()->qualifyColumn('branch_id');
                $builder->where(fn (Builder $q) => $q->where($column, (int) $branchId)->orWhereNull($column));
            }
        });
    }

    public function branch()
    {
        return $this->belongsTo(Branch::class);
    }

    public function plots()
    {
        return $this->hasMany(AgriContractPlot::class, 'agri_location_id');
    }

    /** مخزن الأرض: قطع رجعت من العملاء ولسه متحجزتش تاني */
    public function storedReturns()
    {
        return $this->hasMany(AgriLandReturn::class, 'agri_location_id')->where('status', 'in_store')->latest('id');
    }

    /** Plots held by active contracts of any branch: land booked elsewhere is still booked. Returned plots are free. */
    public function activePlots()
    {
        return $this->plots()->whereNull('returned_at')
            ->whereHas('contract', fn ($q) => $q->withoutGlobalScope('branch')->where('status', 'active'));
    }

    /** Feddans reserved by active (non-cancelled) contracts. */
    public function usedFeddan(): float
    {
        return (float) $this->activePlots()->sum('feddan');
    }

    public function availableFeddan(): float
    {
        return round((float) $this->total_feddan - $this->usedFeddan(), 3);
    }
}