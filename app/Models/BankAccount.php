<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class BankAccount extends Model
{
    protected $fillable = [
        'fiscal_entity_id',
        'bank',
        'alias',
        'account_number',
        'clabe',
        'currency',
        'is_active',
    ];

    protected $attributes = [
        'is_active' => true,
    ];

    protected $casts = [
        'is_active' => 'boolean',
    ];

    public function fiscalEntity(): BelongsTo
    {
        return $this->belongsTo(FiscalEntity::class);
    }

    public function imports(): HasMany
    {
        return $this->hasMany(BankStatementImport::class);
    }

    public function movements(): HasMany
    {
        return $this->hasMany(BankMovement::class);
    }
}
