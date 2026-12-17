<flux:dropdown position="bottom" align="end">
    <flux:profile
        :avatar="auth()->user()->avatarUrl()"
        :initials="auth()->user()->initials()"
        icon:trailing="chevron-down"
        data-test="user-menu-button"
        :name="auth()->user()->name"
        avatar:color="auto"
        class="max-sm:[&>span]:hidden"
    />

    <flux:menu>  
        <div class="grid flex-1 text-start text-sm leading-tight p-1">
            <flux:heading class="truncate">{{ auth()->user()->name }}</flux:heading>
            <flux:text class="truncate">{{ auth()->user()->email }}</flux:text>
        </div>
        <flux:menu.separator />
        <flux:menu.radio.group>
            <flux:menu.item :href="route('profile.edit')" icon="cog" wire:navigate>
                {{ __('Settings') }}
            </flux:menu.item>
            <form method="POST" action="{{ route('logout') }}" class="w-full">
                @csrf
                <flux:menu.item
                    as="button"
                    type="submit"
                    icon="arrow-right-start-on-rectangle"
                    class="w-full cursor-pointer"
                    data-test="logout-button"
                >
                    {{ __('Log out') }}
                </flux:menu.item>
            </form>
        </flux:menu.radio.group>
    </flux:menu>
</flux:dropdown>
