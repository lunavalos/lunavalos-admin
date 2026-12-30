<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Una persona de un cliente que recibe facturas y/o recibos. */
class ClientContact extends Model
{
    protected $fillable = ['client_id', 'billing_profile_id', 'name', 'email', 'role', 'receives_invoices', 'receives_receipts'];

    protected $attributes = ['receives_invoices' => true, 'receives_receipts' => true];

    protected $casts = ['receives_invoices' => 'boolean', 'receives_receipts' => 'boolean'];

    /** El correo del cliente más sus contactos que reciben recibos, sin repetir. @return string[] */
    public static function receiptRecipientsFor(Client $client): array
    {
        return collect([$client->email])
            ->merge(static::where('client_id', $client->id)->where('receives_receipts', true)->pluck('email'))
            ->filter()->map(fn ($e) => mb_strtolower(trim($e)))->unique()->values()->all();
    }

    public function client(): BelongsTo         { return $this->belongsTo(Client::class); }
    public function billingProfile(): BelongsTo { return $this->belongsTo(ClientBillingProfile::class, 'billing_profile_id')->withTrashed(); }
}
