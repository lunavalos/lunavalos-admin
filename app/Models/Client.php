<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use App\Models\SignatureTemplate;

class Client extends Model
{
    protected $fillable = [
        'user_id',
        'business_name',
        'contact_name',
        'email',
        'phone',
        'city',
        'agency_source',
        'contract_date',
        'initial_price',
        'is_historical',
        'domain_names',
        'domain_provider',
        'hosting_provider',
        'email_provider',
        'login_credentials',
        'notes',
        'quote_id',
        'quote_file_path',
        'contract_file_path',
        'branding_file_path',
        'receipt_file_path',
        'imap_host',
        'imap_port',
        'imap_tls',
        'pop_host',
        'pop_port',
        'pop_tls',
        'smtp_host',
        'smtp_port',
        'smtp_tls',
        'has_custom_email_config',
        'email_accounts',
        'briefing_context',
        'briefing_target_audience',
        'briefing_competitors',
        'briefing_references',
        'briefing_contact_methods',
        'briefing_current_emails',
        'vault_credentials',
        'rfc',
        'fiscal_entity_id',
        'tax_regime',
        'cfdi_use',
        'tax_zip_code',
        'fiscal_address',
        'legal_name',
        'applies_iva',
        'iva_rate',
        'applies_isr_retention',
        'isr_retention_rate',
        'applies_iva_retention',
        'iva_retention_rate',
        'signature_template_id',
        'signature_defaults',
    ];

    /**
     * Campos sensibles que NO deben viajar en props por defecto.
     *
     * Un `Client` completo se serializa en varias pantallas (social, recurring,
     * whatsapp, assets…) donde la bóveda no se pinta. `ClientController::show()`
     * y `edit()` la reexponen con `makeVisible()` porque ahí sí se edita.
     */
    protected $hidden = [
        'vault_credentials',
        'login_credentials',
        'email_accounts',
    ];

    protected $casts = [
        'contract_date' => 'date',
        'is_historical' => 'boolean',
        'initial_price' => 'decimal:2',
        'renewal_amount' => 'decimal:2',
        'imap_tls' => 'boolean',
        'pop_tls' => 'boolean',
        'smtp_tls' => 'boolean',
        'has_custom_email_config' => 'boolean',
        'email_accounts' => 'array',
        'vault_credentials' => 'array',
        'applies_iva' => 'boolean',
        'iva_rate' => 'decimal:4',
        'applies_isr_retention' => 'boolean',
        'isr_retention_rate' => 'decimal:4',
        'applies_iva_retention' => 'boolean',
        'iva_retention_rate' => 'decimal:4',
        'signature_defaults' => 'array',
    ];

    /** The primary (legacy) single user linked to this client via clients.user_id */
    /** Las personas que reciben sus facturas y recibos. */
    public function contacts(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(ClientContact::class);
    }

    /** Las razones sociales con que factura y paga, cuando tiene varias. */
    public function billingProfiles(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(ClientBillingProfile::class);
    }

    /** Con qué emisor (RFC propio) se le factura por omisión. */
    public function fiscalEntity(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(FiscalEntity::class);
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Su agente de IA, si lo tiene. Uno por cliente.
     */
    public function aiAgent()
    {
        return $this->hasOne(AiAgent::class);
    }

    /** All platform users linked to this client via users.client_id */
    public function users()
    {
        return $this->hasMany(User::class);
    }

    public function quote()
    {
        return $this->belongsTo(Quote::class);
    }

    public function costs()
    {
        return $this->hasMany(ClientCost::class);
    }

    public function services()
    {
        return $this->hasMany(ClientService::class);
    }

    public function contracts()
    {
        return $this->hasMany(Contract::class);
    }

    public function socialAccounts()
    {
        return $this->hasMany(SocialAccount::class);
    }

    /**
     * Números de WhatsApp que atienden a este cliente. Cuelgan del número y no
     * de la WABA porque una WABA propia puede alojar números de varios clientes.
     */
    public function whatsappNumbers()
    {
        return $this->hasMany(WhatsAppNumber::class);
    }

    public function conversations()
    {
        return $this->hasMany(Conversation::class);
    }

    public function socialPosts()
    {
        return $this->hasMany(SocialPost::class);
    }

    public function assets()
    {
        return $this->hasMany(ClientAsset::class)->latest();
    }

    protected static function booted(): void
    {
        // La plantilla y el logo por defecto de la empresa viven aquí.
        static::saved(function (Client $client) {
            if ($client->wasChanged(['signature_template_id', 'signature_defaults'])) {
                \App\Support\SignatureUrls::flushCache();
            }
        });
    }

    public function signatureTemplate()
    {
        return $this->belongsTo(SignatureTemplate::class);
    }
}
