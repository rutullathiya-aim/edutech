<div class="flex flex-col gap-6" data-test="invalid-invitation">
    <x-auth-header
        :title="__('Invitation unavailable')"
        :description="__('This invitation is no longer valid. Ask your school to send a new one.')"
    />

    <div>
        <flux:button variant="outline" icon="arrow-left" :href="route('home')">
            {{ __('Return home') }}
        </flux:button>
    </div>
</div>
