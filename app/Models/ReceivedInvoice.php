<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/** Factura de un proveedor a uno de los emisores propios. */
class ReceivedInvoice extends Model
{
    protected $fillable = [
        'fiscal_entity_id', 'sat_download_request_id', 'uuid', 'cfdi_type', 'series', 'folio', 'issued_at',
        'issuer_rfc', 'issuer_name', 'issuer_regime', 'receiver_rfc', 'cfdi_use', 'payment_method',
        'payment_form', 'currency', 'exchange_rate', 'subtotal', 'discount', 'taxes', 'retentions', 'total',
        'concept', 'source', 'xml_path', 'match_status',
    ];

    protected $casts = [
        'issued_at'     => 'datetime',
        'exchange_rate' => 'decimal:6',
        'subtotal'      => 'decimal:2',
        'discount'      => 'decimal:2',
        'taxes'         => 'decimal:2',
        'retentions'    => 'decimal:2',
        'total'         => 'decimal:2',
    ];

    public function fiscalEntity(): BelongsTo { return $this->belongsTo(FiscalEntity::class); }

    /** Los retiros del banco con que se pagó. */
    public function bankMovements(): BelongsToMany
    {
        return $this->belongsToMany(BankMovement::class, 'bank_movement_received_invoice')->withPivot('user_id')->withTimestamps();
    }
}
