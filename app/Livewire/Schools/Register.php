<?php

namespace App\Livewire\Schools;

use App\Actions\Schools\RegisterSchool;
use App\Enums\IndianState;
use App\Enums\SchoolBoard;
use App\Livewire\Forms\RegisterSchoolForm;
use App\Models\User;
use App\Support\ClientNetwork;
use Carbon\CarbonInterval;
use Illuminate\Contracts\View\View;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;
use Spatie\Honeypot\Http\Livewire\Concerns\HoneypotData;
use Spatie\Honeypot\Http\Livewire\Concerns\UsesSpamProtection;
use Throwable;

/**
 * @property-read list<IndianState> $states
 * @property-read list<SchoolBoard> $boards
 */
#[Layout('layouts::auth.card')]
#[Title('Register your school')]
class Register extends Component
{
    use UsesSpamProtection;

    private const int MAX_ATTEMPTS_PER_IP = 30;

    private const int MAX_ATTEMPTS_PER_EMAIL = 10;

    private const int ATTEMPT_DECAY_SECONDS = 3600;

    private const int MAX_REGISTRATIONS_PER_IP = 3;

    private const int SUCCESS_DECAY_SECONDS = 86400;

    public RegisterSchoolForm $form;

    public HoneypotData $extraFields;

    /**
     * Start the honeypot timer when the form is first shown.
     */
    public function mount(): void
    {
        $this->extraFields = new HoneypotData;
    }

    /**
     * Register a new school and its owner.
     *
     * Limiters count before they compare, so parallel submits can't slip past them.
     */
    public function register(RegisterSchool $registerSchool): void
    {
        if (Auth::check()) {
            $this->redirectRoute('schools.index');

            return;
        }

        $network = ClientNetwork::fromIp(request()->ip());

        $ipAttemptKey = 'register-school-ip-attempt:'.$network;
        $attemptKey = 'register-school-attempt:'.$network.'|'.hash('xxh128', $this->form->normalizedEmail());
        $successKey = 'register-school-success:'.$network;

        if (RateLimiter::hit($ipAttemptKey, self::ATTEMPT_DECAY_SECONDS) > self::MAX_ATTEMPTS_PER_IP) {
            $this->addThrottleError($ipAttemptKey);

            return;
        }

        $this->protectAgainstSpam();

        if (RateLimiter::hit($attemptKey, self::ATTEMPT_DECAY_SECONDS) > self::MAX_ATTEMPTS_PER_EMAIL) {
            $this->addThrottleError($attemptKey);

            return;
        }

        if (RateLimiter::hit($successKey, self::SUCCESS_DECAY_SECONDS) > self::MAX_REGISTRATIONS_PER_IP) {
            $this->releaseRegistrationSlot($successKey);
            $this->addThrottleError(
                $successKey,
                'Too many schools registered from this network today. Please try again in :wait.',
            );

            return;
        }

        try {
            $user = $this->createSchoolAndOwner($registerSchool);
        } catch (Throwable $e) {
            $this->form->clearPasswords();
            $this->releaseRegistrationSlot($successKey);

            throw $e;
        }

        if ($user === null) {
            $this->releaseRegistrationSlot($successKey);

            return;
        }

        $this->form->clearPasswords();

        Auth::login($user);
        session()->regenerate();
        $this->redirectRoute('verification.notice');
    }

    /**
     * Get all Indian states for the dropdown.
     *
     * @return list<IndianState>
     */
    #[Computed]
    public function states(): array
    {
        return IndianState::cases();
    }

    /**
     * Get all school boards for the optional dropdown.
     *
     * @return list<SchoolBoard>
     */
    #[Computed]
    public function boards(): array
    {
        return SchoolBoard::cases();
    }

    /**
     * Render the school registration view.
     */
    public function render(): View
    {
        return view('livewire.schools.register');
    }

    /**
     * Delegate validation and creation to the action, returning null when validation or uniqueness fails.
     */
    private function createSchoolAndOwner(RegisterSchool $registerSchool): ?User
    {
        try {
            ['user' => $user] = $registerSchool->handle(
                $this->form->payload(),
                request()->ip(),
                request()->userAgent(),
            );
        } catch (ValidationException $e) {
            $this->form->clearPasswords();
            $this->form->applyValidationException($e);

            return null;
        } catch (UniqueConstraintViolationException $e) {
            $this->form->clearPasswords();

            $attribute = $this->resolveUniqueViolationAttribute($e);

            $this->form->addError($attribute, __('validation.unique', ['attribute' => $attribute]));

            return null;
        }

        return $user;
    }

    /**
     * Give back a reserved daily registration slot when the sign-up did not complete.
     */
    private function releaseRegistrationSlot(string $successKey): void
    {
        RateLimiter::decrement($successKey, self::SUCCESS_DECAY_SECONDS);
    }

    /**
     * Show the "try again in :wait" error for the given limiter key.
     */
    private function addThrottleError(
        string $key,
        string $message = 'Too many registration attempts. Please try again in :wait.',
    ): void {
        $this->form->clearPasswords();

        $minutes = max(1, (int) ceil(RateLimiter::availableIn($key) / 60));
        $wait = CarbonInterval::hours(intdiv($minutes, 60))->minutes($minutes % 60)->forHumans(['parts' => 2]);

        $this->addError('throttle', __($message, ['wait' => $wait]));
    }

    /**
     * Determine whether a unique constraint violation occurred on mobile or email.
     */
    private function resolveUniqueViolationAttribute(UniqueConstraintViolationException $exception): string
    {
        if (
            in_array('mobile', $exception->columns, true)
            || str_contains(strtolower($exception->getMessage()), 'mobile')
        ) {
            return 'mobile';
        }

        return 'email';
    }
}
