<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/** Una de las empresas (razón social) con que un cliente factura y paga. */
class ClientBillingProfile extends Model
{
    use SoftDeletes;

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

    /**
     * Sus pagos que aún se pueden mover o quitar: programados, sin CFDI vigente
     * y sin depósito ligado. Los demás son historia y se quedan como están.
     */
    public function pendingPayments()
    {
        return $this->payments()
            ->where('status', 'programado')
            ->whereDoesntHave('bankMovements')
            ->whereNotIn('id', Invoice::where('status', 'issued')->whereNotNull('client_payment_id')->select('client_payment_id'));
    }
}
