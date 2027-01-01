@props([
    'paginator',
    'perPageModel',
])

@php($perPageOptions = \App\Support\TablePageSize::OPTIONS)

@if ($paginator->total() > min($perPageOptions))
    <div {{ $attributes->class('flex flex-col gap-3 sm:flex-row sm:items-center') }}>
        <div class="flex shrink-0 items-center gap-2">
            <flux:text class="whitespace-nowrap text-sm">{{ __('Rows per page') }}</flux:text>
            <div class="w-20">
                <flux:select size="sm" wire:model.live="{{ $perPageModel }}" :aria-label="__('Rows per page')" data-test="{{ $perPageModel }}-select">
                    @foreach ($perPageOptions as $perPageOption)
                        <flux:select.option :value="$perPageOption">{{ $perPageOption }}</flux:select.option>
                    @endforeach
                </flux:select>
            </div>
        </div>

        @if ($paginator->hasPages())
            <div class="min-w-0 flex-1">
                {{ $paginator->links() }}
            </div>
        @endif
    </div>
@endif
