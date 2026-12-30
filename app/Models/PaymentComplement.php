<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** CFDI de pago (REP): liquida, total o en parcialidades, una factura PPD. */
class PaymentComplement extends Model
{
    protected $fillable = [
        'invoice_id', 'fiscal_entity_id', 'client_payment_id', 'issued_by_user_id',
        'facturama_id', 'uuid', 'series', 'folio', 'payment_date', 'payment_form', 'amount',
        'partiality', 'previous_balance', 'remaining_balance', 'status', 'xml_path', 'pdf_path',
        'request_snapshot', 'response_snapshot', 'error_message', 'canceled_at',
    ];

    protected $casts = [
        'payment_date'      => 'date:Y-m-d',
        'amount'            => 'decimal:2',
        'previous_balance'  => 'decimal:2',
        'remaining_balance' => 'decimal:2',
        'request_snapshot'  => 'array',
        'response_snapshot' => 'array',
        'canceled_at'       => 'datetime',
    ];

    public function invoice(): BelongsTo      { return $this->belongsTo(Invoice::class); }
    public function fiscalEntity(): BelongsTo { return $this->belongsTo(FiscalEntity::class); }
    public function payment(): BelongsTo      { return $this->belongsTo(ClientPayment::class, 'client_payment_id'); }
}
