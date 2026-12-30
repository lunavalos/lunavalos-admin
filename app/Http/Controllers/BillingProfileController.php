<?php

namespace App\Http\Controllers;

use App\Actions\Payments\RemoveBillingProfile;
use App\Actions\Payments\SplitPaymentsByBillingProfile;
use App\Models\Client;
use App\Models\ClientBillingProfile;
use App\Models\Contract;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Validation\Rule;

/**
 * Razones sociales con que factura y paga un cliente que tiene varias
 * empresas, y el reparto de las mensualidades de su contrato entre ellas.
 */
class BillingProfileController extends Controller implements HasMiddleware
{
    public static function middleware(): array
    {
        return [new Middleware('can:Registrar Pagos')];
    }

    /** Las razones sociales de un cliente, con lo que cada una tiene pendiente, para la interfaz. */
    public static function forClient(?Client $client): array
    {
        if (! $client) {
            return [];
        }

        return $client->billingProfiles()->orderBy('id')->get()->map(fn (ClientBillingProfile $b) => $b->toArray() + [
            'pending_count' => $b->pendingPayments()->count(),
            'pending_total' => round((float) $b->pendingPayments()->sum('amount'), 2),
            'kept_count'    => $b->payments()->count() - $b->pendingPayments()->count(),
        ])->all();
    }

    public function store(Request $request, Client $client)
    {
        $data = $this->validated($request, $client);

        // Si ese RFC se había eliminado, se recupera (con su historial) en vez de duplicarlo.
        $trashed = ClientBillingProfile::onlyTrashed()->where('client_id', $client->id)->where('rfc', $data['rfc'])->first();
        if ($trashed) {
            $trashed->restore();
            $trashed->update($data);

            return back()->with('success', "Razón social {$trashed->name} recuperada.");
        }

        $client->billingProfiles()->create($data);

        return back()->with('success', 'Razón social agregada.');
    }

    public function toggle(ClientBillingProfile $profile)
    {
        $profile->update(['is_active' => ! $profile->is_active]);

        return back()->with('success', $profile->is_active
            ? "{$profile->name} activada."
            : "{$profile->name} desactivada: ya no entra a repartos ni se le pueden timbrar facturas nuevas.");
    }

    /** Recalcula el reparto de los pagos pendientes de todos los contratos del cliente. */
    public function resplit(Client $client, SplitPaymentsByBillingProfile $action)
    {
        $merged = $split = 0;
        try {
            foreach (Contract::where('client_id', $client->id)->get() as $contract) {
                $r = $action->resplit($contract);
                $merged += $r['merged'];
                $split += $r['split'];
            }
        } catch (\DomainException $e) {
            return back()->withErrors(['split' => $e->getMessage()]);
        }

        return back()->with('success', $split
            ? "Se repartieron de nuevo {$split} pagos pendientes con las partes actuales."
            : ($merged ? "Se juntaron {$merged} pagos (no quedan dos razones sociales activas con parte para repartir)." : 'No había pagos pendientes que recalcular.'));
    }

    public function update(Request $request, ClientBillingProfile $profile)
    {
        $profile->update($this->validated($request, $profile->client, $profile));

        return back()->with('success', 'Razón social actualizada.');
    }

    /**
     * Elimina la razón social. Sus pagos pendientes pasan a otra de las del
     * cliente o se quitan de la cobranza; lo facturado o cobrado se queda.
     */
    public function destroy(Request $request, ClientBillingProfile $profile, RemoveBillingProfile $remove)
    {
        $data = $request->validate([
            'mode'              => ['nullable', Rule::in(['move', 'delete'])],
            'target_profile_id' => ['nullable', 'integer'],
        ]);
        $target = ! empty($data['target_profile_id'])
            ? ClientBillingProfile::where('client_id', $profile->client_id)->find($data['target_profile_id'])
            : null;

        try {
            $r = $remove($profile, $data['mode'] ?? 'delete', $target);
        } catch (\DomainException $e) {
            return back()->withErrors(['profile' => $e->getMessage()]);
        }

        $parts = array_filter([
            $r['merged'] ? "{$r['merged']} pagos sumados a {$target?->name}" : null,
            $r['moved'] ? "{$r['moved']} pagos pasados a {$target?->name}" : null,
            $r['deleted'] ? "{$r['deleted']} pagos pendientes quitados de la cobranza" : null,
            $r['kept'] ? "{$r['kept']} ya facturados o cobrados se quedan en su historial" : null,
        ]);

        return back()->with('success', "Se eliminó {$profile->name}." . ($parts ? ' ' . ucfirst(implode('; ', $parts)) . '.' : ''));
    }

    public function split(Contract $contract, SplitPaymentsByBillingProfile $action)
    {
        try {
            $r = $action->split($contract);
        } catch (\DomainException $e) {
            return back()->withErrors(['split' => $e->getMessage()]);
        }

        return back()->with('success', "Se repartieron {$r['split']} pagos entre las razones sociales ({$r['created']} pagos nuevos).");
    }

    public function merge(Contract $contract, SplitPaymentsByBillingProfile $action)
    {
        $n = $action->merge($contract);

        return back()->with('success', $n ? "Se volvieron a juntar {$n} pagos." : 'No había pagos repartidos pendientes que juntar.');
    }

    private function validated(Request $request, Client $client, ?ClientBillingProfile $profile = null): array
    {
        $request->merge(['rfc' => strtoupper(trim((string) $request->input('rfc')))]);

        return $request->validate([
            'name'         => ['required', 'string', 'max:120'],
            'legal_name'   => ['required', 'string', 'max:255'],
            'rfc'          => ['required', 'regex:/^[A-ZÑ&]{3,4}\d{6}[A-Z\d]{3}$/u',
                Rule::unique('client_billing_profiles', 'rfc')->where('client_id', $client->id)->whereNull('deleted_at')->ignore($profile?->id)],
            'tax_regime'   => ['required', Rule::in(array_keys(config('sat.tax_regimes')))],
            'cfdi_use'     => ['required', Rule::in(array_keys(config('sat.cfdi_uses')))],
            'tax_zip_code' => ['required', 'digits:5'],
            'email'        => ['nullable', 'email', 'max:255'],
            'share_amount' => ['nullable', 'numeric', 'min:0'],
            'is_active'    => ['boolean'],
        ], ['rfc.regex' => 'El RFC no tiene la forma correcta.']);
    }
}
