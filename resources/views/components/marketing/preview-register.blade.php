{{-- An HTML drawing of the Take attendance screen with sample data. --}}
@php
    $statusStyles = [
        'P' => 'bg-emerald-600 text-white',
        'A' => 'bg-rose-600 text-white',
        'L' => 'bg-amber-500 text-white',
        'H' => 'bg-sky-600 text-white',
        'LV' => 'bg-violet-600 text-white',
    ];
    $students = [
        ['initials' => 'AS', 'name' => 'Aarav Shah', 'roll' => 1, 'status' => 'P', 'note' => null],
        ['initials' => 'DP', 'name' => 'Diya Patel', 'roll' => 2, 'status' => 'A', 'note' => 'Fever, parent called'],
        ['initials' => 'IV', 'name' => 'Ishaan Verma', 'roll' => 3, 'status' => 'P', 'note' => null],
        ['initials' => 'KN', 'name' => 'Kavya Nair', 'roll' => 4, 'status' => 'L', 'note' => 'School bus late'],
        ['initials' => 'SK', 'name' => 'Simran Kaur', 'roll' => 5, 'status' => 'LV', 'note' => null],
    ];
@endphp

<div {{ $attributes->class('relative') }} role="img" aria-label="{{ __('Preview of taking attendance for Class 5 – A with sample data: 29 present, 1 absent, 1 late, and 1 on leave.') }}">
    <div class="absolute -inset-6 -z-10 rounded-[2.5rem] bg-linear-to-br from-emerald-400/15 via-violet-400/10 to-transparent blur-2xl dark:from-emerald-500/15 dark:via-violet-500/15"></div>

    <div class="overflow-hidden rounded-2xl border border-zinc-200 bg-white shadow-xl shadow-zinc-900/5 dark:border-white/10 dark:bg-zinc-900 dark:shadow-black/30" aria-hidden="true">
        <div class="flex items-start justify-between gap-3 border-b border-zinc-200 p-4 dark:border-white/10">
            <div>
                <p class="text-base font-semibold text-zinc-900 dark:text-white">Class 5 – A</p>
                <p class="text-xs text-zinc-500 dark:text-zinc-400">Class teacher: Priya Sharma · 32 students</p>
            </div>
            <flux:badge color="violet" size="sm">Today</flux:badge>
        </div>

        <div class="divide-y divide-zinc-100 dark:divide-white/5">
            @foreach ($students as $student)
                <div class="flex flex-wrap items-center gap-x-3 gap-y-2 px-4 py-3">
                    <span class="flex size-8 shrink-0 items-center justify-center rounded-full bg-zinc-100 text-[11px] font-semibold text-zinc-600 dark:bg-white/10 dark:text-zinc-300">{{ $student['initials'] }}</span>
                    <div class="min-w-0 flex-1">
                        <p class="truncate text-sm font-medium text-zinc-900 dark:text-white">{{ $student['name'] }}</p>
                        <p class="truncate text-[11px] text-zinc-500 dark:text-zinc-400">
                            Roll no. {{ $student['roll'] }}@if ($student['note'] !== null) · “{{ $student['note'] }}”@endif
                        </p>
                    </div>
                    <div class="flex gap-1">
                        @foreach ($statusStyles as $code => $selectedClasses)
                            <span @class([
                                'flex h-7 min-w-8 items-center justify-center rounded-md px-1.5 text-[11px] font-semibold',
                                $selectedClasses => $student['status'] === $code,
                                'text-zinc-500 ring-1 ring-zinc-200 dark:text-zinc-400 dark:ring-white/10' => $student['status'] !== $code,
                            ])>{{ $code }}</span>
                        @endforeach
                    </div>
                </div>
            @endforeach
        </div>

        <div class="flex flex-wrap items-center justify-between gap-3 border-t border-zinc-200 bg-zinc-50 px-4 py-3 dark:border-white/10 dark:bg-zinc-800/50">
            <p class="text-xs text-zinc-600 dark:text-zinc-300">
                <span class="font-semibold text-zinc-900 dark:text-white">93.8%</span> · 29 present · 1 absent · 1 late · 1 leave
            </p>
            <span class="rounded-md bg-violet-600 px-3 py-1.5 text-xs font-medium text-white">Save attendance</span>
        </div>
    </div>
</div>
