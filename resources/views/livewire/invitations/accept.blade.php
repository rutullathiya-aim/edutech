<div class="flex flex-col gap-6">
    @if ($this->state === 'invalid')
        <div class="flex flex-col gap-6 text-center" data-test="invalid-invitation">
            <x-auth-header
                :title="__('Invitation unavailable')"
                :description="__('This invitation is no longer valid. Ask your school to send a new one.')"
            />

            <div class="flex justify-center">
                <flux:button variant="outline" :href="route('home')">
                    {{ __('Return home') }}
                </flux:button>
            </div>
        </div>
    @elseif ($this->state === 'create_account' && $this->invitation !== null)
        <x-auth-header
            :title="__('Join :school as :role', ['school' => $this->invitation->school?->name, 'role' => $this->invitation->role->label()])"
            :description="$this->invitation->role === \App\Enums\SchoolRole::Parent
                ? __('Create your account to activate your parent portal access.')
                : __('Create your account to join the school team.')"
        />

        @error('invitation')
            <flux:callout variant="danger" icon="exclamation-triangle" :heading="$message" />
        @enderror

        <form wire:submit="registerAndAccept" class="flex flex-col gap-5" data-test="accept-create-account-form">
            @if ($this->invitation->email !== null)
                <flux:field>
                    <flux:label>{{ __('Email address') }}</flux:label>
                    <flux:input
                        type="text"
                        :value="$this->invitation->maskedEmail()"
                        disabled
                        data-test="masked-invitation-email"
                    />
                </flux:field>
            @else
                <flux:field>
                    <flux:label>{{ __('Mobile number') }}</flux:label>
                    <flux:input
                        type="text"
                        :value="$this->invitation->maskedMobile()"
                        disabled
                        data-test="masked-invitation-mobile"
                    />
                </flux:field>
            @endif

            <flux:input
                wire:model="name"
                :label="__('Full name')"
                type="text"
                required
                label:required="true"
                autofocus
                autocomplete="name"
                :placeholder="__('Your full name')"
            />

            <flux:input
                wire:model="password"
                :label="__('Password')"
                :description="\App\Support\PasswordRequirements::hint()"
                type="password"
                required
                label:required="true"
                autocomplete="new-password"
                passwordrules="{{ \Illuminate\Validation\Rules\Password::defaults()->toPasswordRulesString() }}"
                :placeholder="__('Password')"
                viewable
            />

            <flux:input
                wire:model="password_confirmation"
                :label="__('Confirm password')"
                type="password"
                required
                label:required="true"
                autocomplete="new-password"
                passwordrules="{{ \Illuminate\Validation\Rules\Password::defaults()->toPasswordRulesString() }}"
                :placeholder="__('Confirm password')"
                viewable
            />

            <div class="flex flex-col gap-2">
                <flux:checkbox
                    wire:model="terms"
                    :label="__('I accept the Terms of Service and Privacy Policy')"
                />
                <x-legal-links />
            </div>

            <flux:button
                type="submit"
                variant="primary"
                class="w-full"
                wire:loading.attr="disabled"
                wire:target="registerAndAccept"
                data-test="accept-create-account-button"
            >
                {{ __('Create account and join') }}
            </flux:button>
        </form>
    @elseif ($this->state === 'mobile_recovery' && $this->invitation !== null)
        <x-auth-header
            :title="__('Reset your :school password', ['school' => $this->invitation->school?->name])"
            :description="__('Confirm the full mobile number linked to :mobile and choose a new password.', ['mobile' => $this->invitation->maskedMobile()])"
        />

        @error('invitation')
            <flux:callout variant="danger" icon="exclamation-triangle" :heading="$message" />
        @enderror

        <form wire:submit="resetPasswordWithRecovery" class="flex flex-col gap-5" data-test="accept-mobile-recovery-form">
            <flux:field>
                <flux:label>{{ __('Account mobile number') }}</flux:label>
                <flux:input
                    type="text"
                    :value="$this->invitation->maskedMobile()"
                    disabled
                    data-test="masked-invitation-mobile"
                />
            </flux:field>

            <flux:input
                wire:model="confirm_mobile"
                :label="__('Confirm your full mobile number')"
                type="tel"
                required
                label:required="true"
                autofocus
                autocomplete="tel"
                :placeholder="__('e.g. 9876543210')"
                data-test="recovery-confirm-mobile"
            />

            <flux:input
                wire:model="password"
                :label="__('New password')"
                :description="\App\Support\PasswordRequirements::hint()"
                type="password"
                required
                label:required="true"
                autocomplete="new-password"
                passwordrules="{{ \Illuminate\Validation\Rules\Password::defaults()->toPasswordRulesString() }}"
                :placeholder="__('Password')"
                viewable
            />

            <flux:input
                wire:model="password_confirmation"
                :label="__('Confirm password')"
                type="password"
                required
                label:required="true"
                autocomplete="new-password"
                passwordrules="{{ \Illuminate\Validation\Rules\Password::defaults()->toPasswordRulesString() }}"
                :placeholder="__('Confirm password')"
                viewable
            />

            <flux:button
                type="submit"
                variant="primary"
                class="w-full"
                wire:loading.attr="disabled"
                wire:target="resetPasswordWithRecovery"
                data-test="recovery-reset-password-button"
            >
                {{ __('Reset password') }}
            </flux:button>
        </form>
    @elseif ($this->state === 'must_login' && $this->invitation !== null)
        <div class="flex flex-col gap-6" data-test="accept-must-login">
            <x-auth-header
                :title="__('Join :school as :role', ['school' => $this->invitation->school?->name, 'role' => $this->invitation->role->label()])"
                :description="__('You already have an account. Log in to accept.')"
            />

            <div class="rounded-lg border border-zinc-200 bg-zinc-50 px-4 py-3 text-sm text-zinc-700 dark:border-zinc-700 dark:bg-zinc-900 dark:text-zinc-300" data-test="masked-invitation-contact">
                {{ $this->invitation->email !== null
                    ? __('Invited email: :contact', ['contact' => $this->maskedChannelContact])
                    : __('Invited mobile: :contact', ['contact' => $this->maskedChannelContact]) }}
            </div>

            <flux:button variant="primary" class="w-full" :href="route('login')" data-test="invitation-login-link">
                {{ __('Log in to accept') }}
            </flux:button>
        </div>
    @elseif ($this->state === 'existing_logged_in' && $this->invitation !== null)
        <div class="flex flex-col gap-6" data-test="accept-existing-user">
            <x-auth-header
                :title="__('Join :school as :role', ['school' => $this->invitation->school?->name, 'role' => $this->invitation->role->label()])"
                :description="$this->invitation->role === \App\Enums\SchoolRole::Parent
                    ? __('Confirm below to accept this parent portal invitation.')
                    : __('Confirm below to accept this staff invitation.')"
            />

            @error('invitation')
                <flux:callout variant="danger" icon="exclamation-triangle" :heading="$message" />
            @enderror

            <div class="rounded-lg border border-zinc-200 bg-zinc-50 px-4 py-3 text-sm text-zinc-700 dark:border-zinc-700 dark:bg-zinc-900 dark:text-zinc-300" data-test="masked-invitation-contact">
                {{ __('Signed in as :contact', ['contact' => $this->maskedChannelContact]) }}
            </div>

            <flux:button
                type="button"
                variant="primary"
                class="w-full"
                wire:click="acceptExisting"
                wire:loading.attr="disabled"
                wire:target="acceptExisting"
                data-test="accept-invitation-button"
            >
                {{ __('Accept invitation') }}
            </flux:button>
        </div>
    @elseif ($this->state === 'wrong_user' && $this->invitation !== null)
        <div class="flex flex-col gap-6" data-test="accept-wrong-user">
            <x-auth-header
                :title="__('Wrong account signed in')"
                :description="__('This invitation was sent to :contact. Log out, sign in with that account, then open the invitation link again.', ['contact' => $this->maskedChannelContact])"
            />

            @error('invitation')
                <flux:callout variant="danger" icon="exclamation-triangle" :heading="$message" />
            @enderror

            <form method="POST" action="{{ route('logout') }}">
                @csrf
                <flux:button type="submit" variant="primary" class="w-full" data-test="invitation-logout-button">
                    {{ __('Log out') }}
                </flux:button>
            </form>
        </div>
    @endif
</div>
