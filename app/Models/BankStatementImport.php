<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class BankStatementImport extends Model
{
    protected $fillable = [
        'bank_account_id',
        'user_id',
        'file_name',
        'format',
        'period_start',
        'period_end',
        'opening_balance',
        'closing_balance',
        'rows_read',
        'rows_imported',
        'rows_duplicated',
        'warnings',
        'undone_at',
    ];

    protected $casts = [
        'period_start'    => 'date:Y-m-d',
        'period_end'      => 'date:Y-m-d',
        'opening_balance' => 'decimal:2',
        'closing_balance' => 'decimal:2',
        'warnings'        => 'array',
        'undone_at'       => 'datetime',
    ];

    public function bankAccount(): BelongsTo
    {
        return $this->belongsTo(BankAccount::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function movements(): HasMany
    {
        return $this->hasMany(BankMovement::class);
    }
}
