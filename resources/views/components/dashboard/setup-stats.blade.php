{{-- School at a glance: the active classes, this year's sections, active subjects, and enrolled students the user may see. --}}
@props([
    'stats',
])

@php
    $user = auth()->user();

    $items = collect([
        ['test' => 'stat-classes', 'label' => __('Active classes'), 'value' => $stats['active_classes'], 'icon' => 'building-library', 'allowed' => $user?->can('viewAny', \App\Models\SchoolClass::class) ?? false],
        ['test' => 'stat-sections', 'label' => __('Current-year sections'), 'value' => $stats['current_year_sections'], 'icon' => 'squares-2x2', 'allowed' => $user?->can('viewAny', \App\Models\Section::class) ?? false],
        ['test' => 'stat-subjects', 'label' => __('Active subjects'), 'value' => $stats['active_subjects'], 'icon' => 'book-open', 'allowed' => $user?->can('viewAny', \App\Models\Subject::class) ?? false],
        ['test' => 'stat-students', 'label' => __('Active students'), 'value' => $stats['current_year_students'], 'icon' => 'academic-cap', 'allowed' => $user?->can('viewAny', \App\Models\Student::class) ?? false],
    ])->filter(fn (array $item): bool => $item['allowed'])->values();
@endphp

<flux:card {{ $attributes->class('flex flex-col gap-5 rounded-2xl p-6') }} data-test="setup-stats">
    <div class="flex flex-col gap-1">
        <flux:heading size="lg">{{ __('School at a glance') }}</flux:heading>
        <flux:text>{{ __('Your school setup for the current year') }}</flux:text>
    </div>

    <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
        @foreach ($items as $item)
            <div wire:key="dashboard-{{ $item['test'] }}" class="flex items-center gap-3 rounded-xl bg-zinc-50 p-4 ring-1 ring-zinc-200/70 dark:bg-white/5 dark:ring-white/10" data-test="{{ $item['test'] }}">
                <span class="flex size-9 shrink-0 items-center justify-center rounded-lg bg-white text-(--color-accent-content) shadow-xs ring-1 ring-zinc-200/80 dark:bg-white/10 dark:ring-white/10">
                    <flux:icon :name="$item['icon']" class="size-5" />
                </span>

                <div class="min-w-0">
                    <flux:text class="text-sm">{{ $item['label'] }}</flux:text>
                    <div class="text-xl font-semibold tabular-nums text-zinc-900 dark:text-white">{{ number_format($item['value']) }}</div>
                </div>
            </div>
        @endforeach
    </div>
</flux:card>
