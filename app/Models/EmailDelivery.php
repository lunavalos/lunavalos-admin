<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Un envío por correo de una factura, complemento o recibo. */
class EmailDelivery extends Model
{
    protected $fillable = ['client_id', 'document_type', 'document_id', 'recipients', 'subject', 'user_id', 'status', 'error'];

    protected $casts = ['recipients' => 'array'];

    public function user(): BelongsTo { return $this->belongsTo(User::class); }
}
