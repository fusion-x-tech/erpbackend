<?php

namespace App\Models;

use App\Traits\HasCreatorActor;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** أرض رجعت من عميل: in_store = في المخزن، sold = اتحجزت في عقد تاني، cancelled = الارتجاع اتلغى */
class AgriLandReturn extends BaseModel
{
    use HasCreatorActor;

    protected $guarded = ['id'];

    protected $casts = [
        'feddan' => 'decimal:3',
        'value' => 'decimal:2',
        'refund_amount' => 'decimal:2',
        'discount' => 'decimal:2',
        'crops' => 'array',
        'closes_contract' => 'boolean',
        'return_date' => 'date',
    ];

    public function contract(): BelongsTo
    {
        return $this->belongsTo(AgriContract::class, 'agri_contract_id')->withoutGlobalScope('branch');
    }

    public function contractPlot(): BelongsTo
    {
        return $this->belongsTo(AgriContractPlot::class, 'agri_contract_plot_id');
    }

    public function location(): BelongsTo
    {
        return $this->belongsTo(AgriLocation::class, 'agri_location_id')->withoutGlobalScope('branch');
    }
}