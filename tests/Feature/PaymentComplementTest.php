<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\ClientPayment;
use App\Models\FiscalEntity;
use App\Models\Invoice;
use App\Models\PaymentComplement;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class PaymentComplementTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private ClientPayment $payment;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Storage::fake('public');
        config(['facturama.api_user' => 'demo', 'facturama.api_password' => 'secret', 'facturama.base_url' => 'https://apisandbox.facturama.mx']);
        app()[\Spatie\Permission\PermissionRegistrar::class]->forgetCachedPermissions();

        $this->admin = User::factory()->create(['email_verified_at' => now()]);
        $this->admin->assignRole(Role::findOrCreate(config('roles.admin'), 'web'));

        $resico = FiscalEntity::create([
            'name' => 'RESICO', 'legal_name' => 'Persona Resico Demo', 'rfc' => 'PERD800101AB1', 'person_type' => 'fisica',
            'tax_regime' => '626', 'tax_zip_code' => '36500', 'invoice_series' => 'R', 'csd_uploaded_at' => now(),
        ]);
        $client = Client::create([
            'business_name' => 'Harinera', 'legal_name' => 'HARINERA DE IRAPUATO SA DE CV', 'rfc' => 'HIR010101AB1',
            'tax_regime' => '601', 'cfdi_use' => 'G03', 'tax_zip_code' => '36500', 'fiscal_entity_id' => $resico->id,
        ]);
        $this->payment = ClientPayment::create([
            'client_id' => $client->id, 'type' => 'mensualidad', 'status' => 'programado', 'concept' => 'Mensualidad agosto',
            'amount' => 5800, 'currency' => 'MXN', 'exchange_rate' => 1, 'due_date' => '2026-08-24',
        ]);

        Http::fake([
            '*/api-lite/3/cfdis' => fn (Request $r) => Http::response([
                'Id' => "fid-{$r['CfdiType']}-{$r['Folio']}", 'Folio' => $r['Folio'], 'Serie' => $r['Serie'] ?? null,
                'Complement' => ['TaxStamp' => ['Uuid' => "uuid-{$r['CfdiType']}-{$r['Folio']}"]],
            ]),
            '*/cfdi/*/issuedLite/*' => Http::response(['Content' => base64_encode('archivo')]),
            '*/api-lite/cfdis/*' => Http::response(['Status' => 'canceled']),
        ]);
    }

    private function issuePpd(): Invoice
    {
        $this->actingAs($this->admin)->post(route('invoices.issueForPayment', $this->payment), ['payment_method' => 'PPD'])->assertSessionHasNoErrors();

        return Invoice::sole();
    }

    public function test_ppd_invoice_goes_with_form_99_and_is_proposed_a_complement_once_collected(): void
    {
        $invoice = $this->issuePpd();
        Http::assertSent(fn (Request $r) => ($r->data()['CfdiType'] ?? null) === 'I' && $r['PaymentMethod'] === 'PPD' && $r['PaymentForm'] === '99');
        $this->assertSame('PPD', $invoice->payment_method);
        $this->assertNull(\App\Actions\Invoices\IssuePaymentComplement::proposalFor($invoice->fresh()));

        // Llega el depósito: facturado → conciliado.
        $this->actingAs($this->admin)->post(route('payments.settle', $this->payment), ['paid_at' => '2026-08-21', 'payment_method' => 'transferencia']);
        $proposal = \App\Actions\Invoices\IssuePaymentComplement::proposalFor($invoice->fresh());
        $this->assertSame(['amount' => 6655.5, 'date' => '2026-08-21', 'form' => '03'], $proposal);
    }

    public function test_complement_carries_proportional_taxes_and_tracks_partialities(): void
    {
        $invoice = $this->issuePpd();

        // Primera parcialidad: la mitad.
        $this->actingAs($this->admin)->post(route('invoices.complements.store', $invoice), [
            'amount' => 3327.75, 'payment_date' => '2026-08-21', 'payment_form' => '03',
        ])->assertSessionHasNoErrors();

        Http::assertSent(function (Request $r) {
            if (($r->data()['CfdiType'] ?? null) !== 'P') {
                return false;
            }
            $pay = $r['Complemento']['Payments'][0];
            $doc = $pay['RelatedDocuments'][0];
            $iva = collect($doc['Taxes'])->first(fn ($t) => $t['Name'] === 'IVA' && ! $t['IsRetention']);
            $isr = collect($doc['Taxes'])->first(fn ($t) => $t['Name'] === 'ISR');

            return $r['NameId'] === '14' && $r['Receiver']['CfdiUse'] === 'CP01' && $r['Serie'] === 'RP' && $r['Folio'] === '1'
                && $pay['Date'] === '2026-08-21T12:00:00' && $pay['PaymentForm'] === '03' && $pay['Amount'] == 3327.75
                && $doc['Uuid'] === 'UUID-I-1' && $doc['PartialityNumber'] === 1
                && $doc['PreviousBalanceAmount'] == 6655.5 && $doc['ImpSaldoInsoluto'] == 3327.75
                && $iva['Base'] == 2900 && $iva['Total'] == 464
                && $isr['IsRetention'] === true && $isr['Total'] == 36.25;
        });

        $this->actingAs($this->admin)->post(route('invoices.complements.store', $invoice), [
            'amount' => 3327.75, 'payment_date' => '2026-08-22', 'payment_form' => '03',
        ])->assertSessionHasNoErrors();

        $second = PaymentComplement::latest('id')->first();
        $this->assertSame(2, $second->partiality);
        $this->assertSame('2', $second->folio);
        $this->assertEquals(0, (float) $second->remaining_balance);
        $this->assertEquals(0, $invoice->fresh()->outstandingBalance());

        // Ya no debe nada: no se puede emitir otro.
        $this->actingAs($this->admin)->post(route('invoices.complements.store', $invoice), [
            'amount' => 1, 'payment_date' => '2026-08-22', 'payment_form' => '03',
        ])->assertSessionHasErrors('complement');

        // Cancelar uno devuelve ese saldo.
        $this->actingAs($this->admin)->post(route('complements.cancel', $second))->assertSessionHasNoErrors();
        $this->assertEquals(3327.75, $invoice->fresh()->outstandingBalance());
    }

    public function test_pue_invoice_does_not_take_complement_and_paid_payment_cannot_go_ppd(): void
    {
        $this->actingAs($this->admin)->post(route('invoices.issueForPayment', $this->payment))->assertSessionHasNoErrors();
        $this->actingAs($this->admin)->post(route('invoices.complements.store', Invoice::sole()), [
            'amount' => 10, 'payment_date' => '2026-08-21', 'payment_form' => '03',
        ])->assertSessionHasErrors('complement');

        $paid = ClientPayment::create([
            'client_id' => $this->payment->client_id, 'type' => 'mensualidad', 'status' => 'registrado', 'concept' => 'Ya cobrado',
            'amount' => 100, 'currency' => 'MXN', 'exchange_rate' => 1,
        ]);
        $this->actingAs($this->admin)->post(route('invoices.issueForPayment', $paid), ['payment_method' => 'PPD'])->assertSessionHasErrors('invoice');
    }
}
