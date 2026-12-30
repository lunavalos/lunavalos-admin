<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class ClientEditBillingProfilesTest extends TestCase
{
    use RefreshDatabase;

    public function test_client_edit_page_lists_its_billing_profiles(): void
    {
        $this->withoutVite();
        $admin = User::factory()->create(['email_verified_at' => now()]);
        $admin->assignRole(Role::findOrCreate(config('roles.admin'), 'web'));
        $client = Client::create(['business_name' => 'Grupo Demo']);
        $client->billingProfiles()->create(['name' => 'Uno', 'legal_name' => 'UNO', 'rfc' => 'UNO010101AB1', 'tax_regime' => '601', 'tax_zip_code' => '25900', 'share_amount' => 7000]);

        $this->actingAs($admin)->get(route('clients.edit', $client))
            ->assertOk()
            ->assertInertia(fn ($p) => $p->component('Clients/Edit')->where('billingProfiles.0.name', 'Uno')->where('billingProfiles.0.pending_count', 0));
    }
}
