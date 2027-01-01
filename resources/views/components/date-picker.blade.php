@props([
    'name' => $attributes->whereStartsWith('wire:model')->first(),
    'min' => null,
    'max' => null,
    'minYear' => null,
    'placeholder' => 'dd/mm/yyyy',
    'readonly' => false,
    'disabled' => false,
    'disabledExpr' => null,
    'required' => false,
    'clearable' => null,
    'invalid' => null,
])

@php
    $isReadonly = filter_var($readonly, FILTER_VALIDATE_BOOLEAN);
    $isDisabled = filter_var($disabled, FILTER_VALIDATE_BOOLEAN);
    $isRequired = filter_var($required, FILTER_VALIDATE_BOOLEAN);
    $isClearable = $clearable !== null ? filter_var($clearable, FILTER_VALIDATE_BOOLEAN) : ! $isRequired;
    $hasError = $invalid !== null
        ? filter_var($invalid, FILTER_VALIDATE_BOOLEAN)
        : (is_string($name) && $name !== '' && $errors->has($name));

    // The field wrapper marks the label required from the attributes, but @props above consumed `required`.
    $fieldAttributes = $isRequired ? $attributes->merge(['required' => true]) : $attributes;
    $wireModelAttributes = $attributes->whereStartsWith('wire:model');
    $inputAttributes = $attributes->only(['id', 'data-test', 'aria-label', 'aria-describedby', 'autofocus']);
    $todayString = \App\Support\IndianDate::today()->toDateString();

    $inputClasses = implode(' ', array_filter([
        'w-full border block disabled:shadow-none dark:shadow-none appearance-none',
        'text-base sm:text-sm rounded-lg py-2 h-10 leading-[1.375rem] ps-3',
        $isClearable ? 'pe-16' : 'pe-10',
        'bg-white dark:bg-white/10 dark:disabled:bg-white/[7%]',
        'text-zinc-700 disabled:text-zinc-500 placeholder-zinc-400 disabled:placeholder-zinc-400/70',
        'dark:text-zinc-300 dark:disabled:text-zinc-400 dark:placeholder-zinc-400 dark:disabled:placeholder-zinc-500',
        'shadow-xs border-zinc-200 border-b-zinc-300/80 disabled:border-b-zinc-200',
        'dark:border-white/10 dark:disabled:border-white/5',
        'data-invalid:shadow-none data-invalid:border-red-500 dark:data-invalid:border-red-500',
        'disabled:data-invalid:border-red-500 dark:disabled:data-invalid:border-red-500',
        'read-only:bg-zinc-50 dark:read-only:bg-white/[5%]',
    ]));
@endphp

