<?php

namespace Tests\Feature;

use App\Mail\BillingDocumentMail;
use App\Models\Client;
use App\Models\ClientContact;
use App\Models\ClientPayment;
use App\Models\EmailDelivery;
use App\Models\Invoice;
use App\Models\User;
use App\Support\Billing\PaymentReceiptPdf;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class BillingMailTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private Client $client;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Storage::fake('public');
        Mail::fake();
        app()[\Spatie\Permission\PermissionRegistrar::class]->forgetCachedPermissions();

        $this->admin = User::factory()->create(['email_verified_at' => now()]);
        $this->admin->assignRole(Role::findOrCreate(config('roles.admin'), 'web'));
        $this->client = Client::create(['business_name' => 'Grupo Demo', 'email' => 'dueno@demo.mx', 'contact_name' => 'Ana']);
    }

    private function payment(string $type = 'mensualidad', string $status = 'programado'): ClientPayment
    {
        return ClientPayment::create([
            'client_id' => $this->client->id, 'type' => $type, 'status' => $status, 'concept' => 'Motor de Prospectos — agosto',
            'amount' => 7000, 'currency' => 'MXN', 'exchange_rate' => 1, 'due_date' => '2026-08-15',
        ]);
    }

    public function test_monthly_receipt_no_longer_says_annual_renewal(): void
    {
        $html = view('pdf.receipt', PaymentReceiptPdf::data($this->payment()))->render();

        $this->assertStringNotContainsString('Servicios Anuales', $html);
        $this->assertStringContainsString('Cuota de servicio mensual', $html);
        $this->assertStringContainsString('Mensual', $html);
        $this->assertStringContainsString('agosto de 2026', $html);
        $this->assertStringContainsString('SOLICITUD DE PAGO', $html);

        $anticipo = view('pdf.receipt', PaymentReceiptPdf::data($this->payment('anticipo', 'registrado')))->render();
        $this->assertStringContainsString('RECIBO DE PAGO', $anticipo);
        $this->assertStringNotContainsString('Servicios Anuales', $anticipo);
    }

    public function test_receipt_says_what_the_sender_writes(): void
    {
        $html = view('pdf.receipt', PaymentReceiptPdf::data($this->payment(), 'Campaña Google Ads', "Gestión de campañas\nPeriodo: agosto"))->render();

        $this->assertStringContainsString('Campaña Google Ads', $html);
        $this->assertStringContainsString('Gestión de campañas<br />', $html);
        $this->assertStringNotContainsString('Cuota de servicio mensual', $html);
    }

    public function test_receipt_is_sent_to_several_people_with_its_custom_text(): void
    {
        ClientContact::create(['client_id' => $this->client->id, 'email' => 'contadora@demo.mx', 'role' => 'Contadora']);
        $payment = $this->payment();

        $this->actingAs($this->admin)->post(route('payments.send-receipt', $payment), [
            'recipients' => ['dueno@demo.mx', 'Contadora@Demo.mx ', 'pagos@demo.mx'],
            'subject' => 'Solicitud de pago agosto', 'message' => "Hola,\nadjunto.", 'title' => 'Campaña Google Ads',
            'description' => 'Agosto', 'save_new' => true,
        ])->assertSessionHasNoErrors();

        // Uno por destinatario, cada quien solo, y una copia a facturación.
        Mail::assertSentCount(4);
        foreach (['dueno@demo.mx', 'contadora@demo.mx', 'pagos@demo.mx', 'facturacion@lunavalos.com'] as $email) {
            Mail::assertSent(BillingDocumentMail::class, fn ($m) => $m->hasTo($email) && count($m->to) === 1 && ! $m->bcc && ! $m->cc
                && $m->subjectLine === 'Solicitud de pago agosto' && count($m->files) === 1 && str_ends_with($m->files[0]['name'], '.pdf'));
        }

        $delivery = EmailDelivery::sole();
        $this->assertSame(['dueno@demo.mx', 'contadora@demo.mx', 'pagos@demo.mx'], $delivery->recipients);
        // Solo el correo escrito a mano se guardó como contacto nuevo.
        $this->assertSame(['contadora@demo.mx', 'pagos@demo.mx'], ClientContact::orderBy('id')->pluck('email')->all());
    }

    public function test_invoice_goes_with_pdf_and_xml_and_rejects_bad_emails(): void
    {
        $payment = $this->payment('mensualidad', 'facturado');
        Storage::disk('public')->put('invoices/1/f1.pdf', 'PDF');
        Storage::disk('public')->put('invoices/1/f1.xml', '<xml/>');
        $invoice = Invoice::create([
            'client_id' => $this->client->id, 'client_payment_id' => $payment->id, 'status' => 'issued', 'cfdi_type' => 'I',
            'payment_method' => 'PUE', 'currency' => 'MXN', 'subtotal' => 7000, 'total' => 8032.5, 'series' => 'R', 'folio' => '7',
            'pdf_path' => 'invoices/1/f1.pdf', 'xml_path' => 'invoices/1/f1.xml', 'facturama_id' => 'f1',
        ]);

        $this->actingAs($this->admin)->post(route('invoices.send', $invoice), [
            'recipients' => ['no-es-correo'], 'subject' => 'x', 'message' => 'y',
        ])->assertSessionHasErrors('recipients.0');

        $this->actingAs($this->admin)->post(route('invoices.send', $invoice), [
            'recipients' => ['dueno@demo.mx', 'contadora@demo.mx'], 'subject' => 'Factura R7', 'message' => 'Adjunto', 'attach_xml' => true, 'copy_me' => true,
        ])->assertSessionHasNoErrors();

        Mail::assertSentCount(3);
        Mail::assertSent(BillingDocumentMail::class, fn ($m) => $m->hasTo('contadora@demo.mx') && count($m->to) === 1 && ! $m->bcc
            && collect($m->files)->pluck('name')->all() === ['Factura-R7.pdf', 'Factura-R7.xml']);
        // La copia de facturación lleva la copia oculta de quien envía.
        Mail::assertSent(BillingDocumentMail::class, fn ($m) => $m->hasTo('facturacion@lunavalos.com') && $m->hasBcc($this->admin->email));
        $this->assertSame('invoice', EmailDelivery::sole()->document_type);
    }

    public function test_contacts_are_managed_and_feed_the_address_book(): void
    {
        $profile = $this->client->billingProfiles()->create(['name' => 'Uno', 'legal_name' => 'UNO', 'rfc' => 'UNO010101AB1', 'tax_regime' => '601', 'tax_zip_code' => '25900', 'email' => 'facturas@uno.mx']);

        $this->actingAs($this->admin)->post(route('client-contacts.store', $this->client), [
            'email' => 'Contadora@Demo.mx', 'name' => 'Laura', 'role' => 'Contadora', 'billing_profile_id' => $profile->id, 'receives_invoices' => true, 'receives_receipts' => false,
        ])->assertSessionHasNoErrors();
        $this->actingAs($this->admin)->post(route('client-contacts.store', $this->client), ['email' => 'contadora@demo.mx'])
            ->assertSessionHasErrors('email');

        $book = collect(\App\Http\Controllers\BillingMailController::addressBook($this->client->fresh()));
        $this->assertSame(['contadora@demo.mx', 'dueno@demo.mx', 'facturas@uno.mx'], $book->pluck('email')->all());
        $this->assertFalse($book->firstWhere('email', 'contadora@demo.mx')['receives_receipts']);

        $this->assertSame(['dueno@demo.mx'], ClientContact::receiptRecipientsFor($this->client));

        $contact = ClientContact::sole();
        $this->actingAs($this->admin)->delete(route('client-contacts.destroy', $contact))->assertSessionHasNoErrors();
        $this->assertSame(0, ClientContact::count());
    }
}
