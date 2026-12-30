<?php

namespace Tests\Feature;

use App\Models\BankAccount;
use App\Models\BankMovement;
use App\Models\Client;
use App\Models\ClientBankIdentifier;
use App\Models\ClientPayment;
use App\Models\FiscalEntity;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class BankReconciliationTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private BankAccount $account;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        app()[\Spatie\Permission\PermissionRegistrar::class]->forgetCachedPermissions();

        $this->admin = User::factory()->create(['email_verified_at' => now()]);
        $this->admin->assignRole(Role::findOrCreate(config('roles.admin'), 'web'));

        $entity = FiscalEntity::create([
            'name' => 'Moral', 'legal_name' => 'EMPRESA DEMO SA DE CV', 'rfc' => 'EDE010101AB1',
            'person_type' => 'moral', 'tax_regime' => '601',
        ]);
        $this->account = BankAccount::create([
            'fiscal_entity_id' => $entity->id, 'bank' => 'Banamex', 'alias' => 'Banamex cheques', 'currency' => 'MXN',
        ]);
    }

    private function csv(array $lines): UploadedFile
    {
        $content = "FECHA,CONCEPTO,CARGO,ABONO,SALDO,REFERENCIA\n" . implode("\n", $lines) . "\n";

        return UploadedFile::fake()->createWithContent('estado.csv', $content);
    }

    private function payment(Client $client, float $amount, string $due, string $status = 'programado'): ClientPayment
    {
        return ClientPayment::create([
            'client_id' => $client->id, 'type' => 'mensualidad', 'status' => $status,
            'concept' => "Mensualidad {$due}", 'amount' => $amount, 'currency' => 'MXN', 'exchange_rate' => 1, 'due_date' => $due,
        ]);
    }

    public function test_only_admins_can_see_banking(): void
    {
        $staff = User::factory()->create(['email_verified_at' => now()]);
        $staff->assignRole(Role::findOrCreate('Web Developer', 'web'));

        $this->actingAs($staff)->get(route('banking.index'))->assertForbidden();
        $this->actingAs($staff)->get(route('banking.reconcile'))->assertForbidden();
        $this->actingAs($staff)->post(route('banking.imports.store'), [])->assertForbidden();

        $this->actingAs($this->admin)->get(route('banking.index'))->assertOk();
        $this->actingAs($this->admin)->get(route('banking.reconcile'))->assertOk();
    }

    public function test_preview_writes_nothing_and_import_proposes_the_payment(): void
    {
        $client = Client::create(['business_name' => 'Querendona', 'legal_name' => 'PROCESOS LA QUERENDONA SA DE CV']);
        $older = $this->payment($client, 5800, '2026-07-01');
        $this->payment($client, 5800, '2026-08-01');

        $file = fn () => $this->csv([
            '06/08/2026,PAGO RECIBIDO DE BANORTE POR ORDEN DE PROCESOS LA QUERENDONA SA DE C CTA.ORDENANTE 072180001234567890 REF.0260806,,5800.00,10000.00,R1',
            '07/08/2026,COMISION,50.00,,9950.00,R2',
        ]);

        $this->actingAs($this->admin)->post(route('banking.imports.store'), [
            'bank_account_id' => $this->account->id, 'file' => $file(), 'step' => 'preview',
        ])->assertSessionHas('import_summary', fn ($s) => $s['imported'] === 2 && $s['with_payment'] === 1);
        $this->assertSame(0, BankMovement::count());

        $this->actingAs($this->admin)->post(route('banking.imports.store'), [
            'bank_account_id' => $this->account->id, 'file' => $file(), 'step' => 'import',
        ])->assertRedirect();

        $deposit = BankMovement::where('flow', 'ingreso')->sole();
        $this->assertSame($client->id, $deposit->client_id);
        // El de vencimiento más viejo primero.
        $this->assertSame($older->id, $deposit->suggested_client_payment_id);
        $this->assertSame('072180001234567890', $deposit->counterparty_account);

        // Volver a subir el mismo archivo no duplica.
        $this->actingAs($this->admin)->post(route('banking.imports.store'), [
            'bank_account_id' => $this->account->id, 'file' => $file(), 'step' => 'preview',
        ])->assertSessionHas('import_summary', fn ($s) => $s['imported'] === 0 && $s['duplicated'] === 2);
    }

    public function test_confirm_updates_cobranza_learns_the_account_and_can_be_undone(): void
    {
        $client = Client::create(['business_name' => 'Pier 5']);
        $payment = $this->payment($client, 2000, '2026-08-01');
        $movement = BankMovement::create([
            'bank_account_id' => $this->account->id, 'date' => '2026-08-07', 'description' => 'PAGO RECIBIDO',
            'flow' => 'ingreso', 'amount' => 2000, 'fingerprint' => 'x1', 'reference' => 'REF9',
            'counterparty_name' => 'PIER 5, S.A de C.V.', 'counterparty_account' => '638180000123456789',
        ]);

        $this->actingAs($this->admin)->post(route('banking.movements.confirm', $movement), ['payment_ids' => [$payment->id]])
            ->assertSessionHasNoErrors();

        $payment->refresh();
        $this->assertSame('registrado', $payment->status);
        $this->assertSame('2026-08-07', $payment->paid_at->toDateString());
        $this->assertSame('transferencia', $payment->payment_method);
        $this->assertSame('conciliado', $movement->fresh()->reconciliation_status);
        $this->assertDatabaseHas('client_bank_identifiers', ['kind' => 'account', 'value' => '638180000123456789', 'client_id' => $client->id]);

        // Ya pagado: no aparece en "faltan de pagar".
        $this->actingAs($this->admin)->get(route('banking.reconcile'))
            ->assertInertia(fn ($page) => $page->component('Banking/Reconcile')->where('outstanding', []));

        $this->actingAs($this->admin)->post(route('banking.movements.undo', $movement))->assertSessionHasNoErrors();
        $payment->refresh();
        $this->assertSame('programado', $payment->status);
        $this->assertNull($payment->paid_at);
        $this->assertSame('pendiente', $movement->fresh()->reconciliation_status);
        // Al volver a pendiente se reconoce solo, por la cuenta aprendida.
        $this->assertSame($payment->id, $movement->fresh()->suggested_client_payment_id);
    }

    public function test_unpaid_clients_show_as_outstanding(): void
    {
        $client = Client::create(['business_name' => 'Moroso']);
        $this->payment($client, 1500, now()->subDays(10)->toDateString());
        $this->payment($client, 1500, now()->addDays(20)->toDateString());

        $this->actingAs($this->admin)->get(route('banking.reconcile'))
            ->assertInertia(fn ($page) => $page
                ->has('outstanding', 1)
                ->where('outstanding.0.client', 'Moroso')
                ->where('outstanding.0.count', 1));
    }

    public function test_deposit_without_scheduled_payment_registers_a_new_one(): void
    {
        $client = Client::create(['business_name' => 'Nuevo']);
        $movement = BankMovement::create([
            'bank_account_id' => $this->account->id, 'date' => '2026-08-07', 'description' => 'DEPOSITO',
            'flow' => 'ingreso', 'amount' => 999, 'fingerprint' => 'x2',
        ]);

        $this->actingAs($this->admin)->post(route('banking.movements.confirm', $movement), [
            'client_id' => $client->id, 'concept' => 'Logo',
        ])->assertSessionHasNoErrors();

        $this->assertDatabaseHas('client_payments', ['client_id' => $client->id, 'concept' => 'Logo', 'status' => 'registrado', 'amount' => 999]);

        $this->actingAs($this->admin)->post(route('banking.movements.undo', $movement));
        $this->assertDatabaseMissing('client_payments', ['concept' => 'Logo']);
    }

    public function test_statement_from_another_account_is_rejected(): void
    {
        $this->account->update(['clabe' => '002078701234567891']);

        $importer = new \App\Services\Banking\StatementImporter();
        $method = new \ReflectionMethod($importer, 'ensureSameAccount');

        $this->expectException(\App\Services\Banking\StatementRejected::class);
        $method->invoke($importer, $this->account, ['clabe' => '012180000000000000', 'account_number' => null]);
    }

    public function test_amount_match_considers_iva_and_withholdings_by_regime(): void
    {
        $payment = new ClientPayment(['amount' => 5800, 'currency' => 'MXN']);
        $m = fn (int $cents, ?string $regime) => \App\Services\Banking\PaymentMatcher::amountMatch($payment, $cents, $regime);

        $this->assertSame('monto exacto', $m(580000, '601'));
        $this->assertSame('monto + IVA', $m(672800, '601'));
        // RESICO: 5,800 + 928 IVA − 72.50 ISR = 6,655.50
        $this->assertStringContainsString('RESICO', $m(665550, '626'));
        $this->assertNull($m(665550, '601'));
        // PF act. empresarial: 5,800 + 928 − 618.67 IVA ret. − 580 ISR = 5,529.33
        $this->assertStringContainsString('retenciones', $m(552933, '612'));
        $this->assertNull($m(600000, '626'));
    }
}
