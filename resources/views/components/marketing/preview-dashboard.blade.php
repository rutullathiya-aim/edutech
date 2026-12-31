{{-- An HTML drawing of the admin dashboard with sample data, so it stays sharp at any size and follows dark mode. --}}
@php
    $sidebarItems = [
        ['icon' => 'home', 'label' => 'Dashboard', 'active' => true],
        ['icon' => 'user-group', 'label' => 'Students', 'active' => false],
        ['icon' => 'clipboard-document-check', 'label' => 'Attendance', 'active' => false],
        ['icon' => 'banknotes', 'label' => 'Fees', 'active' => false],
        ['icon' => 'identification', 'label' => 'Staff', 'active' => false],
        ['icon' => 'academic-cap', 'label' => 'Academics', 'active' => false],
    ];
    $statusCounts = [
        ['color' => 'emerald', 'label' => 'Present', 'count' => 512],
        ['color' => 'rose', 'label' => 'Absent', 'count' => 21],
        ['color' => 'amber', 'label' => 'Late', 'count' => 6],
        ['color' => 'violet', 'label' => 'Leave', 'count' => 4],
    ];
    $feeTiles = [
        ['label' => 'Collected today', 'value' => '₹38,200', 'note' => '12 receipts'],
        ['label' => 'This month', 'value' => '₹4,82,500', 'note' => 'Nov 2026'],
        ['label' => 'Outstanding', 'value' => '₹6,15,000', 'note' => '84 students'],
    ];
    $pendingSections = [
        ['section' => 'Class 3 – B', 'teacher' => 'Anita Desai'],
        ['section' => 'Class 7 – A', 'teacher' => 'Rohan Mehta'],
    ];
@endphp

