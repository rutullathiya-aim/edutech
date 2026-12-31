{{-- An HTML drawing of a printed fee receipt with sample data. --}}
@php
    $lines = [
        ['label' => 'Tuition fee · Term 2', 'amount' => '₹12,000'],
        ['label' => 'Transport fee · Term 2', 'amount' => '₹3,500'],
        ['label' => 'Computer lab fee', 'amount' => '₹1,200'],
    ];
@endphp

<div {{ $attributes->class('relative') }} role="img" aria-label="{{ __('Preview of a fee receipt with sample data: receipt 00128 for ₹16,700, paid by UPI.') }}">
    <div class="absolute -inset-6 -z-10 rounded-[2.5rem] bg-linear-to-bl from-violet-400/20 via-sky-400/10 to-transparent blur-2xl dark:from-violet-500/20 dark:via-sky-500/10"></div>

    <div class="mx-auto max-w-md overflow-hidden rounded-2xl border border-zinc-200 bg-white shadow-xl shadow-zinc-900/5 dark:border-white/10 dark:bg-zinc-900 dark:shadow-black/30" aria-hidden="true">
        <div class="flex items-start justify-between gap-4 border-b border-dashed border-zinc-300 p-5 dark:border-white/15">
            <div>
                <p class="text-base font-semibold text-zinc-900 dark:text-white">Sunrise Public School</p>
                <p class="text-xs text-zinc-500 dark:text-zinc-400">Fee receipt · No. 00128 · 15/07/2026</p>
            </div>
            <flux:badge color="emerald" size="sm" icon="check-circle">Paid</flux:badge>
        </div>

        <div class="space-y-4 p-5">
            <div class="grid grid-cols-2 gap-3 text-xs">
                <div>
                    <p class="text-zinc-500 dark:text-zinc-400">Student</p>
                    <p class="font-medium text-zinc-900 dark:text-white">Aarav Sharma</p>
                </div>
                <div>
                    <p class="text-zinc-500 dark:text-zinc-400">Class</p>
                    <p class="font-medium text-zinc-900 dark:text-white">Class 6 – B · Adm. no. 1045</p>
                </div>
            </div>

            <div class="divide-y divide-zinc-100 rounded-xl border border-zinc-200 text-sm dark:divide-white/5 dark:border-white/10">
                @foreach ($lines as $line)
                    <div class="flex items-center justify-between gap-3 px-3 py-2">
                        <span class="text-zinc-600 dark:text-zinc-300">{{ $line['label'] }}</span>
                        <span class="font-medium text-zinc-900 tabular-nums dark:text-white">{{ $line['amount'] }}</span>
                    </div>
                @endforeach
                <div class="flex items-center justify-between gap-3 bg-zinc-50 px-3 py-2.5 dark:bg-white/5">
                    <span class="font-semibold text-zinc-900 dark:text-white">Total paid</span>
                    <span class="font-semibold text-zinc-900 tabular-nums dark:text-white">₹16,700</span>
                </div>
            </div>

            <div class="flex flex-wrap items-center justify-between gap-3 text-xs text-zinc-500 dark:text-zinc-400">
                <span>Paid by UPI · UTR 412356789012</span>
                <span class="inline-flex items-center gap-1.5 rounded-md px-2 py-1 font-medium text-zinc-700 ring-1 ring-zinc-200 dark:text-zinc-200 dark:ring-white/10">
                    <flux:icon.printer variant="micro" class="size-3.5" />
                    Print
                </span>
            </div>
        </div>
    </div>
</div>
