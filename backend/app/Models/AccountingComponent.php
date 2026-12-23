<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class AccountingComponent extends Model
{
    public const ENTRY_DEBIT = 'debit';

    public const ENTRY_CREDIT = 'credit';

    protected $fillable = [
        'sort_order',
        'slug',
        'label',
        'description',
        'entry_type',
        'is_active',
    ];

    protected $casts = [
        'is_active' => 'boolean',
    ];

    public function variableMappings(): HasMany
    {
        return $this->hasMany(PayrollVariableMapping::class);
    }

    public function mappingHistory(): HasMany
    {
        return $this->hasMany(PayrollVariableMappingHistory::class);
    }
}
