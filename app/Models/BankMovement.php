<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class BankMovement extends Model
{
    protected $fillable = [
        'bank_account_id',
        'bank_statement_import_id',
        'date',
        'reference',
        'description',
        'flow',
        'amount',
        'balance',
        'fingerprint',
        'counterparty_name',
        'counterparty_account',
        'counterparty_rfc',
        'client_id',
        'suggested_client_payment_id',
        'suggestion_reason',
        'reconciliation_status',
        'reconciled_by_user_id',
        'reconciled_at',
        'raw',
    ];

    protected $attributes = [
        'reconciliation_status' => 'pendiente',
    ];

    protected $casts = [
        'date'          => 'date:Y-m-d',
        'amount'        => 'decimal:2',
        'balance'       => 'decimal:2',
        'raw'           => 'array',
        'reconciled_at' => 'datetime',
    ];

    public const STATUSES = ['pendiente', 'conciliado', 'ignorado'];

    public function bankAccount(): BelongsTo
    {
        return $this->belongsTo(BankAccount::class);
    }

    public function statementImport(): BelongsTo
    {
        return $this->belongsTo(BankStatementImport::class, 'bank_statement_import_id');
    }

    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    public function suggestedPayment(): BelongsTo
    {
        return $this->belongsTo(ClientPayment::class, 'suggested_client_payment_id');
    }

    public function reconciledBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reconciled_by_user_id');
    }

    /** Las facturas de proveedor que este retiro pagó. */
    public function receivedInvoices(): BelongsToMany
    {
        return $this->belongsToMany(ReceivedInvoice::class, 'bank_movement_received_invoice')->withPivot('user_id')->withTimestamps();
    }

    /** Los pagos de cobranza que este depósito liquidó. */
    public function payments(): BelongsToMany
    {
        return $this->belongsToMany(ClientPayment::class, 'bank_movement_client_payment')
            ->withPivot('previous_state')
            ->withTimestamps();
    }
}
