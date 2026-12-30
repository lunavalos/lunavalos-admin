<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Cómo aparece un cliente en el estado de cuenta: su CLABE, su RFC o el
 * nombre con que transfiere. Se aprende al confirmar una conciliación.
 */
class ClientBankIdentifier extends Model
{
    protected $fillable = ['client_id', 'billing_profile_id', 'kind', 'value'];

    public const KINDS = ['account', 'name', 'rfc'];

    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }
}
