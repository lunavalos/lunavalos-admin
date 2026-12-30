<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Una de las empresas (razón social) con que un cliente factura y paga. */
class ClientBillingProfile extends Model
{
    protected $fillable = [
        'client_id', 'name', 'legal_name', 'rfc', 'tax_regime', 'cfdi_use', 'tax_zip_code', 'email', 'share_amount', 'is_active',
    ];

    protected $attributes = ['is_active' => true, 'cfdi_use' => 'G03'];

    protected $casts = [
        'share_amount' => 'decimal:2',
        'is_active'    => 'boolean',
    ];

    public function client(): BelongsTo   { return $this->belongsTo(Client::class); }
    public function payments(): HasMany   { return $this->hasMany(ClientPayment::class, 'billing_profile_id'); }
}
