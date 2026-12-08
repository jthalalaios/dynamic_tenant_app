<?php

namespace App\Providers;

use App\Authorization\PermissionRegistry;
use App\Currency\ExchangeRateApiProvider;
use App\Currency\ExchangeRateProvider;
use App\Currency\ExchangeRateRepository;
use App\Media\ImageProcessor;
use App\Models\Appointment;
use App\Models\Order;
use App\Models\User;
use App\Payments\PaymentManager;
use App\Reverb\PubSubIncomingMessageHandler;
use App\Services\Chat\ChatDirectory;
use App\Support\ClientContext;
use App\Tenancy\TenantContext;
use App\Tenancy\Themes;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;
use Laravel\Passport\Passport;
use Laravel\Reverb\Servers\Reverb\Contracts\PubSubIncomingMessageHandler as PubSubIncomingMessageHandlerContract;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Scoped: fresh per request / queued job, never leaking a tenant across them
        $this->app->scoped(TenantContext::class);
        $this->app->scoped(ClientContext::class);
        $this->app->scoped(Themes::class);
        $this->app->scoped(ChatDirectory::class);
        $this->app->singleton(PermissionRegistry::class);
        $this->app->singleton(PaymentManager::class);
        // Limits come from config/media.php (bind, not singleton: tests change them per case)
        $this->app->bind(ImageProcessor::class, fn () => ImageProcessor::fromConfig());

        // Scoped: rates are read once per request / queued job, and a long-running worker
        // never keeps an old snapshot between jobs
        $this->app->scoped(ExchangeRateRepository::class, fn ($app) => new ExchangeRateRepository(
            $app->make('cache')->store(config('currency.exchange_rates.cache_store')),
        ));

        $this->app->bind(ExchangeRateProvider::class, fn ($app) => new ExchangeRateApiProvider(
            $app->make(HttpFactory::class),
            (string) config('currency.exchange_rates.url'),
            config('currency.exchange_rates.key'),
            (int) config('currency.exchange_rates.timeout', 10),
        ));

        // Token-only API: the OAuth authorization server routes are not exposed
        Passport::ignoreRoutes();

        // Reverb registers its own handler with singletonIf(), so this one wins: it keeps the
        // multi-node pub/sub (presence rosters, metrics) working on PHP 8.6
        $this->app->singleton(PubSubIncomingMessageHandlerContract::class, PubSubIncomingMessageHandler::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Short, stable aliases in payments.payable_type instead of class names
        Relation::morphMap([
            'order' => Order::class,
            'appointment' => Appointment::class,
        ]);

        Passport::personalAccessTokensExpireIn(now()->addMinutes(config('tenancy.auth.token_ttl_minutes')));

        // Lets $user->can('patients.view'), Gate::allows() and `can:` middleware use the dynamic ACL
        Gate::before(function (User $user, string $ability) {
            return app(PermissionRegistry::class)->exists($ability) ? $user->hasPermission($ability) : null;
        });

        RateLimiter::for('auth', fn (Request $request) => [
            Limit::perMinute(10)->by('auth-ip:'.$request->ip()),
            Limit::perMinute(5)->by('auth-email:'.strtolower((string) $request->input('email')).'|'.$request->ip()),
        ]);

        RateLimiter::for('api', fn (Request $request) => Limit::perMinute(120)->by($request->user()?->id ?: $request->ip()));

        // Chat messages per member; also caps how fast a client can flood a room
        RateLimiter::for('chat', fn (Request $request) => Limit::perMinute(30)->by('chat:'.($request->user()?->id ?: $request->ip())));

        // Provider webhooks come from a few IPs in bursts (retries, backlogs)
        RateLimiter::for('webhooks', fn (Request $request) => Limit::perMinute(600)->by('webhook:'.$request->ip()));

        // Image uploads per member: each one is decoded and resized in the request (CPU + memory)
        RateLimiter::for('uploads', fn (Request $request) => [
            Limit::perMinute(10)->by('uploads:'.($request->user()?->id ?: $request->ip())),
            Limit::perHour(100)->by('uploads-hour:'.($request->user()?->id ?: $request->ip())),
        ]);

        RateLimiter::for('verification', fn (Request $request) => Limit::perMinute(3)->by('verify:'.($request->user()?->id ?: $request->ip())));

        // Emailed links open the frontend of the account's own theme (FRONTEND_URL_DOCTOR / _MARKETPLACE)
        ResetPassword::createUrlUsing(fn (User $user, string $token) => app(Themes::class)->frontendUrl($user->tenant?->type)
            .'/reset-password?'.http_build_query(['token' => $token, 'email' => $user->getEmailForPasswordReset()]));

        // Sign the API route (relative, so it survives proxies / differing hosts), then hand its
        // parameters to the frontend page, which posts them back to that route
        VerifyEmail::createUrlUsing(function (User $user) {
            $hash = sha1($user->getEmailForVerification());
            $signed = URL::temporarySignedRoute(
                'api.v1.auth.verification.verify',
                now()->addMinutes(config('tenancy.auth.verification_ttl_minutes')),
                ['id' => $user->getKey(), 'hash' => $hash],
                absolute: false,
            );
            parse_str((string) parse_url($signed, PHP_URL_QUERY), $query);

            return app(Themes::class)->frontendUrl($user->tenant?->type)
                ."/verify-email/{$user->getKey()}/{$hash}?".http_build_query($query);
        });
    }
}
