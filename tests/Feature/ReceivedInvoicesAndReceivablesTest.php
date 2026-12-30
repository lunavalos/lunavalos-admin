<?php

namespace Tests\Feature;

use App\Models\BankAccount;
use App\Models\BankMovement;
use App\Models\Client;
use App\Models\ClientPayment;
use App\Models\FiscalEntity;
use App\Models\Invoice;
use App\Models\ReceivedInvoice;
use App\Models\SatDownloadRequest;
use App\Models\User;
use App\Services\Sat\ReceivedInvoiceImporter;
use App\Services\Sat\SatDownloader;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Mockery;
use PhpCfdi\SatWsDescargaMasiva\Service;
use PhpCfdi\SatWsDescargaMasiva\Services\Download\DownloadResult;
use PhpCfdi\SatWsDescargaMasiva\Services\Query\QueryResult;
use PhpCfdi\SatWsDescargaMasiva\Services\Verify\VerifyResult;
use PhpCfdi\SatWsDescargaMasiva\Shared\CodeRequest;
use PhpCfdi\SatWsDescargaMasiva\Shared\StatusCode;
use PhpCfdi\SatWsDescargaMasiva\Shared\StatusRequest;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class ReceivedInvoicesAndReceivablesTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private FiscalEntity $entity;
    private BankAccount $account;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Storage::fake('local');
        app()[\Spatie\Permission\PermissionRegistrar::class]->forgetCachedPermissions();

        $this->admin = User::factory()->create(['email_verified_at' => now()]);
        $this->admin->assignRole(Role::findOrCreate(config('roles.admin'), 'web'));

        $this->entity = FiscalEntity::create([
            'name' => 'RESICO', 'legal_name' => 'Persona Resico Demo', 'rfc' => 'PERD800101AB1', 'person_type' => 'fisica',
            'tax_regime' => '626', 'tax_zip_code' => '36500',
        ]);
        $this->account = BankAccount::create(['fiscal_entity_id' => $this->entity->id, 'bank' => 'Banamex', 'alias' => 'Cheques']);
    }

    private function cfdi(string $uuid = 'AAAAAAAA-1111-2222-3333-444444444444', string $receiver = 'PERD800101AB1', string $total = '1160.00', string $type = 'I'): string
    {
        return <<<XML
<?xml version="1.0" encoding="UTF-8"?>
<cfdi:Comprobante xmlns:cfdi="http://www.sat.gob.mx/cfd/4" xmlns:tfd="http://www.sat.gob.mx/TimbreFiscalDigital" Version="4.0" Serie="A" Folio="77" Fecha="2026-08-10T10:00:00" SubTotal="1000.00" Moneda="MXN" Total="{$total}" TipoDeComprobante="{$type}" MetodoPago="PUE" FormaPago="03" LugarExpedicion="36500">
  <cfdi:Emisor Rfc="TEL010101AB1" Nombre="TELEFONIA DEMO" RegimenFiscal="601"/>
  <cfdi:Receptor Rfc="{$receiver}" Nombre="PERSONA RESICO DEMO" UsoCFDI="G03" DomicilioFiscalReceptor="36500" RegimenFiscalReceptor="626"/>
  <cfdi:Conceptos><cfdi:Concepto ClaveProdServ="81161700" Cantidad="1" ClaveUnidad="E48" Descripcion="Internet agosto" ValorUnitario="1000.00" Importe="1000.00" ObjetoImp="02"/></cfdi:Conceptos>
  <cfdi:Impuestos TotalImpuestosTrasladados="160.00"/>
  <cfdi:Complemento><tfd:TimbreFiscalDigital Version="1.1" UUID="{$uuid}" FechaTimbrado="2026-08-10T10:01:00"/></cfdi:Complemento>
</cfdi:Comprobante>
XML;
    }

    public function test_only_admins_see_received_invoices_and_receivables(): void
    {
        $staff = User::factory()->create(['email_verified_at' => now()]);
        $this->actingAs($staff)->get(route('banking.received.index'))->assertForbidden();
        $this->actingAs($staff)->get(route('banking.receivables'))->assertForbidden();
        $this->actingAs($this->admin)->get(route('banking.received.index'))->assertOk();
        $this->actingAs($this->admin)->get(route('banking.receivables'))->assertOk();
    }

    public function test_upload_xml_and_zip_dedupes_and_rejects_other_receivers(): void
    {
        $zipPath = tempnam(sys_get_temp_dir(), 'zip');
        $zip = new \ZipArchive();
        $zip->open($zipPath, \ZipArchive::OVERWRITE);
        $zip->addFromString('a.xml', $this->cfdi());                                                   // repetida
        $zip->addFromString('b.xml', $this->cfdi('BBBBBBBB-1111-2222-3333-444444444444', 'OTRO010101AB1')); // de otro RFC
        $zip->addFromString('c.xml', $this->cfdi('CCCCCCCC-1111-2222-3333-444444444444'));
        $zip->close();

        $this->actingAs($this->admin)->post(route('banking.received.upload'), [
            'fiscal_entity_id' => $this->entity->id,
            'files' => [
                UploadedFile::fake()->createWithContent('factura.xml', $this->cfdi()),
                UploadedFile::fake()->createWithContent('sat.zip', file_get_contents($zipPath)),
            ],
        ])->assertSessionHas('upload_summary', fn ($s) => $s['created'] === 2 && $s['repeated'] === 1 && $s['skipped'] === 1);

        $invoice = ReceivedInvoice::where('uuid', 'AAAAAAAA-1111-2222-3333-444444444444')->sole();
        $this->assertSame('TEL010101AB1', $invoice->issuer_rfc);
        $this->assertEquals(160, (float) $invoice->taxes);
        $this->assertSame('Internet agosto', $invoice->concept);
        Storage::disk('local')->assertExists($invoice->xml_path);
    }

    public function test_received_invoice_is_proposed_its_bank_withdrawal_and_can_be_linked(): void
    {
        $invoice = app(ReceivedInvoiceImporter::class)->importXml($this->entity, $this->cfdi(), 'xml')['invoice'];
        $withdrawal = BankMovement::create([
            'bank_account_id' => $this->account->id, 'date' => '2026-08-12', 'description' => 'PAGO TELEFONIA DEMO',
            'flow' => 'egreso', 'amount' => 1160, 'fingerprint' => 'w1', 'counterparty_name' => 'TELEFONIA DEMO',
        ]);
        BankMovement::create([ // depósito por el mismo monto: no es candidato
            'bank_account_id' => $this->account->id, 'date' => '2026-08-12', 'description' => 'DEP', 'flow' => 'ingreso', 'amount' => 1160, 'fingerprint' => 'w2',
        ]);

        $this->actingAs($this->admin)->get(route('banking.received.index'))
            ->assertInertia(fn ($p) => $p->component('Banking/ReceivedInvoices')
                ->where('invoices.data.0.candidates.0.id', $withdrawal->id)
                ->where('invoices.data.0.candidates.0.why', 'nombre parecido y mismo monto')
                ->has('invoices.data.0.candidates', 1));

        $this->actingAs($this->admin)->post(route('banking.received.link', $invoice), ['bank_movement_id' => $withdrawal->id])->assertSessionHasNoErrors();
        $this->assertSame('ligada', $invoice->fresh()->match_status);
    }

    public function test_fiel_never_reaches_the_browser(): void
    {
        $this->entity->update(['fiel_certificate' => base64_encode('CER'), 'fiel_private_key' => base64_encode('LLAVE-SECRETA'), 'fiel_password' => 'clave-fiel']);

        $this->assertNotSame('clave-fiel', \DB::table('fiscal_entities')->value('fiel_password'), 'la contraseña debe ir cifrada');

        foreach (['banking.index', 'banking.received.index'] as $route) {
            // Todo lo que llega al navegador: el HTML con las props de Inertia.
            $json = html_entity_decode($this->actingAs($this->admin)->get(route($route))->assertOk()->getContent());
            $this->assertStringNotContainsString('clave-fiel', $json);
            $this->assertStringNotContainsString(base64_encode('LLAVE-SECRETA'), $json);
            $this->assertStringNotContainsString('fiel_private_key', $json);
            $this->assertStringContainsString('"has_fiel":true', $json);
        }
    }

    public function test_fiel_upload_rejects_files_that_are_not_a_valid_fiel(): void
    {
        $this->actingAs($this->admin)->post(route('banking.entities.fiel', $this->entity), [
            'certificate' => UploadedFile::fake()->createWithContent('fiel.cer', 'no es un certificado'),
            'private_key' => UploadedFile::fake()->createWithContent('fiel.key', 'tampoco'),
            'password'    => 'x',
        ])->assertSessionHasErrors('fiel');
        $this->assertFalse($this->entity->fresh()->has_fiel);
    }

    public function test_sat_download_requests_verifies_downloads_and_imports(): void
    {
        $zipPath = tempnam(sys_get_temp_dir(), 'zip');
        $zip = new \ZipArchive();
        $zip->open($zipPath, \ZipArchive::OVERWRITE);
        $zip->addFromString('AAAAAAAA-1111-2222-3333-444444444444.xml', $this->cfdi());
        $zip->close();

        $service = Mockery::mock(Service::class);
        $service->shouldReceive('query')->once()->andReturn(new QueryResult(new StatusCode(5000, 'Solicitud Aceptada'), 'req-123'));
        $service->shouldReceive('verify')->with('req-123')->andReturn(
            new VerifyResult(new StatusCode(5000, 'Solicitud Aceptada'), new StatusRequest(2), new CodeRequest(5000), 0),
            new VerifyResult(new StatusCode(5000, 'Solicitud Aceptada'), new StatusRequest(3), new CodeRequest(5000), 1, 'pkg-1'),
        );
        $service->shouldReceive('download')->with('pkg-1')->andReturn(new DownloadResult(new StatusCode(5000, 'Solicitud Aceptada'), file_get_contents($zipPath)));

        $this->app->bind(SatDownloader::class, fn ($app) => new class($app->make(ReceivedInvoiceImporter::class), $service) extends SatDownloader {
            public function __construct(ReceivedInvoiceImporter $i, private Service $fake) { parent::__construct($i); }
            protected function service(\App\Models\FiscalEntity $entity): Service { return $this->fake; }
        });

        $this->actingAs($this->admin)->post(route('banking.received.sat'), [
            'fiscal_entity_id' => $this->entity->id, 'from' => '2026-08-01', 'to' => '2026-08-31',
        ])->assertSessionHasNoErrors();
        $request = SatDownloadRequest::sole();
        $this->assertSame('req-123', $request->request_id);

        // Primera revisión: el SAT sigue trabajando.
        $this->artisan('sat:sync-received')->assertSuccessful();
        $this->assertSame('pendiente', $request->fresh()->status);

        // Segunda: ya terminó; se baja e importa.
        $this->actingAs($this->admin)->post(route('banking.received.sat.check', $request));
        $request->refresh();
        $this->assertSame('terminada', $request->status);
        $this->assertSame(1, $request->imported);
        $this->assertSame('sat', ReceivedInvoice::sole()->source);
    }

    public function test_receivables_age_unpaid_invoices_and_expected_scheduled_payments(): void
    {
        $client = Client::create([
            'business_name' => 'Harinera', 'rfc' => 'HIR010101AB1', 'tax_regime' => '601', 'tax_zip_code' => '36500', 'fiscal_entity_id' => $this->entity->id,
        ]);
        $invoiced = ClientPayment::create([
            'client_id' => $client->id, 'type' => 'mensualidad', 'status' => 'facturado', 'concept' => 'Julio',
            'amount' => 5800, 'currency' => 'MXN', 'exchange_rate' => 1, 'due_date' => now()->subDays(45)->toDateString(),
        ]);
        Invoice::create([
            'client_id' => $client->id, 'client_payment_id' => $invoiced->id, 'fiscal_entity_id' => $this->entity->id,
            'status' => 'issued', 'payment_method' => 'PUE', 'cfdi_type' => 'I', 'currency' => 'MXN', 'subtotal' => 5800, 'total' => 6655.50,
        ]);
        ClientPayment::create([ // sin factura, vence en 10 días: se espera con IVA y ret. RESICO
            'client_id' => $client->id, 'type' => 'mensualidad', 'status' => 'programado', 'concept' => 'Agosto',
            'amount' => 5800, 'currency' => 'MXN', 'exchange_rate' => 1, 'due_date' => now()->addDays(10)->toDateString(),
        ]);
        ClientPayment::create([ // a 4 meses: fuera de la lista
            'client_id' => $client->id, 'type' => 'mensualidad', 'status' => 'programado', 'concept' => 'Diciembre',
            'amount' => 5800, 'currency' => 'MXN', 'exchange_rate' => 1, 'due_date' => now()->addMonths(4)->toDateString(),
        ]);

        $this->actingAs($this->admin)->get(route('banking.receivables'))
            ->assertInertia(fn ($p) => $p->component('Banking/Receivables')
                ->has('clients', 1)
                ->where('clients.0.buckets.d31_60', 6655.5)
                ->where('clients.0.buckets.por_vencer', 6655.5)
                ->where('totals.overdue', 6655.5)
                ->where('totals.future', 6655.5));
    }
}
