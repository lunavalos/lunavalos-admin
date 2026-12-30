<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\Invoice;
use App\Models\Ticket;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class GlobalSearchTest extends TestCase
{
    use RefreshDatabase;

    private Client $acme;
    private Client $globex;
    private ?User $staffCreator = null;

    protected function setUp(): void
    {
        parent::setUp();
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        Role::firstOrCreate(['name' => config('roles.client'), 'guard_name' => 'web']);
        Role::firstOrCreate(['name' => config('roles.admin'), 'guard_name' => 'web']);
        foreach (['Ver Facturas', 'Ver Clientes', 'Ver Tickets'] as $p) {
            Permission::firstOrCreate(['name' => $p, 'guard_name' => 'web']);
        }

        $this->acme = Client::create(['business_name' => 'Acme Zeta', 'contact_name' => 'A', 'email' => 'a@example.com']);
        $this->globex = Client::create(['business_name' => 'Globex Zeta', 'contact_name' => 'G', 'email' => 'g@example.com']);
    }

    private function ticket(array $attrs): Ticket
    {
        $this->staffCreator ??= User::factory()->create();

        return Ticket::create(array_merge([
            'creator_id' => $this->staffCreator->id,
            'title'    => 'Zeta ticket',
            'content'  => 'x',
            'priority' => 'Media',
            'status'   => 'Pendiente',
        ], $attrs));
    }

    private function invoice(Client $client, string $folio): Invoice
    {
        return Invoice::create([
            'client_id' => $client->id,
            'series'    => 'A',
            'folio'     => $folio,
            'uuid'      => 'uuid-' . $folio,
            'total'     => 100,
            'issued_at' => now(),
        ]);
    }

    private function clientUser(Client $client): User
    {
        $user = User::factory()->create(['client_id' => $client->id, 'email_verified_at' => now()]);
        $user->assignRole(config('roles.client'));

        return $user;
    }

    private function search(User $user, string $q): array
    {
        return $this->actingAs($user)
            ->getJson(route('search', ['q' => $q]))
            ->assertOk()
            ->json('results');
    }

    public function test_short_queries_return_nothing(): void
    {
        $admin = User::factory()->create(['email_verified_at' => now()]);
        $admin->assignRole(config('roles.admin'));

        $this->assertSame([], $this->search($admin, 'z'));
    }

    public function test_guests_cannot_search(): void
    {
        $this->getJson(route('search', ['q' => 'zeta']))->assertUnauthorized();
    }

    public function test_client_only_sees_their_own_or_visible_tickets(): void
    {
        $user = $this->clientUser($this->acme);
        $other = $this->clientUser($this->globex);

        $own     = $this->ticket(['title' => 'Zeta propio', 'creator_id' => $user->id, 'client_id' => $this->acme->id]);
        $visible = $this->ticket(['title' => 'Zeta visible', 'client_id' => $this->acme->id, 'visible_to_client' => true]);
        $hidden  = $this->ticket(['title' => 'Zeta interno', 'client_id' => $this->acme->id, 'visible_to_client' => false]);
        $foreign = $this->ticket(['title' => 'Zeta ajeno', 'creator_id' => $other->id, 'client_id' => $this->globex->id, 'visible_to_client' => true]);

        $ids = collect($this->search($user, 'zeta'))->where('type', 'ticket')->pluck('id')->all();

        $this->assertEqualsCanonicalizing([$own->id, $visible->id], $ids);
        $this->assertNotContains($hidden->id, $ids);
        $this->assertNotContains($foreign->id, $ids);
    }

    public function test_client_never_gets_invoices_or_clients(): void
    {
        $user = $this->clientUser($this->acme);
        $this->invoice($this->acme, '555');

        $types = collect($this->search($user, 'zeta'))->pluck('type')->unique()->all();
        $this->assertNotContains('invoice', $types);
        $this->assertNotContains('client', $types);

        $this->assertSame([], collect($this->search($user, '555'))->where('type', 'invoice')->all());
    }

    public function test_internal_user_without_permissions_gets_nothing(): void
    {
        $user = User::factory()->create(['email_verified_at' => now()]);
        $this->ticket(['title' => 'Zeta interno', 'client_id' => $this->acme->id]);
        $this->invoice($this->acme, '777');

        $this->assertSame([], $this->search($user, 'zeta'));
    }

    public function test_permissions_unlock_each_section(): void
    {
        $user = User::factory()->create(['email_verified_at' => now()]);
        $user->givePermissionTo('Ver Facturas');
        $this->invoice($this->acme, '777');

        $types = collect($this->search($user, 'zeta'))->pluck('type')->unique()->values()->all();
        $this->assertSame(['invoice'], $types);
    }

    public function test_admin_finds_tickets_by_number_and_invoices_by_folio(): void
    {
        $admin = User::factory()->create(['email_verified_at' => now()]);
        $admin->assignRole(config('roles.admin'));
        $ticket = $this->ticket(['title' => 'Otro', 'client_id' => $this->acme->id]);
        $this->invoice($this->globex, '9911');

        $byId = collect($this->search($admin, "#{$ticket->id}"))->where('type', 'ticket')->pluck('id');
        $this->assertContains($ticket->id, $byId);

        $byFolio = collect($this->search($admin, '9911'))->where('type', 'invoice');
        $this->assertCount(1, $byFolio);
    }

    public function test_like_wildcards_are_escaped(): void
    {
        $admin = User::factory()->create(['email_verified_at' => now()]);
        $admin->assignRole(config('roles.admin'));

        $this->assertSame([], collect($this->search($admin, '%%'))->where('type', 'client')->values()->all());
    }
}
