<?php

namespace Tests\Feature;

use App\Models\BankAccount;
use App\Models\BankMovement;
use App\Models\Client;
use App\Models\ClientPayment;
use App\Models\Contract;
use App\Models\FiscalEntity;
use App\Models\User;
use App\Services\Banking\PaymentMatcher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Un cliente con un contrato que factura y paga desde cuatro empresas
 * (el caso de Macadam: 7,000 + 7,000 + 7,000 + 2,000 = 23,000 al mes).
 */
class BillingProfilesTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private Client $client;
    private Contract $contract;
    private BankAccount $account;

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
            'tax_regime' => '626', 'tax_zip_code' => '36500', 'csd_uploaded_at' => now(),
        ]);
        $this->account = BankAccount::create(['fiscal_entity_id' => $resico->id, 'bank' => 'Banamex', 'alias' => 'Cheques']);
        $this->client = Client::create(['business_name' => 'Grupo Demo', 'fiscal_entity_id' => $resico->id]);
        $this->contract = Contract::create(['client_id' => $this->client->id, 'contract_number' => 'CT-TEST-1', 'status' => 'signed', 'token' => 'tok', 'monthly_amount' => 23000, 'total_amount' => 69000]);

        foreach (['2026-08-15', '2026-09-15', '2026-10-15'] as $i => $due) {
            ClientPayment::create([
                'client_id' => $this->client->id, 'contract_id' => $this->contract->id, 'type' => 'mensualidad', 'status' => 'programado',
                'concept' => 'Mensualidad ' . ($i + 1), 'amount' => 23000, 'currency' => 'MXN', 'exchange_rate' => 1, 'due_date' => $due, 'installment_number' => $i + 1,
            ]);
        }

        foreach ([
            ['Almacenes Uno', 'ALMACENES UNO', 'AUN131016QK6', 7000],
            ['Almacenes Dos', 'ALMACENES DOS', 'ADO140108RQ0', 7000],
            ['Servicios Tres', 'SERVICIOS TRES', 'STR131016PF8', 7000],
            ['Constructora Cuatro', 'CONSTRUCTORA CUATRO', 'CCU971126LL9', 2000],
        ] as [$name, $legal, $rfc, $share]) {
            $this->actingAs($this->admin)->post(route('billing-profiles.store', $this->client), [
                'name' => $name, 'legal_name' => $legal, 'rfc' => $rfc, 'tax_regime' => '601', 'cfdi_use' => 'G03',
                'tax_zip_code' => '25900', 'share_amount' => $share, 'is_active' => true,
            ])->assertSessionHasNoErrors();
        }
    }

    private function split(): void
    {
        $this->actingAs($this->admin)->post(route('contracts.payments.split', $this->contract))->assertSessionHasNoErrors();
    }

    public function test_each_monthly_payment_is_split_into_one_per_company_and_can_be_merged_back(): void
    {
        $this->split();

        $august = ClientPayment::where('due_date', '2026-08-15')->orderBy('id')->get();
        $this->assertSame([7000.0, 7000.0, 7000.0, 2000.0], $august->map(fn ($p) => (float) $p->amount)->all());
        $this->assertSame('Mensualidad 1 — Almacenes Dos', $august[1]->concept);
        $this->assertSame(12, ClientPayment::count());
        $this->assertEquals(69000, ClientPayment::sum('amount'));

        $this->actingAs($this->admin)->post(route('contracts.payments.merge', $this->contract))->assertSessionHasNoErrors();
        $this->assertSame(3, ClientPayment::count());
        $this->assertSame('Mensualidad 1', ClientPayment::orderBy('id')->first()->concept);
        $this->assertEquals(69000, ClientPayment::sum('amount'));
    }

    public function test_each_deposit_is_matched_to_its_own_company_even_with_the_same_amount(): void
    {
        $this->split();

        $deposit = fn (string $who, string $fp) => BankMovement::create([
            'bank_account_id' => $this->account->id, 'date' => '2026-08-21', 'description' => "PAGO RECIBIDO POR ORDEN DE {$who}",
            'flow' => 'ingreso', 'amount' => 8032.50, 'fingerprint' => $fp, 'counterparty_name' => $who,
        ]);
        $dos = $deposit('ALMACENES DOS SA DE CV', 'd1');
        $uno = $deposit('ALMACENES UNO SA DE CV', 'd2');
        (new PaymentMatcher())->suggest([$dos, $uno]);

        // 7,000 + IVA − 1.25 % ISR = 8,032.50, y cada uno a su empresa, aunque el monto sea igual.
        $this->assertSame('Mensualidad 1 — Almacenes Dos', ClientPayment::find($dos->suggested_client_payment_id)->concept);
        $this->assertSame('Mensualidad 1 — Almacenes Uno', ClientPayment::find($uno->suggested_client_payment_id)->concept);
        $this->assertStringContainsString('(Almacenes Dos)', $dos->suggestion_reason);
    }

    public function test_invoice_goes_to_the_company_of_the_payment_with_its_withholding(): void
    {
        Http::fake([
            '*/api-lite/3/cfdis' => Http::response(['Id' => 'f1', 'Folio' => '1', 'Complement' => ['TaxStamp' => ['Uuid' => 'u1']]]),
            '*/cfdi/*/issuedLite/*' => Http::response(['Content' => base64_encode('x')]),
        ]);
        $this->split();
        $payment = ClientPayment::where('concept', 'Mensualidad 1 — Constructora Cuatro')->sole();

        $this->actingAs($this->admin)->post(route('invoices.issueForPayment', $payment))->assertSessionHasNoErrors();

        Http::assertSent(fn (Request $r) => ($r->data()['Receiver']['Rfc'] ?? null) === 'CCU971126LL9'
            && $r['Receiver']['Name'] === 'CONSTRUCTORA CUATRO' && $r['Receiver']['TaxZipCode'] === '25900'
            && $r['Items'][0]['Total'] == 2295.0); // 2,000 + 320 − 25
    }

    public function test_receivables_show_how_much_each_company_owes(): void
    {
        $this->split();
        $this->travelTo('2026-09-20');

        $this->actingAs($this->admin)->get(route('banking.receivables'))
            ->assertInertia(fn ($p) => $p
                ->where('clients.0.by_billing', fn ($rows) => collect($rows)->firstWhere('name', 'Almacenes Uno')['total'] == 8032.5 * 3
                    && collect($rows)->firstWhere('name', 'Constructora Cuatro')['overdue'] == 2295.0 * 2));
    }

    private function profile(string $name): \App\Models\ClientBillingProfile
    {
        return \App\Models\ClientBillingProfile::withTrashed()->where('name', $name)->sole();
    }

    public function test_deleting_a_company_can_move_its_pending_payments_into_another_one(): void
    {
        $this->split();
        $cuatro = $this->profile('Constructora Cuatro');
        $uno = $this->profile('Almacenes Uno');

        $this->actingAs($this->admin)->delete(route('billing-profiles.destroy', $cuatro), ['mode' => 'move', 'target_profile_id' => $uno->id])
            ->assertSessionHasNoErrors();

        $this->assertSoftDeleted($cuatro);
        // Sus 2,000 se sumaron al pago del mismo mes de Almacenes Uno.
        $this->assertEquals(9000, (float) ClientPayment::where('billing_profile_id', $uno->id)->where('due_date', 'like', '2026-08-15%')->sole()->amount);
        $this->assertSame(0, ClientPayment::where('billing_profile_id', $cuatro->id)->count());
        $this->assertEquals(69000, ClientPayment::sum('amount'));
    }

    public function test_deleting_a_company_can_drop_its_pending_payments_but_keeps_what_was_invoiced(): void
    {
        Http::fake([
            '*/api-lite/3/cfdis' => Http::response(['Id' => 'f1', 'Folio' => '1', 'Complement' => ['TaxStamp' => ['Uuid' => 'u1']]]),
            '*/cfdi/*/issuedLite/*' => Http::response(['Content' => base64_encode('x')]),
        ]);
        $this->split();
        $cuatro = $this->profile('Constructora Cuatro');
        $invoiced = ClientPayment::where('concept', 'Mensualidad 1 — Constructora Cuatro')->sole();
        $this->actingAs($this->admin)->post(route('invoices.issueForPayment', $invoiced))->assertSessionHasNoErrors();

        $this->actingAs($this->admin)->delete(route('billing-profiles.destroy', $cuatro), ['mode' => 'delete'])->assertSessionHasNoErrors();

        // Las dos mensualidades pendientes se quitaron; la facturada se queda, con su empresa.
        $this->assertSame(1, ClientPayment::where('billing_profile_id', $cuatro->id)->count());
        $this->assertSame('Constructora Cuatro', $invoiced->fresh()->billingProfile->name);
        $this->assertEquals(69000 - 4000, ClientPayment::sum('amount'));
    }

    public function test_re_adding_a_deleted_rfc_restores_it(): void
    {
        $cuatro = $this->profile('Constructora Cuatro');
        $this->actingAs($this->admin)->delete(route('billing-profiles.destroy', $cuatro), ['mode' => 'delete']);

        $this->actingAs($this->admin)->post(route('billing-profiles.store', $this->client), [
            'name' => 'Constructora 4', 'legal_name' => 'CONSTRUCTORA CUATRO', 'rfc' => 'CCU971126LL9', 'tax_regime' => '601',
            'cfdi_use' => 'G03', 'tax_zip_code' => '25280', 'share_amount' => 2500, 'is_active' => true,
        ])->assertSessionHasNoErrors();

        $restored = $cuatro->fresh();
        $this->assertFalse($restored->trashed());
        $this->assertSame('Constructora 4', $restored->name);
    }

    public function test_deactivated_company_is_left_out_and_resplit_applies_new_shares(): void
    {
        $this->split();
        $tres = $this->profile('Servicios Tres');
        $this->actingAs($this->admin)->post(route('billing-profiles.toggle', $tres))->assertSessionHasNoErrors();
        $this->assertFalse($tres->fresh()->is_active);

        // Uno sube su parte; se recalcula el reparto de lo pendiente.
        $uno = $this->profile('Almacenes Uno');
        $this->actingAs($this->admin)->put(route('billing-profiles.update', $uno), array_merge($uno->only(['name', 'legal_name', 'rfc', 'tax_regime', 'cfdi_use', 'tax_zip_code']), ['share_amount' => 14000, 'is_active' => true]))
            ->assertSessionHasNoErrors();
        $this->actingAs($this->admin)->post(route('billing-profiles.resplit', $this->client))->assertSessionHasNoErrors();

        $august = ClientPayment::where('due_date', 'like', '2026-08-15%')->with('billingProfile')->get()
            ->mapWithKeys(fn ($p) => [$p->billingProfile->name => (float) $p->amount]);
        $this->assertEquals(['Almacenes Uno' => 14000, 'Almacenes Dos' => 7000, 'Constructora Cuatro' => 2000], $august->all());
        $this->assertEquals(69000, ClientPayment::sum('amount'));
    }
}
