<?php

namespace App\Http\Controllers;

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

    public function store(Request $request, Client $client)
    {
        $client->billingProfiles()->create($this->validated($request, $client));

        return back()->with('success', 'Razón social agregada.');
    }

    public function update(Request $request, ClientBillingProfile $profile)
    {
        $profile->update($this->validated($request, $profile->client, $profile));

        return back()->with('success', 'Razón social actualizada.');
    }

    /** Se borra si nunca se usó; si ya tiene pagos, solo se desactiva. */
    public function destroy(ClientBillingProfile $profile)
    {
        if ($profile->payments()->exists()) {
            $profile->update(['is_active' => false]);

            return back()->with('success', 'La razón social tiene pagos, así que se desactivó en lugar de borrarse.');
        }
        $profile->delete();

        return back()->with('success', 'Razón social borrada.');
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
                Rule::unique('client_billing_profiles', 'rfc')->where('client_id', $client->id)->ignore($profile?->id)],
            'tax_regime'   => ['required', Rule::in(array_keys(config('sat.tax_regimes')))],
            'cfdi_use'     => ['required', Rule::in(array_keys(config('sat.cfdi_uses')))],
            'tax_zip_code' => ['required', 'digits:5'],
            'email'        => ['nullable', 'email', 'max:255'],
            'share_amount' => ['nullable', 'numeric', 'min:0'],
            'is_active'    => ['boolean'],
        ], ['rfc.regex' => 'El RFC no tiene la forma correcta.']);
    }
}
