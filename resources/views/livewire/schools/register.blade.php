<div class="flex flex-col gap-8">
    <div class="flex flex-col gap-4">
        <span class="inline-flex w-fit items-center gap-1.5 rounded-full bg-violet-50 px-3 py-1 text-xs font-medium text-violet-700 ring-1 ring-violet-200 dark:bg-violet-500/10 dark:text-violet-300 dark:ring-violet-500/20">
            <flux:icon.sparkles variant="micro" class="size-3.5" />
            {{ __('Free :days-day trial · No card needed', ['days' => config('schools.trial_days', 30)]) }}
        </span>

        <x-auth-header :title="__('Register your school')" :description="__('Start your free :days-day school trial and set up your owner account', ['days' => config('schools.trial_days', 30)])" />
    </div>

    @error('throttle')
        <flux:callout variant="danger" icon="exclamation-triangle" :heading="$message" />
    @enderror

    <form wire:submit="register" class="flex flex-col gap-8">
        <x-honeypot livewire-model="extraFields" />

        <fieldset class="flex flex-col gap-4">
            <legend class="sr-only">{{ __('Your school') }}</legend>
            <p class="flex items-center gap-3 text-xs font-semibold tracking-wide text-zinc-500 uppercase dark:text-zinc-400" aria-hidden="true">
                <span class="flex size-6 items-center justify-center rounded-full bg-violet-600 text-[11px] text-white">1</span>
                {{ __('Your school') }}
            </p>

            <flux:input wire:model="form.school_name" :label="__('School name')" type="text" required label:required="true" autofocus autocomplete="organization" maxlength="255" :placeholder="__('e.g. Sunrise Public School')" />

            <div class="grid gap-4 sm:grid-cols-2">
                <flux:input wire:model="form.city" :label="__('City')" type="text" required label:required="true" autocomplete="address-level2" maxlength="255" :placeholder="__('e.g. Ahmedabad')" />

                <flux:select wire:model="form.state" :label="__('State')" :placeholder="__('Select state')" required label:required="true" autocomplete="address-level1">
                    @foreach ($this->states as $indianState)
                        <flux:select.option :value="$indianState->value">{{ $indianState->value }}</flux:select.option>
                    @endforeach
                </flux:select>
            </div>

            <flux:select wire:model="form.board" :label="__('Education board (optional)')">
                <flux:select.option value="">{{ __('Select later') }}</flux:select.option>
                @foreach ($this->boards as $schoolBoard)
                    <flux:select.option :value="$schoolBoard->value">{{ $schoolBoard->value }}</flux:select.option>
                @endforeach
            </flux:select>
        </fieldset>

        <fieldset class="flex flex-col gap-4 border-t border-zinc-200 pt-8 dark:border-white/10">
            <legend class="sr-only">{{ __('Your account') }}</legend>
            <p class="flex items-center gap-3 text-xs font-semibold tracking-wide text-zinc-500 uppercase dark:text-zinc-400" aria-hidden="true">
                <span class="flex size-6 items-center justify-center rounded-full bg-violet-600 text-[11px] text-white">2</span>
                {{ __('Your account') }}
            </p>

            <flux:input wire:model="form.name" :label="__('Full name')" type="text" required label:required="true" autocomplete="name" maxlength="255" :placeholder="__('Your full name')" />

            <flux:input wire:model="form.email" :label="__('Email address')" type="email" required label:required="true" autocomplete="email" maxlength="255" placeholder="owner@school.org" />

            <flux:input wire:model="form.mobile" :label="__('Mobile number')" type="tel" required label:required="true" autocomplete="tel" maxlength="20" placeholder="98765 43210" />

            <flux:input wire:model="form.password" :label="__('Password')" :description="\App\Support\PasswordRequirements::hint()" type="password" required label:required="true" autocomplete="new-password" passwordrules="{{ \Illuminate\Validation\Rules\Password::defaults()->toPasswordRulesString() }}" :placeholder="__('Password')" viewable />

            <flux:input wire:model="form.password_confirmation" :label="__('Confirm password')" type="password" required label:required="true" autocomplete="new-password" passwordrules="{{ \Illuminate\Validation\Rules\Password::defaults()->toPasswordRulesString() }}" :placeholder="__('Confirm password')" viewable />
        </fieldset>

        <div class="flex flex-col gap-2">
            <flux:checkbox wire:model="form.terms" :label="__('I accept the Terms of Service and Privacy Policy')" />
            <x-legal-links />
        </div>

        <flux:button type="submit" variant="primary" icon:trailing="arrow-right" class="w-full" wire:loading.attr="disabled" wire:target="register" data-test="register-school-button">
            {{ __('Register school') }}
        </flux:button>
    </form>

    <div class="space-x-1 rtl:space-x-reverse text-center text-sm text-zinc-600 dark:text-zinc-400">
        <span>{{ __('Already have an account?') }}</span>
        <flux:link :href="route('login')" wire:navigate>{{ __('Log in') }}</flux:link>
    </div>
</div>
