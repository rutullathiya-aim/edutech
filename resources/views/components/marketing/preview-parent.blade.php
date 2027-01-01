{{-- An HTML drawing of the parent portal on a phone, with sample data. --}}
<div {{ $attributes->class('relative') }} role="img" aria-label="{{ __('Preview of the parent portal on a phone with sample data: 96.4% attendance and a balance due of ₹8,500.') }}">
    <div class="absolute inset-x-6 -inset-y-6 -z-10 rounded-[3rem] bg-linear-to-tr from-sky-400/20 via-violet-400/15 to-transparent blur-2xl dark:from-sky-500/15 dark:via-violet-500/20"></div>

    <div class="mx-auto w-64 rounded-[2.5rem] border-[10px] border-zinc-900 bg-white shadow-2xl shadow-zinc-900/20 dark:border-zinc-700 dark:bg-zinc-900 dark:shadow-black/40" aria-hidden="true">
        <div class="mx-auto mt-2 h-1.5 w-16 rounded-full bg-zinc-200 dark:bg-zinc-700"></div>

        <div class="space-y-3 p-4">
            <div>
                <p class="text-sm font-semibold text-zinc-900 dark:text-white">Hi, Meena</p>
                <p class="text-[11px] text-zinc-500 dark:text-zinc-400">Sunrise Public School</p>
            </div>

            <div class="flex gap-1.5">
                <span class="rounded-full bg-violet-600 px-2.5 py-1 text-[11px] font-medium text-white">Diya · 3 – A</span>
                <span class="rounded-full px-2.5 py-1 text-[11px] font-medium text-zinc-600 ring-1 ring-zinc-200 dark:text-zinc-300 dark:ring-white/10">Kabir · 7 – B</span>
            </div>

            <div class="grid grid-cols-2 gap-2">
                <div class="rounded-xl border border-zinc-200 p-2.5 dark:border-white/10">
                    <p class="text-[10px] text-zinc-500 dark:text-zinc-400">Attendance</p>
                    <p class="text-lg font-semibold text-zinc-900 dark:text-white">96.4%</p>
                    <p class="text-[10px] text-zinc-500 dark:text-zinc-400">140 sessions marked</p>
                </div>
                <div class="rounded-xl border border-zinc-200 p-2.5 dark:border-white/10">
                    <p class="text-[10px] text-zinc-500 dark:text-zinc-400">Balance due</p>
                    <p class="text-lg font-semibold text-zinc-900 dark:text-white">₹8,500</p>
                    <p class="text-[10px] text-zinc-500 dark:text-zinc-400">Term 3 fees</p>
                </div>
            </div>

            <div class="rounded-xl border border-zinc-200 dark:border-white/10">
                <p class="border-b border-zinc-200 px-3 py-2 text-[11px] font-medium text-zinc-700 dark:border-white/10 dark:text-zinc-300">Recent attendance</p>
                @foreach ([['26/11/2026', 'Present', 'emerald'], ['25/11/2026', 'Present', 'emerald'], ['24/11/2026', 'Late', 'amber']] as [$day, $label, $color])
                    <div class="flex items-center justify-between gap-2 px-3 py-1.5 not-last:border-b not-last:border-zinc-100 dark:not-last:border-white/5">
                        <span class="text-xs text-zinc-700 dark:text-zinc-300">{{ $day }}</span>
                        <flux:badge :color="$color" size="sm">{{ $label }}</flux:badge>
                    </div>
                @endforeach
            </div>

            <div class="flex items-center justify-between gap-2 rounded-xl border border-zinc-200 px-3 py-2 dark:border-white/10">
                <div>
                    <p class="text-xs font-medium text-zinc-800 dark:text-zinc-200">Receipt 00112 · ₹12,000</p>
                    <p class="text-[10px] text-zinc-500 dark:text-zinc-400">Paid by UPI · 15/07/2026</p>
                </div>
                <flux:icon.printer variant="micro" class="size-3.5 text-zinc-400" />
            </div>
        </div>
    </div>
</div>
