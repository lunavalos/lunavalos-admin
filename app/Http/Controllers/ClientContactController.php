<?php

namespace App\Http\Controllers;

use App\Models\Client;
use App\Models\ClientContact;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Validation\Rule;

/** Las personas de un cliente que reciben facturas y recibos. */
class ClientContactController extends Controller implements HasMiddleware
{
    public static function middleware(): array
    {
        return [new Middleware('can:Registrar Pagos')];
    }

    public function store(Request $request, Client $client)
    {
        $client->contacts()->create($this->validated($request, $client));

        return back()->with('success', 'Contacto agregado.');
    }

    public function update(Request $request, ClientContact $contact)
    {
        $contact->update($this->validated($request, $contact->client, $contact));

        return back()->with('success', 'Contacto actualizado.');
    }

    public function destroy(ClientContact $contact)
    {
        $contact->delete();

        return back()->with('success', 'Contacto eliminado.');
    }

    private function validated(Request $request, Client $client, ?ClientContact $contact = null): array
    {
        $request->merge(['email' => mb_strtolower(trim((string) $request->input('email')))]);

        return $request->validate([
            'name'               => ['nullable', 'string', 'max:120'],
            'email'              => ['required', 'email:rfc', 'max:255',
                Rule::unique('client_contacts', 'email')->where('client_id', $client->id)->ignore($contact?->id)],
            'role'               => ['nullable', 'string', 'max:60'],
            'billing_profile_id' => ['nullable', Rule::exists('client_billing_profiles', 'id')->where('client_id', $client->id)],
            'receives_invoices'  => ['boolean'],
            'receives_receipts'  => ['boolean'],
        ], ['email.unique' => 'Ese correo ya está en los contactos de este cliente.']);
    }
}
