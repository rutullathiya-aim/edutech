<x-layouts::auth :title="__('Contact verification')">
    <div class="flex flex-col gap-6" data-test="contact-verification-notice">
        <x-auth-header
            :title="__('Verify your contact details')"
            :description="__('Your account does not have a verified mobile number or email address yet.')"
        />

        <flux:text class="text-center">
            {{ __('Ask your school administrator to confirm your mobile number, or add and verify an email address in your profile settings.') }}
        </flux:text>

        <div class="flex flex-col items-center justify-between gap-3">
            <flux:button :href="route('profile.edit')" variant="primary" class="w-full" wire:navigate data-test="verify-contact-profile-link">
                {{ __('Open profile settings') }}
            </flux:button>

            <form method="POST" action="{{ route('logout') }}" class="w-full text-center">
                @csrf
                <flux:button variant="ghost" type="submit" class="w-full cursor-pointer text-sm" data-test="logout-button">
                    {{ __('Log out') }}
                </flux:button>
            </form>
        </div>
    </div>
</x-layouts::auth>