<div {{ $attributes->class('relative') }} role="img" aria-label="{{ __('Preview of the school dashboard with sample data: 95.4% attendance today, 18 of 20 registers marked, and ₹38,200 in fees collected today.') }}">
    <div class="absolute -inset-6 -z-10 rounded-[2.5rem] bg-linear-to-tr from-violet-500/25 via-fuchsia-400/10 to-sky-400/20 blur-2xl dark:from-violet-500/30 dark:via-fuchsia-500/10 dark:to-sky-500/15"></div>

    <div class="overflow-hidden rounded-2xl border border-zinc-200 bg-white shadow-2xl shadow-zinc-900/10 dark:border-white/10 dark:bg-zinc-900 dark:shadow-black/40" aria-hidden="true">
        <div class="flex items-center gap-3 border-b border-zinc-200 bg-zinc-50 px-4 py-2.5 dark:border-white/10 dark:bg-zinc-800/60">
            <div class="flex gap-1.5">
                <span class="size-2.5 rounded-full bg-rose-400"></span>
                <span class="size-2.5 rounded-full bg-amber-400"></span>
                <span class="size-2.5 rounded-full bg-emerald-400"></span>
            </div>
            <div class="mx-auto flex items-center gap-1.5 rounded-md bg-white px-3 py-1 text-[11px] text-zinc-500 ring-1 ring-zinc-200 dark:bg-zinc-900 dark:text-zinc-400 dark:ring-white/10">
                <flux:icon.lock-closed variant="micro" class="size-3" />
                Sunrise Public School
            </div>
            <div class="w-10"></div>
        </div>

        <div class="flex">
            <div class="hidden w-40 shrink-0 flex-col gap-1 border-r border-zinc-200 p-3 sm:flex dark:border-white/10">
                @foreach ($sidebarItems as $item)
                    <div @class([
                        'flex items-center gap-2 rounded-md px-2 py-1.5 text-xs',
                        'bg-zinc-100 font-medium text-zinc-900 dark:bg-white/10 dark:text-white' => $item['active'],
                        'text-zinc-500 dark:text-zinc-400' => ! $item['active'],
                    ])>
                        <flux:icon :name="$item['icon']" variant="micro" class="size-3.5" />
                        {{ $item['label'] }}
                    </div>
                @endforeach
            </div>

            <div class="min-w-0 flex-1 space-y-3 p-4 sm:pb-12">
                <div class="flex items-center justify-between gap-3">
                    <div>
                        <p class="text-sm font-semibold text-zinc-900 dark:text-white">Good morning, Meera</p>
                        <p class="text-[11px] text-zinc-500 dark:text-zinc-400">Academic year 2026-27</p>
                    </div>
                    <span class="rounded-md bg-violet-600 px-2.5 py-1 text-[11px] font-medium text-white">Take attendance</span>
                </div>

                <div class="rounded-xl border border-zinc-200 p-3 dark:border-white/10">
                    <div class="flex flex-wrap items-end justify-between gap-2">
                        <div>
                            <p class="text-[11px] text-zinc-500 dark:text-zinc-400">Today's attendance</p>
                            <p class="text-2xl font-semibold tracking-tight text-zinc-900 dark:text-white">95.4%</p>
                        </div>
                        <p class="text-[11px] text-zinc-500 dark:text-zinc-400">18 of 20 registers marked</p>
                    </div>
                    <div class="mt-2.5 flex flex-wrap gap-1.5">
                        @foreach ($statusCounts as $status)
                            <flux:badge :color="$status['color']" size="sm">{{ $status['label'] }} {{ $status['count'] }}</flux:badge>
                        @endforeach
                    </div>
                </div>

                <div class="grid grid-cols-3 gap-2">
                    @foreach ($feeTiles as $tile)
                        <div class="rounded-xl border border-zinc-200 p-2.5 dark:border-white/10">
                            <p class="truncate text-[10px] text-zinc-500 dark:text-zinc-400">{{ $tile['label'] }}</p>
                            <p class="mt-0.5 truncate text-sm font-semibold text-zinc-900 dark:text-white">{{ $tile['value'] }}</p>
                            <p class="truncate text-[10px] text-zinc-500 dark:text-zinc-400">{{ $tile['note'] }}</p>
                        </div>
                    @endforeach
                </div>

                <div class="rounded-xl border border-zinc-200 dark:border-white/10">
                    <p class="border-b border-zinc-200 px-3 py-2 text-[11px] font-medium text-zinc-700 dark:border-white/10 dark:text-zinc-300">Sections not marked yet</p>
                    @foreach ($pendingSections as $pending)
                        <div class="flex items-center justify-between gap-2 px-3 py-2 not-last:border-b not-last:border-zinc-100 dark:not-last:border-white/5">
                            <div class="min-w-0">
                                <p class="truncate text-xs font-medium text-zinc-800 dark:text-zinc-200">{{ $pending['section'] }}</p>
                                <p class="truncate text-[10px] text-zinc-500 dark:text-zinc-400">{{ $pending['teacher'] }}</p>
                            </div>
                            <flux:badge color="amber" size="sm">Not marked</flux:badge>
                        </div>
                    @endforeach
                </div>
            </div>
        </div>
    </div>

    <div class="absolute -bottom-6 -left-6 hidden items-center gap-3 rounded-xl border border-zinc-200 bg-white px-4 py-3 shadow-xl shadow-zinc-900/10 sm:flex dark:border-white/10 dark:bg-zinc-800 dark:shadow-black/40" aria-hidden="true">
        <span class="flex size-8 items-center justify-center rounded-full bg-emerald-100 text-emerald-700 dark:bg-emerald-500/15 dark:text-emerald-300">
            <flux:icon.check variant="mini" class="size-4" />
        </span>
        <div>
            <p class="text-xs font-semibold text-zinc-900 dark:text-white">Receipt 00128 · ₹16,700</p>
            <p class="text-[11px] text-zinc-500 dark:text-zinc-400">Paid by UPI · Aarav Sharma, 6 – B</p>
        </div>
    </div>
</div>
