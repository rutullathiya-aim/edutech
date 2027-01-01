<div>
    <flux:modal name="grade-scale-form-modal" wire:model="showFormModal" class="w-full max-w-lg" data-test="grade-scale-form-modal">
        @if ($showFormModal)
            @php($isEditing = $editingId !== null)
            @php($bandRows = is_array($bands) ? array_values($bands) : [])

            <form
                wire:key="grade-scale-form-{{ $editingId ?? 'create' }}-{{ $editingVersion ?? 'new' }}"
                wire:submit="save"
                novalidate
                class="space-y-6"
            >
                <div>
                    <flux:heading size="lg">{{ $isEditing ? __('Edit grade scale') : __('Add grade scale') }}</flux:heading>
                    <flux:subheading>{{ __('Enter each grade, highest first, with the lowest percentage that earns it. The lowest grade must start at 0%.') }}</flux:subheading>
                </div>

                @if ($gradesFrozen)
                    <flux:callout
                        variant="warning"
                        icon="lock-closed"
                        :heading="__('Grades are locked')"
                        :text="__('A locked exam or a closed year uses this scale, so only its name can change. Add a new scale for different grades.')"
                        data-test="grade-scale-frozen-notice"
                    />
                @endif

                <flux:input
                    wire:model="name"
                    :label="__('Scale name')"
                    type="text"
                    maxlength="40"
                    placeholder="CBSE"
                    required
                    data-test="grade-scale-name-input"
                />

                <div class="space-y-3">
                    <div class="grid grid-cols-[1fr_1fr_2.25rem] gap-3 text-sm font-medium text-zinc-800 dark:text-white">
                        <span id="grade-scale-grade-label">{{ __('Grade') }}</span>
                        <span id="grade-scale-percent-label">{{ __('From (%)') }}</span>
                        <span class="sr-only">{{ __('Remove') }}</span>
                    </div>

                    @foreach ($bandRows as $index => $band)
                        <div wire:key="grade-scale-band-{{ $index }}" class="space-y-1" data-test="grade-scale-band-row-{{ $index }}">
                            <div class="grid grid-cols-[1fr_1fr_2.25rem] items-start gap-3">
                                <flux:input
                                    wire:model="bands.{{ $index }}.grade"
                                    type="text"
                                    maxlength="5"
                                    :placeholder="$loop->first ? 'A1' : ''"
                                    aria-labelledby="grade-scale-grade-label"
                                    :disabled="$gradesFrozen"
                                    data-test="grade-scale-band-grade-{{ $index }}"
                                />
                                <flux:input
                                    wire:model="bands.{{ $index }}.min_percent"
                                    type="number"
                                    inputmode="decimal"
                                    min="0"
                                    max="100"
                                    step="0.01"
                                    aria-labelledby="grade-scale-percent-label"
                                    :disabled="$gradesFrozen"
                                    data-test="grade-scale-band-percent-{{ $index }}"
                                />
                                @if (! $gradesFrozen && $this->canRemoveBand)
                                    <flux:button
                                        type="button"
                                        variant="ghost"
                                        icon="x-mark"
                                        wire:click="removeBand({{ $index }})"
                                        :aria-label="__('Remove grade :number', ['number' => $index + 1])"
                                        data-test="grade-scale-remove-band-{{ $index }}"
                                    />
                                @endif
                            </div>
                            <flux:error name="bands.{{ $index }}.grade" />
                            <flux:error name="bands.{{ $index }}.min_percent" />
                        </div>
                    @endforeach

                    <flux:error name="bands" />

                    @if (! $gradesFrozen && $this->canAddBand)
                        <flux:button type="button" size="sm" variant="ghost" icon="plus" wire:click="addBand" data-test="grade-scale-add-band">
                            {{ __('Add grade') }}
                        </flux:button>
                    @endif
                </div>

                <div class="flex justify-end gap-2">
                    <flux:modal.close>
                        <flux:button variant="filled" type="button" wire:loading.attr="disabled" wire:target="save">{{ __('Cancel') }}</flux:button>
                    </flux:modal.close>

                    <flux:button variant="primary" type="submit" :loading="true" data-test="save-grade-scale-button">
                        {{ $isEditing ? __('Save changes') : __('Add scale') }}
                    </flux:button>
                </div>
            </form>
        @endif
    </flux:modal>
</div>
