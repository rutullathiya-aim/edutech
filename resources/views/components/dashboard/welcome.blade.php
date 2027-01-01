{{-- Dashboard page header: a time-of-day greeting, the school, today's date and current year, with quick actions in the slot. --}}
@props([
    'school',
    'academicYear' => null,
    'userName' => null,
    'text' => null,
])

@php
    $hour = \Carbon\CarbonImmutable::now()->hour;
    $greeting = match (true) {
        $hour < 12 => __('Good morning'),
        $hour < 17 => __('Good afternoon'),
        default => __('Good evening'),
    };
    $firstName = filled($userName) ? \Illuminate\Support\Str::before(trim($userName), ' ') : null;
    $today = $school->today();
@endphp

<section
    {{ $attributes->class('relative overflow-hidden rounded-2xl border border-violet-200/70 bg-linear-to-br from-violet-50 via-white to-indigo-50 p-6 shadow-xs sm:p-8 dark:border-violet-400/20 dark:from-violet-500/15 dark:via-zinc-900 dark:to-indigo-500/10') }}
    data-test="school-header"
>
    <div aria-hidden="true" class="pointer-events-none absolute -right-20 -top-24 size-72 rounded-full bg-violet-300/30 blur-3xl dark:bg-violet-500/20"></div>
    <div aria-hidden="true" class="pointer-events-none absolute -bottom-28 right-1/3 size-64 rounded-full bg-indigo-200/40 blur-3xl dark:bg-indigo-500/10"></div>

    <div class="relative flex flex-col gap-6 lg:flex-row lg:items-start lg:justify-between">
        <div class="min-w-0 space-y-4">
            <div class="flex items-center gap-3">
                <span class="flex size-11 shrink-0 items-center justify-center rounded-xl bg-linear-to-br from-violet-500 to-indigo-500 text-white shadow-lg shadow-violet-500/25 ring-1 ring-white/30">
                    <flux:icon.academic-cap class="size-6" />
                </span>

                <div class="min-w-0">
                    <p class="truncate font-semibold text-zinc-900 dark:text-white" data-test="dashboard-school-name">{{ $school->name }}</p>

                    @if ($academicYear !== null)
                        <p class="text-sm text-zinc-500 dark:text-zinc-400" data-test="current-year-badge">
                            {{ __('Current year: :year', ['year' => $academicYear->name]) }}
                        </p>
                    @else
                        <p class="text-sm text-amber-700 dark:text-amber-400" data-test="no-current-year-warning">
                            {{ __('No current academic year') }}
                        </p>
                    @endif
                </div>
            </div>

            <div class="space-y-1.5">
                <h1 class="text-2xl font-semibold tracking-tight text-zinc-900 sm:text-3xl dark:text-white" data-test="dashboard-greeting">
                    {{ $firstName !== null ? __(':greeting, :name', ['greeting' => $greeting, 'name' => $firstName]) : $greeting }}
                </h1>

                @if (filled($text))
                    <p class="max-w-2xl text-sm text-zinc-600 dark:text-zinc-300">{{ $text }}</p>
                @endif
            </div>
        </div>

        <div class="flex shrink-0 items-center gap-3 self-start rounded-xl border border-white/80 bg-white/70 px-4 py-3 shadow-xs backdrop-blur dark:border-white/10 dark:bg-white/5">
            <flux:icon.calendar-days variant="solid" class="size-8 text-violet-600 dark:text-violet-400" />

            <div>
                <p class="font-semibold text-zinc-900 dark:text-white">{{ $today->format('D, j M Y') }}</p>
                <p class="text-xs text-zinc-500 dark:text-zinc-400">{{ __('Today') }}</p>
            </div>
        </div>
    </div>

    @if ($slot->hasActualContent())
        <div class="relative mt-6 flex flex-wrap gap-2" data-test="dashboard-quick-actions">
            {{ $slot }}
        </div>
    @endif
</section>
