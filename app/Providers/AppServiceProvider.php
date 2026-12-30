<?php

namespace App\Providers;

use Carbon\Carbon;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Facades\Vite;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // La frontera con la API de Claude. Los tests la sustituyen por un
        // doble: el SDK trae su propio cliente HTTP, así que `Http::fake()` no
        // lo alcanza y sin esta atadura las pruebas del agente saldrían a red.
        $this->app->bind(
            \App\Services\AI\ClaudeGateway::class,
            \App\Services\AI\AnthropicGateway::class,
        );
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Carbon::setLocale('es');
        Vite::prefetch(concurrency: 3);

        // Avisa por WhatsApp los cambios de estado y de responsable. Se apaga
        // solo mientras falte `services.whatsapp.ticket_alerts`.
        \App\Models\Ticket::observe(\App\Observers\TicketObserver::class);

        // Blade directive central para formatear importes con moneda.
        //   @money($amount)              -> usa moneda default (MXN)
        //   @money($amount, 'USD')       -> formato USD
        //   @money($amount, $doc->currency)
        // Toda vista (PDF, email) DEBE pasar por aquí en lugar de hardcodear " MXN".
        \Illuminate\Support\Facades\Blade::directive('money', function ($expression) {
            return "<?php echo app(\\App\\Support\\Money\\CurrencyService::class)->format($expression); ?>";
        });

        // Super-admin bypass: any user holding the configured admin role
        // implicitly passes every Gate/policy check. This keeps
        // authorization permission-driven everywhere else and avoids
        // sprinkling hardcoded role names through the codebase.
        Gate::before(function ($user, $ability) {
            try {
                return $user->hasRole(config('roles.admin', 'Administrador')) ? true : null;
            } catch (\Throwable $e) {
                return null;
            }
        });

        // Bancos y conciliación: solo administradores. Para el resto la gate
        // dice que no; el admin pasa por el Gate::before de arriba.
        Gate::define('manage-banking', fn ($user) => (bool) $user->isAdmin());

        // Registrar provider de Socialite para TikTok (paquete socialiteproviders/tiktok)
        if (class_exists(\SocialiteProviders\Manager\SocialiteWasCalled::class)) {
            \Illuminate\Support\Facades\Event::listen(
                \SocialiteProviders\Manager\SocialiteWasCalled::class,
                [\SocialiteProviders\TikTok\TikTokExtendSocialite::class, 'handle']
            );
        }

        // Firmas de correo: cada apertura de un correo pide sus imágenes. El
        // tope es alto a propósito: Gmail y Outlook las piden desde pocas IPs
        // compartidas por miles de usuarios. Solo frena abusos.
        \Illuminate\Support\Facades\RateLimiter::for('signature-images', fn (\Illuminate\Http\Request $request) =>
            \Illuminate\Cache\RateLimiting\Limit::perMinute(1200)->by($request->ip()));
        \Illuminate\Support\Facades\RateLimiter::for('signature-page', fn (\Illuminate\Http\Request $request) =>
            \Illuminate\Cache\RateLimiting\Limit::perMinute(60)->by($request->ip()));

        \Illuminate\Validation\Rules\Password::defaults(function () {
            return \Illuminate\Validation\Rules\Password::min(6);
        });

        if (app()->environment('production')) {
            URL::forceScheme('https');
        }

        try {
            if (\Illuminate\Support\Facades\Schema::hasTable('settings')) {
                $settings = \App\Models\Setting::pluck('value', 'key')->toArray();

                if (!empty($settings['smtp_username']) && !empty($settings['smtp_password'])) {
                    config([
                        'mail.default' => 'smtp',
                        'mail.mailers.smtp.transport' => 'smtp',
                        'mail.mailers.smtp.host' => 'smtp.gmail.com',
                        'mail.mailers.smtp.port' => 465,
                        'mail.mailers.smtp.encryption' => 'tls',
                        'mail.mailers.smtp.username' => $settings['smtp_username'],
                        'mail.mailers.smtp.password' => $settings['smtp_password'],
                        'mail.from.address' => !empty($settings['smtp_from_address']) ? $settings['smtp_from_address'] : $settings['smtp_username'],
                        'mail.from.name' => $settings['company_commercial_name'] ?? 'LunAvalos',
                    ]);
                }
            }
        } catch (\Exception $e) {
            // Ignore if DB not ready
        }
    }
}
