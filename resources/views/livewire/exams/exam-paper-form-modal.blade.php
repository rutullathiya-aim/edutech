<div>
    <flux:modal name="exam-paper-form-modal" wire:model="showFormModal" class="w-full max-w-xl" data-test="exam-paper-form-modal">
        @if ($showFormModal)
            @php($isEditing = $editingPaperId !== null)
            @php($componentRows = is_array($components) ? array_values($components) : [])

            <form
                wire:key="exam-paper-form-{{ $editingPaperId ?? 'create' }}-{{ $editingVersion ?? 'new' }}"
                wire:submit="save"
                novalidate
                class="space-y-6"
            >
                <div>
                    <flux:heading size="lg">
                        {{ $isEditing ? __(':subject paper for :class', ['subject' => $editingSubjectName, 'class' => $classLabel]) : __('Add a paper for :class', ['class' => $classLabel]) }}
                    </flux:heading>
                    <flux:subheading>{{ __('Split the marks into parts, such as Theory and Internal assessment, or keep one Total.') }}</flux:subheading>
                </div>

                @unless ($isEditing)
                    @if ($this->subjectOptions->isEmpty())
                        <flux:callout
                            variant="warning"
                            icon="exclamation-triangle"
                            :text="__('Every active scholastic subject already has a paper for this class. To add another, add the subject in Academics, Subjects first.')"
                            data-test="exam-paper-no-subjects-notice"
                        />
                    @else
                        <flux:select wire:model="subject_id" :label="__('Subject')" required data-test="exam-paper-subject-select">
                            <flux:select.option value="">{{ __('Select a subject') }}</flux:select.option>
                            @foreach ($this->subjectOptions as $subjectOption)
                                <flux:select.option :value="$subjectOption->id" wire:key="exam-paper-subject-{{ $subjectOption->id }}">
                                    {{ $subjectOption->name }}@if ($subjectOption->code) ({{ $subjectOption->code }})@endif
                                </flux:select.option>
                            @endforeach
                        </flux:select>
                    @endif
                @endunless

                <div class="grid gap-4 sm:grid-cols-2">
                    <x-date-picker
                        wire:model="exam_date"
                        :label="__('Date (optional)')"
                        :min="$yearStartsOn"
                        :max="$yearEndsOn"
                        data-test="exam-paper-date-input"
                    />

                    <flux:input
                        wire:model="pass_marks"
                        :label="__('Pass marks (optional)')"
                        :description="__('Leave blank for classes 1 to 8. Under the RTE Act those students are not held back, except where the state allows it in classes 5 and 8 after a re-exam.')"
                        type="number"
                        inputmode="numeric"
                        min="1"
                        step="1"
                        data-test="exam-paper-pass-marks-input"
                    />
                </div>

                <div
                    class="space-y-3"
                    x-data="{
                        get totalMaxMarks() {
                            return (Array.isArray($wire.components) ? $wire.components : Object.values($wire.components ?? {}))
                                .reduce((sum, row) => sum + (parseInt(row?.max_marks, 10) || 0), 0)
                        },
                    }"
                >
                    <div class="flex items-center justify-between gap-3">
                        <flux:label>{{ __('Parts') }}</flux:label>
                        <flux:button type="button" size="xs" variant="ghost" wire:click="useTheoryAndInternalSplit" data-test="exam-paper-theory-internal">
                            {{ __('Use Theory 80 + Internal 20') }}
                        </flux:button>
                    </div>

                    <div class="grid grid-cols-[1fr_6rem_6rem_2.25rem] gap-3 text-sm font-medium text-zinc-800 dark:text-white">
                        <span id="exam-paper-part-name-label">{{ __('Part name') }}</span>
                        <span id="exam-paper-part-max-label">{{ __('Max marks') }}</span>
                        <span id="exam-paper-part-pass-label">{{ __('Pass marks') }}</span>
                        <span class="sr-only">{{ __('Remove') }}</span>
                    </div>

                    @foreach ($componentRows as $index => $component)
                        <div wire:key="exam-paper-part-{{ $index }}" class="space-y-1" data-test="exam-paper-part-row-{{ $index }}">
                            <div class="grid grid-cols-[1fr_6rem_6rem_2.25rem] items-start gap-3">
                                <flux:input
                                    wire:model="components.{{ $index }}.name"
                                    type="text"
                                    maxlength="30"
                                    aria-labelledby="exam-paper-part-name-label"
                                    data-test="exam-paper-part-name-{{ $index }}"
                                />
                                <flux:input
                                    wire:model="components.{{ $index }}.max_marks"
                                    type="number"
                                    inputmode="numeric"
                                    min="1"
                                    max="{{ \App\Models\ExamPaperComponent::MAX_MARKS_LIMIT }}"
                                    step="1"
                                    aria-labelledby="exam-paper-part-max-label"
                                    data-test="exam-paper-part-max-{{ $index }}"
                                />
                                <flux:input
                                    wire:model="components.{{ $index }}.pass_marks"
                                    type="number"
                                    inputmode="numeric"
                                    min="1"
                                    max="{{ \App\Models\ExamPaperComponent::MAX_MARKS_LIMIT }}"
                                    step="1"
                                    :placeholder="__('None')"
                                    aria-labelledby="exam-paper-part-pass-label"
                                    data-test="exam-paper-part-pass-{{ $index }}"
                                />
                                @if ($this->canRemoveComponent)
                                    <flux:button
                                        type="button"
                                        variant="ghost"
                                        icon="x-mark"
                                        wire:click="removeComponent({{ $index }})"
                                        :aria-label="__('Remove part :number', ['number' => $index + 1])"
                                        data-test="exam-paper-remove-part-{{ $index }}"
                                    />
                                @endif
                            </div>
                            <flux:error name="components.{{ $index }}.id" />
                            <flux:error name="components.{{ $index }}.name" />
                            <flux:error name="components.{{ $index }}.max_marks" />
                            <flux:error name="components.{{ $index }}.pass_marks" />
                        </div>
                    @endforeach

                    <flux:error name="components" />

                    <flux:text class="text-sm">{{ __('Pass marks for a part are optional. Use them when each part must be passed on its own, as classes 11 and 12 do for theory and practical.') }}</flux:text>

                    <div class="flex items-center justify-between gap-3">
                        @if ($this->canAddComponent)
                            <flux:button type="button" size="sm" variant="ghost" icon="plus" wire:click="addComponent" data-test="exam-paper-add-part">
                                {{ __('Add part') }}
                            </flux:button>
                        @else
                            <span></span>
                        @endif

                        <flux:text class="text-sm">
                            {{ __('Maximum marks:') }} <span class="font-semibold tabular-nums text-zinc-800 dark:text-white" x-text="totalMaxMarks" data-test="exam-paper-total"></span>
                        </flux:text>
                    </div>
                </div>

                <div class="flex justify-end gap-2">
                    <flux:modal.close>
                        <flux:button variant="filled" type="button" wire:loading.attr="disabled" wire:target="save">{{ __('Cancel') }}</flux:button>
                    </flux:modal.close>

                    <flux:button variant="primary" type="submit" :loading="true" data-test="save-exam-paper-button">
                        {{ $isEditing ? __('Save paper') : __('Add paper') }}
                    </flux:button>
                </div>
            </form>
        @endif
    </flux:modal>
</div>