<flux:with-field :attributes="$fieldAttributes" :$name>
    <div
        x-ref="root"
        x-data="edutechDatePicker()"
        x-modelable="value"
        {{ $wireModelAttributes }}
        {{ $attributes->only('class')->class('w-full relative block group/input') }}
        data-min="{{ is_string($min) ? $min : '' }}"
        data-max="{{ is_string($max) ? $max : '' }}"
        data-min-year="{{ $minYear !== null ? (int) $minYear : '' }}"
        data-readonly="{{ $isReadonly ? 'true' : 'false' }}"
        data-disabled="{{ $isDisabled ? 'true' : 'false' }}"
        @if (is_string($disabledExpr) && trim($disabledExpr) !== '')
            x-bind:data-disabled="({{ $disabledExpr }}) ? 'true' : 'false'"
        @endif
        data-required="{{ $isRequired ? 'true' : 'false' }}"
        data-today="{{ $todayString }}"
        data-invalid-message="{{ __('Please enter a valid date within the allowed range.') }}"
        @pointerdown.window="if (isOpen && $refs.triggerWrap && $refs.panel && ! $refs.triggerWrap.contains($event.target) && ! $refs.panel.contains($event.target)) { close(); }"
        @keydown.escape.window="if (isOpen) { $event.preventDefault(); $event.stopPropagation(); close(); }"
        @scroll.window.capture="if (isOpen) { positionPanel(); }"
        @resize.window="if (isOpen) { positionPanel(); }"
        data-flux-input
    >
        <div x-ref="triggerWrap" class="relative w-full">
            <input
                x-ref="displayInput"
                type="text"
                inputmode="numeric"
                autocomplete="off"
                x-model="typedText"
                x-on:click="open()"
                x-on:input="invalidMessage = ''"
                x-on:blur="commitTyped()"
                x-on:keydown.enter.prevent="commitTyped(); close();"
                x-on:keydown.arrow-down.prevent="open()"
                placeholder="{{ $placeholder }}"
                @if (is_string($name) && $name !== '') name="{{ $name }}" @endif
                @if ($isReadonly) readonly @endif
                @if ($isDisabled) disabled @endif
                @if (is_string($disabledExpr) && trim($disabledExpr) !== '')
                    x-bind:disabled="Boolean({{ $disabledExpr }})"
                @endif
                @if ($isRequired) required @endif
                @if ($hasError) aria-invalid="true" data-invalid @endif
                data-flux-control
                data-flux-group-target
                {{ $inputAttributes }}
                class="{{ $inputClasses }}"
            />

            <div class="absolute inset-y-0 end-0 flex items-center gap-0.5 pe-2">
                @if ($isClearable)
                    <button
                        type="button"
                        x-show="value !== '' && ! readonlyFlag && ! disabledFlag"
                        x-cloak
                        x-on:click.stop="clearDate()"
                        aria-label="{{ __('Clear date') }}"
                        class="flex size-7 items-center justify-center rounded-md text-zinc-400 hover:bg-zinc-100 hover:text-zinc-700 dark:text-zinc-400 dark:hover:bg-white/10 dark:hover:text-zinc-200"
                    >
                        <flux:icon.x-mark variant="micro" class="size-4" />
                    </button>
                @endif

                <button
                    type="button"
                    x-on:click.stop="toggle()"
                    x-bind:disabled="readonlyFlag || disabledFlag"
                    aria-label="{{ __('Open calendar') }}"
                    class="flex size-7 items-center justify-center rounded-md text-zinc-400 hover:bg-zinc-100 hover:text-zinc-700 disabled:pointer-events-none disabled:opacity-40 dark:text-zinc-400 dark:hover:bg-white/10 dark:hover:text-zinc-200"
                >
                    <flux:icon.calendar variant="mini" class="size-4" />
                </button>
            </div>
        </div>

        <p
            x-show="invalidMessage !== ''"
            x-cloak
            x-text="invalidMessage"
            role="status"
            aria-live="polite"
            class="mt-1 text-xs font-medium text-red-600 dark:text-red-400"
        ></p>

        <div
            x-ref="panel"
            popover="manual"
            wire:ignore.self
            x-bind:class="(! supportsPopover && ! isOpen) ? 'hidden' : ''"
            class="fixed inset-auto m-0 z-50 w-76 rounded-xl border border-zinc-200 bg-white p-3 text-zinc-800 shadow-lg dark:border-zinc-700 dark:bg-zinc-800 dark:text-zinc-100"
        >
            <div class="mb-2 flex items-center justify-between gap-1">
                <button
                    type="button"
                    x-on:click="prevMonth()"
                    aria-label="{{ __('Previous month') }}"
                    class="flex size-8 items-center justify-center rounded-md text-zinc-500 hover:bg-zinc-100 hover:text-zinc-800 dark:text-zinc-400 dark:hover:bg-white/10 dark:hover:text-white"
                >
                    <flux:icon.chevron-left variant="mini" class="size-4" />
                </button>

                <div class="flex items-center gap-1.5">
                    <select
                        x-model.number="viewMonth"
                        aria-label="{{ __('Month') }}"
                        class="h-8 rounded-md border border-zinc-200 bg-white px-2 text-xs font-medium text-zinc-700 focus:outline-hidden dark:border-zinc-600 dark:bg-zinc-700 dark:text-zinc-100"
                    >
                        <template x-for="(label, idx) in months" :key="idx">
                            <option :value="idx" x-text="label"></option>
                        </template>
                    </select>

                    <select
                        x-model.number="viewYear"
                        aria-label="{{ __('Year') }}"
                        class="h-8 rounded-md border border-zinc-200 bg-white px-2 text-xs font-medium text-zinc-700 focus:outline-hidden dark:border-zinc-600 dark:bg-zinc-700 dark:text-zinc-100"
                    >
                        <template x-for="yr in yearOptions()" :key="yr">
                            <option :value="yr" x-text="yr"></option>
                        </template>
                    </select>
                </div>

                <button
                    type="button"
                    x-on:click="nextMonth()"
                    aria-label="{{ __('Next month') }}"
                    class="flex size-8 items-center justify-center rounded-md text-zinc-500 hover:bg-zinc-100 hover:text-zinc-800 dark:text-zinc-400 dark:hover:bg-white/10 dark:hover:text-white"
                >
                    <flux:icon.chevron-right variant="mini" class="size-4" />
                </button>
            </div>

            <div class="mb-1 grid grid-cols-7 text-center text-[11px] font-medium text-zinc-400 dark:text-zinc-400">
                <span class="py-1">{{ __('Su') }}</span>
                <span class="py-1">{{ __('Mo') }}</span>
                <span class="py-1">{{ __('Tu') }}</span>
                <span class="py-1">{{ __('We') }}</span>
                <span class="py-1">{{ __('Th') }}</span>
                <span class="py-1">{{ __('Fr') }}</span>
                <span class="py-1">{{ __('Sa') }}</span>
            </div>

            <div class="grid grid-cols-7 gap-0.5 text-center text-xs">
                <template x-for="cell in cells()" :key="cell.iso">
                    <button
                        type="button"
                        x-on:click="selectDate(cell.iso)"
                        :disabled="cell.isDisabled"
                        x-text="cell.day"
                        :class="{
                            'bg-(--color-accent) text-(--color-accent-foreground) font-semibold hover:bg-(--color-accent)': cell.isSelected,
                            'ring-1 ring-(--color-accent)/60 font-medium': cell.isToday && ! cell.isSelected,
                            'text-zinc-700 dark:text-zinc-200 hover:bg-zinc-100 dark:hover:bg-white/10': ! cell.isSelected && cell.inCurrentMonth && ! cell.isDisabled,
                            'text-zinc-400 dark:text-zinc-500 hover:bg-zinc-100 dark:hover:bg-white/10': ! cell.isSelected && ! cell.inCurrentMonth && ! cell.isDisabled,
                            'opacity-35 cursor-not-allowed pointer-events-none': cell.isDisabled,
                        }"
                        class="flex h-8 w-full items-center justify-center rounded-md transition-colors"
                    ></button>
                </template>
            </div>

            <div class="mt-2 flex items-center justify-between border-t border-zinc-100 pt-2 dark:border-zinc-700">
                <button
                    type="button"
                    x-on:click="selectToday()"
                    :disabled="! isWithinBounds(todayIso)"
                    class="rounded-md px-2 py-1 text-xs font-medium text-(--color-accent) hover:bg-zinc-100 disabled:pointer-events-none disabled:opacity-40 dark:hover:bg-white/10"
                >
                    {{ __('Today') }}
                </button>

                @if ($isClearable)
                    <button
                        type="button"
                        x-show="value !== ''"
                        x-on:click="clearDate()"
                        class="rounded-md px-2 py-1 text-xs text-zinc-500 hover:bg-zinc-100 hover:text-zinc-800 dark:text-zinc-400 dark:hover:bg-white/10 dark:hover:text-zinc-200"
                    >
                        {{ __('Clear') }}
                    </button>
                @endif
            </div>
        </div>
    </div>
</flux:with-field>
