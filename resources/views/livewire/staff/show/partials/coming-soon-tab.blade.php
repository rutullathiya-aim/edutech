{{-- Placeholder panel for a staff profile tab whose feature is planned for a later phase. --}}
<flux:card class="flex flex-col items-center gap-3 py-12 text-center" data-test="staff-tab-panel-{{ $tab->value }}">
    <flux:icon :name="$tab->icon()" variant="outline" class="size-10 text-zinc-400" />
    <flux:heading size="lg">{{ $tab->label() }}</flux:heading>
    <flux:text class="max-w-md">{{ __('This section is coming soon. It will be added in a later phase.') }}</flux:text>
    <flux:badge color="zinc" size="sm" data-test="staff-tab-coming-soon">{{ __('Coming soon') }}</flux:badge>
</flux:card>
