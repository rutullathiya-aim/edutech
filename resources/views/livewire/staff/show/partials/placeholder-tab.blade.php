<flux:card class="flex flex-col items-center justify-center gap-2 py-10! text-center" data-test="staff-tab-panel-{{ $tab->value }}">
    <flux:icon :name="$tab->icon()" variant="outline" class="size-8 text-zinc-400" />
    <flux:heading size="lg">{{ $tab->label() }}</flux:heading>
    <flux:text>{{ __('This section will be available in a future update.') }}</flux:text>
</flux:card>
