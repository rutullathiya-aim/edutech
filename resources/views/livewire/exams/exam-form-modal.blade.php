<div>
    <flux:modal name="exam-form-modal" wire:model="showFormModal" class="w-full max-w-xl" data-test="exam-form-modal">
        @if ($showFormModal)
            @php($isEditing = $editingId !== null)

            <form
                wire:key="exam-form-{{ $editingId ?? 'create' }}-{{ $editingVersion ?? 'new' }}"
                wire:submit="save"
                novalidate
                class="space-y-6"
            >
                <div>
                    <flux:heading size="lg">{{ $isEditing ? __('Edit exam') : __('Add exam') }}</flux:heading>
                    <flux:subheading>
                        {{ $isEditing ? __('Change the exam\'s name or term.') : __('Name the exam and pick the classes that write it. You add papers on the next screen.') }}
                    </flux:subheading>
                </div>

                <div class="grid gap-4 sm:grid-cols-[2fr_1fr]">
                    <flux:input
                        wire:model="name"
                        :label="__('Exam name')"
                        type="text"
                        maxlength="60"
                        :placeholder="__('Half-Yearly Exam')"
                        required
                        data-test="exam-name-input"
                    />

                    <flux:select wire:model="term" :label="__('Term (optional)')" data-test="exam-term-select">
                        <flux:select.option value="">{{ __('No term') }}</flux:select.option>
                        @foreach ($this->termOptions as $termOption)
                            <flux:select.option :value="$termOption->value" wire:key="exam-term-{{ $termOption->value }}">{{ $termOption->label() }}</flux:select.option>
                        @endforeach
                    </flux:select>
                </div>

                @unless ($isEditing)
                    <div class="space-y-3">
                        <div class="flex items-center justify-between gap-3">
                            <flux:label>{{ __('Classes') }}</flux:label>
                            @if ($this->classOptions->isNotEmpty())
                                <div class="flex gap-1">
                                    <flux:button
                                        type="button"
                                        size="xs"
                                        variant="ghost"
                                        x-on:click="$wire.classIds = {{ \Illuminate\Support\Js::from($this->classOptions->pluck('id')->values()) }}"
                                        data-test="exam-select-all-classes"
                                    >
                                        {{ __('Select all') }}
                                    </flux:button>
                                    <flux:button type="button" size="xs" variant="ghost" x-on:click="$wire.classIds = []" data-test="exam-clear-classes">
                                        {{ __('Clear') }}
                                    </flux:button>
                                </div>
                            @endif
                        </div>

                        @if ($this->classOptions->isEmpty())
                            <flux:callout
                                variant="warning"
                                icon="exclamation-triangle"
                                :text="__('No class has a section in this academic year yet. Add sections in Academics first.')"
                                data-test="exam-no-classes-notice"
                            />
                        @else
                            <flux:checkbox.group wire:model="classIds" data-test="exam-classes-group">
                                <div class="grid grid-cols-2 gap-x-4 gap-y-2 sm:grid-cols-3">
                                    @foreach ($this->classOptions as $classOption)
                                        <flux:checkbox
                                            :value="$classOption->id"
                                            :label="$classOption->name"
                                            wire:key="exam-class-option-{{ $classOption->id }}"
                                            data-test="exam-class-option-{{ $classOption->id }}"
                                        />
                                    @endforeach
                                </div>
                            </flux:checkbox.group>
                        @endif

                        <flux:error name="class_ids" />
                    </div>

                    @if ($this->copyOptions->isNotEmpty())
                        <flux:field>
                            <flux:label>{{ __('Copy papers from (optional)') }}</flux:label>
                            <flux:select wire:model="copyFromExamId" data-test="exam-copy-from-select">
                                <flux:select.option value="">{{ __('Don\'t copy, set up papers from scratch') }}</flux:select.option>
                                @foreach ($this->copyOptions as $copyOption)
                                    <flux:select.option :value="$copyOption->id" wire:key="exam-copy-option-{{ $copyOption->id }}">
                                        {{ $copyOption->name }} ({{ $copyOption->academicYear->name }})
                                    </flux:select.option>
                                @endforeach
                            </flux:select>
                            <flux:description>{{ __('Copies each class\'s subjects, parts, pass marks, and grade scale. Dates are left empty.') }}</flux:description>
                            <flux:error name="copy_from_exam_id" />
                        </flux:field>
                    @endif
                @endunless

                <div class="flex justify-end gap-2">
                    <flux:modal.close>
                        <flux:button variant="filled" type="button" wire:loading.attr="disabled" wire:target="save">{{ __('Cancel') }}</flux:button>
                    </flux:modal.close>

                    <flux:button variant="primary" type="submit" :loading="true" data-test="save-exam-button">
                        {{ $isEditing ? __('Save changes') : __('Add exam') }}
                    </flux:button>
                </div>
            </form>
        @endif
    </flux:modal>
</div>
