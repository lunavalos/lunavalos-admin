<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\ClientPayment;
use App\Models\FiscalEntity;
use App\Models\Invoice;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class MultiIssuerInvoicingTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private FiscalEntity $resico;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Storage::fake('public');
        config(['facturama.api_user' => 'demo', 'facturama.api_password' => 'secret', 'facturama.base_url' => 'https://apisandbox.facturama.mx']);
        app()[\Spatie\Permission\PermissionRegistrar::class]->forgetCachedPermissions();

        $this->admin = User::factory()->create(['email_verified_at' => now()]);
        $this->admin->assignRole(Role::findOrCreate(config('roles.admin'), 'web'));

        $this->resico = FiscalEntity::create([
            'name' => 'RESICO', 'legal_name' => 'Persona Resico Demo', 'rfc' => 'PERD800101AB1',
            'person_type' => 'fisica', 'tax_regime' => '626', 'tax_zip_code' => '36500',
            'invoice_series' => 'R', 'csd_uploaded_at' => now(),
        ]);
    }

    private function client(array $overrides = []): Client
    {
        return Client::create($overrides + [
            'business_name' => 'Harinera', 'legal_name' => 'HARINERA DE IRAPUATO SA DE CV', 'rfc' => 'HIR010101AB1',
            'tax_regime' => '601', 'cfdi_use' => 'G03', 'tax_zip_code' => '36500', 'fiscal_entity_id' => $this->resico->id,
        ]);
    }

    private function payment(Client $client, string $status = 'programado', float $amount = 5800): ClientPayment
    {
        return ClientPayment::create([
            'client_id' => $client->id, 'type' => 'mensualidad', 'status' => $status, 'concept' => 'Mensualidad agosto',
            'amount' => $amount, 'currency' => 'MXN', 'exchange_rate' => 1, 'payment_method' => 'transferencia',
        ]);
    }

    private function fakeFacturama(): void
    {
        Http::fake([
            '*/api-lite/3/cfdis' => fn (Request $r) => Http::response([
                'Id' => 'fid-' . $r['Folio'], 'Serie' => $r->data()['Serie'] ?? null, 'Folio' => $r['Folio'], 'Total' => $r['Items'][0]['Total'],
                'Complement' => ['TaxStamp' => ['Uuid' => 'abcd-' . $r['Folio']]],
            ]),
            '*/cfdi/*/issuedLite/*' => Http::response(['Content' => base64_encode('archivo')]),
            '*/api-lite/cfdis/*' => Http::response(['Status' => 'canceled']),
        ]);
    }

    public function test_resico_invoice_to_a_company_withholds_isr_and_uses_the_client_default_issuer(): void
    {
        $this->fakeFacturama();
        $payment = $this->payment($this->client());

        $this->actingAs($this->admin)->post(route('invoices.issueForPayment', $payment))->assertSessionHasNoErrors();

        Http::assertSent(function (Request $r) {
            if (! str_ends_with($r->url(), '/api-lite/3/cfdis')) {
                return false;
            }
            $item = $r['Items'][0];
            $isr = collect($item['Taxes'])->firstWhere('Name', 'ISR');

            return $r['Issuer'] === ['Rfc' => 'PERD800101AB1', 'Name' => 'PERSONA RESICO DEMO', 'FiscalRegime' => '626']
                && $r['Receiver']['Name'] === 'HARINERA DE IRAPUATO'
                && $r['ExpeditionPlace'] === '36500'
                && $r['Serie'] === 'R' && $r['Folio'] === '1'
                && $item['Subtotal'] == 5800
                && $isr['IsRetention'] === true && $isr['Rate'] == 0.0125 && $isr['Total'] == 72.5
                && $item['Total'] == 6655.5;
        });

        $invoice = Invoice::sole();
        $this->assertSame($this->resico->id, $invoice->fiscal_entity_id);
        $this->assertSame('issued', $invoice->status);
        $this->assertSame('ABCD-1', $invoice->uuid);
        $this->assertEquals(72.5, (float) $invoice->retentions);
        $this->assertSame('facturado', $payment->fresh()->status);
        Storage::disk('public')->assertExists($invoice->pdf_path);

        // El siguiente del mismo emisor toma el folio 2.
        $this->actingAs($this->admin)->post(route('invoices.issueForPayment', $this->payment($payment->client, 'registrado')));
        $this->assertSame('2', Invoice::latest('id')->first()->folio);
        $this->assertSame('conciliado', ClientPayment::latest('id')->first()->status);
    }

    public function test_pf_activity_withholds_two_thirds_of_iva_and_ten_percent_isr(): void
    {
        $this->fakeFacturama();
        $pf = FiscalEntity::create([
            'name' => 'PF', 'legal_name' => 'Persona Fisica Demo', 'rfc' => 'PEFD800101AB1', 'person_type' => 'fisica',
            'tax_regime' => '612', 'tax_zip_code' => '36500', 'csd_uploaded_at' => now(),
        ]);
        $payment = $this->payment($this->client());

        // Se escoge otro emisor al timbrar, distinto al predeterminado.
        $this->actingAs($this->admin)->post(route('invoices.issueForPayment', $payment), ['fiscal_entity_id' => $pf->id])
            ->assertSessionHasNoErrors();

        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/3/cfdis')
            && $r['Issuer']['Rfc'] === 'PEFD800101AB1'
            && $r['Items'][0]['Total'] == 5529.33
            && collect($r['Items'][0]['Taxes'])->where('IsRetention', true)->count() === 2);
    }

    public function test_individual_client_has_no_withholdings(): void
    {
        $this->fakeFacturama();
        $payment = $this->payment($this->client(['rfc' => 'GALU900101AB1', 'legal_name' => 'Luisa Garcia', 'tax_regime' => '612']));

        $this->actingAs($this->admin)->post(route('invoices.issueForPayment', $payment))->assertSessionHasNoErrors();

        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/3/cfdis') && $r['Items'][0]['Total'] == 6728 && count($r['Items'][0]['Taxes']) === 1);
    }

    public function test_cannot_issue_without_issuer_or_without_csd(): void
    {
        Http::fake();
        $payment = $this->payment($this->client(['fiscal_entity_id' => null]));

        $this->actingAs($this->admin)->post(route('invoices.issueForPayment', $payment))->assertSessionHasErrors('invoice');
        $this->assertStringContainsString('no tiene emisor asignado', session('errors')->first('invoice'));

        $this->resico->update(['csd_uploaded_at' => null]);
        $this->actingAs($this->admin)->post(route('invoices.issueForPayment', $payment), ['fiscal_entity_id' => $this->resico->id])
            ->assertSessionHasErrors('invoice');
        $this->assertStringContainsString('CSD', session('errors')->first('invoice'));

        Http::assertNothingSent();
        $this->assertSame(0, Invoice::count());
    }

    public function test_a_rejected_stamp_is_recorded_with_a_hint_and_does_not_consume_the_folio(): void
    {
        Http::fake([
            '*/api-lite/3/cfdis' => Http::sequence()
                ->push(['Message' => 'La solicitud no es válida.', 'ModelState' => ['Receiver.TaxZipCode' => ['El código postal no coincide']]], 400)
                ->push(['Id' => 'fid-1', 'Folio' => '1', 'Total' => 6655.5, 'Complement' => ['TaxStamp' => ['Uuid' => 'abcd-1']]]),
            '*/cfdi/*/issuedLite/*' => Http::response(['Content' => base64_encode('archivo')]),
        ]);
        $payment = $this->payment($this->client());

        $this->actingAs($this->admin)->post(route('invoices.issueForPayment', $payment))->assertSessionHasErrors('invoice');
        $this->assertStringContainsString('constancia', session('errors')->first('invoice'));

        $error = Invoice::sole();
        $this->assertSame('error', $error->status);
        $this->assertSame('programado', $payment->fresh()->status);

        $this->actingAs($this->admin)->post(route('invoices.issueForPayment', $payment))->assertSessionHasNoErrors();
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/3/cfdis') && $r['Folio'] === '1');
        $this->assertSame('1', Invoice::where('status', 'issued')->sole()->folio);
    }

    public function test_multi_issuer_invoice_is_canceled_through_api_lite(): void
    {
        $this->fakeFacturama();
        $payment = $this->payment($this->client());
        $this->actingAs($this->admin)->post(route('invoices.issueForPayment', $payment));

        $this->actingAs($this->admin)->post(route('invoices.cancel', Invoice::sole()), ['motive' => '02'])->assertSessionHasNoErrors();

        Http::assertSent(fn (Request $r) => $r->method() === 'DELETE' && str_contains($r->url(), '/api-lite/cfdis/fid-1?motive=02'));
        $this->assertSame('canceled', Invoice::sole()->status);
    }

    public function test_admin_uploads_csd_to_facturama(): void
    {
        Http::fake(['*/api-lite/csds' => Http::response([], 200)]);
        $entity = FiscalEntity::create([
            'name' => 'Moral', 'legal_name' => 'Empresa Demo', 'rfc' => 'EDE010101AB1', 'person_type' => 'moral', 'tax_regime' => '601',
        ]);

        $this->actingAs($this->admin)->post(route('banking.entities.csd', $entity), [
            'certificate' => UploadedFile::fake()->createWithContent('csd.cer', 'CER'),
            'private_key' => UploadedFile::fake()->createWithContent('csd.key', 'KEY'),
            'password'    => 'clave-secreta',
        ])->assertSessionHasNoErrors();

        Http::assertSent(fn (Request $r) => $r['Rfc'] === 'EDE010101AB1'
            && $r['Certificate'] === base64_encode('CER') && $r['PrivateKey'] === base64_encode('KEY')
            && $r['PrivateKeyPassword'] === 'clave-secreta');
        $this->assertNotNull($entity->fresh()->csd_uploaded_at);

        // La FIEL (u otro archivo) no se manda.
        $this->actingAs($this->admin)->post(route('banking.entities.csd', $entity), [
            'certificate' => UploadedFile::fake()->createWithContent('fiel.pdf', 'X'),
            'private_key' => UploadedFile::fake()->createWithContent('csd.key', 'KEY'),
            'password'    => 'x',
        ])->assertSessionHasErrors('csd');

        $staff = User::factory()->create(['email_verified_at' => now()]);
        $this->actingAs($staff)->post(route('banking.entities.csd', $entity), [])->assertForbidden();
    }
}
