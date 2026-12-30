<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Una razón social que emite facturas y tiene cuentas bancarias (multiemisor).
 */
class FiscalEntity extends Model
{
    protected $fillable = [
        'name',
        'legal_name',
        'rfc',
        'person_type',
        'tax_regime',
        'tax_zip_code',
        'invoice_series',
        'csd_uploaded_at',
        'fiel_certificate',
        'fiel_private_key',
        'fiel_password',
        'fiel_valid_until',
        'sat_auto_download',
        'is_active',
    ];

    /**
     * La e.firma nunca sale del servidor: ni a Inertia ni a JSON. Con ella se
     * firma ante el SAT en nombre de esa persona.
     */
    protected $hidden = ['fiel_certificate', 'fiel_private_key', 'fiel_password'];

    protected $appends = ['has_fiel'];

    protected $attributes = [
        'is_active' => true,
    ];

    protected $casts = [
        'is_active'       => 'boolean',
        'csd_uploaded_at'   => 'datetime',
        'fiel_private_key'  => 'encrypted',
        'fiel_password'     => 'encrypted',
        'fiel_valid_until'  => 'datetime',
        'sat_auto_download' => 'boolean',
    ];

    public const PERSON_TYPES = ['fisica', 'moral'];

    /** Regímenes que usa el negocio (c_RegimenFiscal del SAT). */
    public const TAX_REGIMES = [
        '626' => 'Régimen Simplificado de Confianza (RESICO)',
        '612' => 'Personas Físicas con Actividades Empresariales y Profesionales',
        '601' => 'General de Ley Personas Morales',
    ];

    public function getHasFielAttribute(): bool
    {
        return ! empty($this->attributes['fiel_private_key'] ?? null);
    }

    public function receivedInvoices(): HasMany
    {
        return $this->hasMany(ReceivedInvoice::class);
    }

    public function isMoral(): bool
    {
        return strlen($this->rfc) === 12;
    }

    public function clients(): HasMany
    {
        return $this->hasMany(Client::class);
    }

    public function bankAccounts(): HasMany
    {
        return $this->hasMany(BankAccount::class);
    }
}
