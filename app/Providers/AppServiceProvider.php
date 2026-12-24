<?php

namespace App\Providers;

use App\Enums\AcademicsTab;
use App\Http\Middleware\SetCurrentSchool;
use App\Listeners\AuditLogSubscriber;
use App\Listeners\LogSpamDetected;
use App\Listeners\SignedInMarkerSubscriber;
use App\Models\User;
use App\Support\ClientNetwork;
use App\Tenant\CurrentSchool;
use Carbon\CarbonImmutable;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Contracts\Validation\UncompromisedVerifier;
use Illuminate\Contracts\View\View as ViewContract;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Request;
use Illuminate\Log\Context\Repository as ContextRepository;
use Illuminate\Mail\Markdown;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\View;
use Illuminate\Support\Once;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\NotPwnedVerifier;
use Illuminate\Validation\Rules\Password;
use Livewire\Livewire;
use Spatie\Honeypot\Events\SpamDetectedEvent;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->configureBreachedPasswordCheck();
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->configureDefaults();
        $this->configurePasswordRules();

        RateLimiter::for('invitation-token', function (Request $request): Limit {
            // Higher than the POST acceptance limiter so bulk onboarding on shared school Wi-Fi/NAT
            // does not block legitimate invite links; 238-bit tokens are infeasible to brute-force.
            return Limit::perMinute(120)->by(ClientNetwork::fromIp($request->ip()));
        });

        Event::subscribe(AuditLogSubscriber::class);
        Event::subscribe(SignedInMarkerSubscriber::class);
        Event::listen(SpamDetectedEvent::class, LogSpamDetected::class);

        Gate::define(
            AcademicsTab::ABILITY,
            static fn (User $user): bool => AcademicsTab::anyVisibleTo($user),
        );

        Livewire::addPersistentMiddleware([
            SetCurrentSchool::class,
        ]);

        Context::dehydrating(static function (ContextRepository $context): void {
            CurrentSchool::dehydrate($context);
        });

        $this->app->terminating(static function (): void {
            Once::flush();
            Livewire::flushState();

            $user = auth()->user();
            SetCurrentSchool::cleanupFromMiddleware($user instanceof User ? $user : null);
        });

        View::composer(['*app.sidebar', '*app.header'], function (ViewContract $view): void {
            $schoolId = CurrentSchool::id();
            $dashboardUrl = $schoolId !== null
                ? route('dashboard', ['school' => $schoolId])
                : route('schools.index');

            $view->with('dashboardUrl', $dashboardUrl);
        });

        View::composer(['*app.sidebar', '*app.header'], function (ViewContract $view): void {
            $user = auth()->user();
            $activeSchools = $user instanceof User ? $user->cachedActiveSchools() : collect();

            $view->with(
                'switchableSchools',
                $activeSchools->count() >= 2 ? $activeSchools : collect(),
            );
        });
    }

    /**
     * Give up on the breached-password service after 5 seconds instead of Laravel's 30.
     *
     * If the service is slow or down the password is accepted either way, so a short limit
     * only stops sign-up and password changes from hanging. The verifier is extended rather
     * than bound because Laravel registers it lazily, which would replace a plain binding.
     */
    protected function configureBreachedPasswordCheck(): void
    {
        $this->app->extend(
            UncompromisedVerifier::class,
            fn (UncompromisedVerifier $verifier, Application $app): UncompromisedVerifier => new NotPwnedVerifier($app->make(HttpFactory::class), 5),
        );
    }

    /**
     * Configure default behaviors for production-ready applications.
     */
    protected function configureDefaults(): void
    {
        Model::shouldBeStrict(! app()->isProduction());

        Date::use(CarbonImmutable::class);

        Markdown::withSecuredEncoding();

        DB::prohibitDestructiveCommands(
            app()->isProduction(),
        );
    }

    /**
     * Require at least 12 characters in every environment, so local testing matches production.
     *
     * The breached-password check calls an outside service, so only local machines and tests
     * skip it. Every other environment gets it, including one with a mistyped APP_ENV.
     */
    protected function configurePasswordRules(): void
    {
        Password::defaults(function (): Password {
            $rule = Password::min(12);

            return app()->environment(['local', 'testing']) ? $rule : $rule->uncompromised();
        });
    }
}
