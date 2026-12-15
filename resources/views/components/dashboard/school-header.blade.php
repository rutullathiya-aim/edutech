@props([
    'school',
    'academicYear' => null,
    'title' => null,
    'text' => null,
])

@php
    $pageTitle = filled($title) ? $title : __('Dashboard');
@endphp

<div class="flex flex-col gap-4 sm:flex-row sm:items-start sm:justify-between" data-test="school-header">
    <div class="min-w-0 space-y-2">
        <flux:heading size="xl" level="1">{{ $pageTitle }}</flux:heading>

        @if (filled($text))
            <flux:text>{{ $text }}</flux:text>
        @endif
    </div>

    {{-- @container-normal! cancels flux:item's container-type: inline-size so unsized flex-between layouts do not collapse. --}}
    <flux:item class="@container-normal! sm:shrink-0">
        <flux:item.media>
            <flux:icon.calendar-days variant="solid" class="size-10 text-violet-600 dark:text-violet-400" />
        </flux:item.media>

        <flux:item.heading size="lg" class="font-bold!">{{ $school->today()->format('D, j M Y') }}</flux:item.heading>

        @if ($academicYear !== null)
            <flux:item.subheading data-test="current-year-badge">
                {{ __('Current year: :year', ['year' => $academicYear->name]) }}
            </flux:item.subheading>
        @else
            <flux:item.subheading data-test="no-current-year-warning">
                {{ __('No current academic year') }}
            </flux:item.subheading>
        @endif
    </flux:item>
</div>
