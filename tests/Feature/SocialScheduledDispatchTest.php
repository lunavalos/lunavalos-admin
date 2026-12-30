<?php

namespace Tests\Feature;

use App\Jobs\PublishSocialPostJob;
use App\Models\Client;
use App\Models\SocialAccount;
use App\Models\SocialPost;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Queue;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * `social:dispatch-scheduled` corre cada 5 minutos, pero publicar en una red
 * puede tardar más que eso (subir un video a Instagram, por ejemplo) o la cola
 * puede ir retrasada. Mientras el post siguiera en `scheduled` la siguiente
 * corrida lo volvía a encolar y la red recibía la publicación duplicada.
 *
 * El comando ahora reclama el post —lo pasa a `publishing`— antes de encolarlo.
 */
class SocialScheduledDispatchTest extends TestCase
{
    use RefreshDatabase;

    private function postProgramado(\DateTimeInterface|string $cuando): SocialPost
    {
        $client = Client::create(['business_name' => 'Demo']);

        return SocialPost::create([
            'client_id'    => $client->id,
            'body'         => 'Programado',
            'status'       => SocialPost::STATUS_SCHEDULED,
            'scheduled_at' => $cuando,
        ]);
    }

    public function test_encola_el_post_cuya_hora_ya_paso(): void
    {
        Queue::fake();

        $post = $this->postProgramado(now()->subMinute());

        $this->artisan('social:dispatch-scheduled')->assertSuccessful();

        Queue::assertPushed(PublishSocialPostJob::class, fn ($job) => $job->socialPostId === $post->id);
        $this->assertSame(SocialPost::STATUS_PUBLISHING, $post->fresh()->status);
    }

    public function test_no_encola_el_post_cuya_hora_no_ha_llegado(): void
    {
        Queue::fake();

        $post = $this->postProgramado(now()->addHour());

        $this->artisan('social:dispatch-scheduled')->assertSuccessful();

        Queue::assertNothingPushed();
        $this->assertSame(SocialPost::STATUS_SCHEDULED, $post->fresh()->status);
    }

    public function test_no_encola_dos_veces_el_mismo_post(): void
    {
        Queue::fake();

        $this->postProgramado(now()->subMinute());

        $this->artisan('social:dispatch-scheduled')->assertSuccessful();
        // Segunda corrida cinco minutos después, con el job todavía en la cola.
        $this->artisan('social:dispatch-scheduled')->assertSuccessful();

        Queue::assertPushed(PublishSocialPostJob::class, 1);
    }

    /**
     * El compositor usa `datetime-local` (hora local, sin zona). Antes esa hora
     * se guardaba como si fuera UTC: programar a las 15:00 de CDMX quedaba seis
     * horas antes y el post salía en la siguiente corrida del comando.
     */
    public function test_la_hora_programada_con_zona_horaria_se_guarda_en_utc(): void
    {
        Queue::fake();
        Carbon::setTestNow('2026-12-21 16:00:00'); // 10:00 en CDMX

        $user = User::factory()->create(['client_id' => null, 'email_verified_at' => now()]);
        $user->assignRole(Role::findOrCreate(config('roles.admin'), 'web'));

        $client  = Client::create(['business_name' => 'Demo']);
        $account = SocialAccount::create([
            'client_id' => $client->id, 'provider' => 'facebook',
            'provider_user_id' => '1', 'name' => 'FB', 'access_token' => 'tok',
        ]);

        $this->actingAs($user)
            ->post("/social/clients/{$client->id}/posts", [
                'account_ids'  => [$account->id],
                'action'       => 'schedule',
                'body'         => 'Para la tarde',
                'scheduled_at' => '2026-12-21T15:00:00-06:00', // 21:00 UTC
            ])
            ->assertRedirect();

        $post = SocialPost::firstOrFail();
        $this->assertSame('2026-12-21 21:00:00', $post->getRawOriginal('scheduled_at'));

        $this->artisan('social:dispatch-scheduled')->assertSuccessful();

        Queue::assertNothingPushed();
        $this->assertSame(SocialPost::STATUS_SCHEDULED, $post->fresh()->status);

        Carbon::setTestNow();
    }
}
