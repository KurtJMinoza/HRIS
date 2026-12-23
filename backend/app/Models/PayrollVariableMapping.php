<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PayrollVariableMapping extends Model
{
    protected $fillable = [
        'accounting_component_id',
        'variable_code',
        'aggregation_method',
        'is_active',
    ];

    protected $casts = [
        'is_active' => 'boolean',
    ];

    public function accountingComponent(): BelongsTo
    {
        return $this->belongsTo(AccountingComponent::class);
    }
}
