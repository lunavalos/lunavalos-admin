<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Una solicitud de descarga masiva al SAT (facturas recibidas). */
class SatDownloadRequest extends Model
{
    protected $fillable = [
        'fiscal_entity_id', 'user_id', 'request_id', 'period_start', 'period_end', 'status', 'packages',
        'attempts', 'cfdis', 'imported', 'repeated', 'message', 'checked_at', 'finished_at',
    ];

    protected $casts = [
        'period_start' => 'datetime',
        'period_end'   => 'datetime',
        'packages'     => 'array',
        'checked_at'   => 'datetime',
        'finished_at'  => 'datetime',
    ];

    public function fiscalEntity(): BelongsTo { return $this->belongsTo(FiscalEntity::class); }
    public function user(): BelongsTo         { return $this->belongsTo(User::class); }
    public function invoices(): HasMany       { return $this->hasMany(ReceivedInvoice::class); }
}
