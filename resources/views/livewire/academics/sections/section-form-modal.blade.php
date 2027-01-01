<div>
    <flux:modal name="section-form-modal" wire:model="showFormModal" class="w-full max-w-lg" data-test="section-form-modal">
        @if ($showFormModal)
            @php($isEditing = $editingId !== null)

            <form wire:key="section-form-{{ $editingId ?? 'create' }}-{{ $editingVersion ?? 'new' }}" wire:submit="save" novalidate class="space-y-6">
                <div>
                    <flux:heading size="lg">{{ $isEditing ? __('Edit section') : __('Add section') }}</flux:heading>
                    <flux:subheading>{{ __('Configure the section under :year.', ['year' => $academicYearName ?? '']) }}</flux:subheading>
                </div>

                <div class="flex flex-col gap-4">
                    <div>
                        <flux:select
                            wire:model="form.class_id"
                            :label="__('Class')"
                            :placeholder="__('Select class')"
                            :disabled="$isIdentityLocked"
                            required
                            :label:required="! $isIdentityLocked"
                            data-test="section-class-select"
                        >
                            @if (is_string($editingOriginalClassId) && ! $this->activeClasses->contains('id', $editingOriginalClassId))
                                <flux:select.option :value="$editingOriginalClassId" wire:key="class-option-{{ $editingOriginalClassId }}">
                                    {{ $editingOriginalClassName }} ({{ __('Inactive') }})
                                </flux:select.option>
                            @endif
                            @foreach ($this->activeClasses as $classOption)
                                <flux:select.option :value="$classOption->id" wire:key="class-option-{{ $classOption->id }}">
                                    {{ $classOption->name }}
                                </flux:select.option>
                            @endforeach
                        </flux:select>

                        @if ($isIdentityLocked)
                            <flux:text class="mt-2 text-xs" data-test="identity-locked-hint">{{ __('Class and section name are locked because student enrollments or attendance records already exist.') }}</flux:text>
                        @endif
                    </div>

                    <flux:input
                        wire:model="form.name"
                        :label="__('Section name')"
                        type="text"
                        placeholder="A"
                        maxlength="10"
                        :disabled="$isIdentityLocked"
                        required
                        :label:required="! $isIdentityLocked"
                        data-test="section-name-input"
                    />

                    <flux:input
                        wire:model="form.room"
                        :label="__('Room (optional)')"
                        type="text"
                        placeholder="Room 101"
                        maxlength="30"
                        data-test="section-room-input"
                    />

                    @if ($this->canAssignClassTeacher)
                        <flux:select wire:model="form.class_teacher_user_id" :label="__('Class teacher (optional)')" data-test="section-class-teacher-select">
                            <flux:select.option value="">{{ __('Unassigned') }}</flux:select.option>

                            @if (is_string($editingOriginalClassTeacherId) && ! in_array($editingOriginalClassTeacherId, $this->activeClassTeacherUserIds, true))
                                <flux:select.option :value="$editingOriginalClassTeacherId" disabled wire:key="teacher-form-opt-disabled-{{ $editingOriginalClassTeacherId }}">
                                    {{ $editingOriginalClassTeacherName }} ({{ __('Disabled') }})
                                </flux:select.option>
                            @endif

                            @foreach ($this->activeClassTeacherCandidates as $candidate)
                                @php($candidateRole = $this->activeClassTeacherRoleLabels[$candidate->user_id] ?? null)
                                @php($takenSection = $this->takenClassTeacherSections[$candidate->user_id] ?? null)
                                @php($takenSuffix = $takenSection !== null ? ' · '.__('Class teacher of :section', ['section' => $takenSection]) : '')
                                <flux:select.option
                                    :value="$candidate->user_id"
                                    :disabled="$takenSection !== null"
                                    wire:key="teacher-form-opt-{{ $candidate->user_id }}"
                                >
                                    {{ $candidate->user?->name ?? '' }}@if ($candidateRole !== null) ({{ $candidateRole }})@endif{{ $takenSuffix }}
                                </flux:select.option>
                            @endforeach
                        </flux:select>
                    @endif
                </div>

                <flux:error name="form.academic_year_id" />
                <flux:error name="form.section" />

                <div class="flex justify-end gap-2">
                    <flux:modal.close>
                        <flux:button variant="filled" type="button" wire:loading.attr="disabled" wire:target="save">{{ __('Cancel') }}</flux:button>
                    </flux:modal.close>

                    <flux:button variant="primary" type="submit" :loading="true" data-test="save-section-button">
                        {{ $isEditing ? __('Update section') : __('Save section') }}
                    </flux:button>
                </div>
            </form>
        @endif
    </flux:modal>
</div>
