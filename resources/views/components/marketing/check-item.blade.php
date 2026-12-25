<li {{ $attributes->class('flex gap-2.5 text-sm leading-6 text-zinc-700 dark:text-zinc-300') }}>
    <flux:icon.check-circle variant="mini" class="mt-0.5 size-5 shrink-0 text-violet-600 dark:text-violet-400" />
    <span>{{ $slot }}</span>
</li>
