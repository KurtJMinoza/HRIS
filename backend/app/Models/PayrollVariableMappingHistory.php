<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PayrollVariableMappingHistory extends Model
{
    public $timestamps = false;

    protected $table = 'payroll_variable_mapping_history';

    protected $fillable = [
        'accounting_component_id',
        'action',
        'previous_variables',
        'new_variables',
        'changed_by',
        'changed_at',
    ];

    protected $casts = [
        'previous_variables' => 'array',
        'new_variables' => 'array',
        'changed_at' => 'datetime',
    ];

    public function accountingComponent(): BelongsTo
    {
        return $this->belongsTo(AccountingComponent::class);
    }

    public function changedByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'changed_by');
    }
}
