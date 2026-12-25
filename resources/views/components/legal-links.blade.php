{{-- Links to the public Terms of Service and Privacy Policy, shown wherever someone is asked to accept them. --}}
<flux:text {{ $attributes->class('text-xs') }} data-test="legal-links">
    {{ __('Read our') }}
    <flux:link :href="route('marketing.terms')" target="_blank" rel="noopener">
        {{ __('Terms of Service') }}<span class="sr-only"> {{ __('(opens in a new tab)') }}</span>
    </flux:link>
    {{ __('and') }}
    <flux:link :href="route('marketing.privacy')" target="_blank" rel="noopener">
        {{ __('Privacy Policy') }}<span class="sr-only"> {{ __('(opens in a new tab)') }}</span>
    </flux:link>
</flux:text>
