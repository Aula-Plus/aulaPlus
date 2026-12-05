<?php

namespace App\Providers;

use App\Contracts\StatusChangeNotifier;
use App\Listeners\LogLoginUsageEvent;
use App\Notifications\LogNotifier;
use App\Services\AI\AiInstructions;
use App\Services\AI\BedrockRequestSigner;
use App\Services\SchoolYears\SchoolYearCalendar;
use App\Support\Tenancy;
use Aws\Credentials\CredentialProvider;
use Illuminate\Auth\Events\Login;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Creation-journey steps reported by the browser (ClickUp 86e3qkxtc): at
     * most two per create form opened, so this is generous for real use and
     * still caps a misbehaving client.
     */
    public const USAGE_JOURNEY_STEPS_PER_MINUTE = 30;

    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Only implementation for now; swapping the real channel in later
        // (email/push) means rebinding this line, no caller changes.
        $this->app->bind(StatusChangeNotifier::class, LogNotifier::class);

        // Screen 26: the last closed year is read once per request (or job).
        $this->app->scoped(SchoolYearCalendar::class);

        // One instruction set per process: the job and app:ai-eval share it.
        $this->app->singleton(AiInstructions::class);

        // Bedrock with BEDROCK_AUTH=iam: the SDK's default chain resolves the
        // ECS task role (or a local AWS profile), memoized and auto-refreshed.
        $this->app->singleton(BedrockRequestSigner::class, fn () => new BedrockRequestSigner(
            CredentialProvider::memoize(CredentialProvider::defaultProvider()),
        ));
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $trustedProxies = array_filter(array_map('trim', explode(',', (string) config('app.trusted_proxies'))));
        if ($trustedProxies !== []) {
            TrustProxies::at($trustedProxies);
        }

        // A queue worker is a long-running process, so the Tenancy static
        // override survives from one job to the next. Reset it around every job:
        // each job must establish its own tenant (via Tenancy::forSchool()), and
        // one that forgets can never silently inherit the previous job's school.
        Queue::before(fn () => Tenancy::forget());
        Queue::after(fn () => Tenancy::forget());

        // Adoption-dashboard usage tracking (docs/prompts/04-seguimiento-
        // institucional.md §5): every successful SPA login fires Laravel's
        // built-in Login event via Auth::attempt() (LoginRequest::authenticate()).
        Event::listen(Login::class, LogLoginUsageEvent::class);

        // Global fallback rate limit for the whole API (wired to the "api"
        // middleware group via ->throttleApi() in bootstrap/app.php). Stricter
        // endpoint-specific limits (e.g. /login's throttle:login) still apply on
        // top of this, since middleware stacks.
        RateLimiter::for('api', fn ($request) => Limit::perMinute((int) config('limits.api_per_minute'))
            ->by($request->user()?->id ?: $request->ip()));

        // Per-IP throttle on the login endpoint (brute-force defence). The max
        // number of attempts per minute is env-driven so it can stay strict in
        // production while being relaxed for local dev (LOGIN_MAX_ATTEMPTS in
        // .env); the strict default applies whenever the env var is unset.
        RateLimiter::for('login', fn ($request) => Limit::perMinute((int) config('auth.login_max_attempts'))
            ->by($request->ip()));

        // Browser-reported creation-journey steps, per user.
        RateLimiter::for('usage-journey-steps', fn ($request) => Limit::perMinute(self::USAGE_JOURNEY_STEPS_PER_MINUTE)
            ->by($request->user()->id));

        // AI-assistant generation limits (config/limits.php): per teacher, to
        // stop scripts or loops, and per school, as a cost ceiling. Applied only
        // to the generation route, never to poll/apply/discard.
        RateLimiter::for('ai-proposal-generate', fn ($request) => [
            Limit::perHour((int) config('limits.ai_generate_per_user_per_hour'))
                ->by('user:'.$request->user()->id),
            Limit::perHour((int) config('limits.ai_generate_per_school_per_hour'))
                ->by('school:'.$request->user()->school_id),
        ]);
    }
}
