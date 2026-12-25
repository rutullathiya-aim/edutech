<div>
    <flux:modal name="subject-teachers-modal" wire:model="showModal" class="w-full max-w-2xl" data-test="subject-teachers-modal">
        @if ($showModal)
            <form wire:key="subject-teachers-form-{{ $sectionId }}-{{ $version }}" wire:submit="save" class="space-y-6">
                <div>
                    <flux:heading size="lg">{{ __('Subject teachers: :section', ['section' => $sectionLabel ?? '']) }}</flux:heading>
                    <flux:subheading>
                        @if ($isReadOnly)
                            {{ __('Who teaches each subject in :year.', ['year' => $academicYearName ?? '']) }}
                        @else
                            {{ __('Pick who teaches each subject in :year. Leave a subject unassigned if this section does not study it.', ['year' => $academicYearName ?? '']) }}
                        @endif
                    </flux:subheading>
                </div>

                @if ($this->subjects->isEmpty())
                    <flux:callout variant="secondary" icon="book-open" :text="__('Add subjects in the Subjects tab first.')" />
                @else
                    <div class="divide-y divide-zinc-200 rounded-lg border border-zinc-200 dark:divide-zinc-700 dark:border-zinc-700">
                        @foreach ($this->subjects as $subject)
                            @php($savedTeacher = $savedTeachers[$subject->id] ?? null)
                            <div class="flex flex-col gap-2 px-4 py-3 sm:flex-row sm:items-center sm:justify-between sm:gap-4" wire:key="subject-teacher-row-{{ $subject->id }}" data-test="subject-teacher-row-{{ $subject->id }}">
                                <div class="flex min-w-0 flex-wrap items-center gap-2">
                                    <span class="font-medium text-zinc-800 dark:text-zinc-100">{{ $subject->name }}</span>
                                    @if ($subject->kind === \App\Enums\SubjectKind::CoScholastic)
                                        <flux:badge size="sm" :color="$subject->kind->badgeColor()">{{ $subject->kind->label() }}</flux:badge>
                                    @endif
                                    @if ($subject->isInactive())
                                        <flux:badge size="sm" color="zinc">{{ __('Inactive') }}</flux:badge>
                                    @endif
                                </div>

                                <div class="w-full sm:w-72 sm:shrink-0">
                                    @if ($isReadOnly)
                                        @if ($savedTeacher !== null)
                                            <span class="text-sm text-zinc-700 dark:text-zinc-200">{{ $savedTeacher['name'] }}</span>
                                        @else
                                            <flux:text variant="subtle" inline>{{ __('Not assigned') }}</flux:text>
                                        @endif
                                    @else
                                        <flux:select
                                            wire:model="teachers.{{ $subject->id }}"
                                            :aria-label="__('Teacher for :subject', ['subject' => $subject->name])"
                                            data-test="subject-teacher-select-{{ $subject->id }}"
                                        >
                                            <flux:select.option value="">{{ __('Not assigned') }}</flux:select.option>

                                            @if ($savedTeacher !== null && ! in_array($savedTeacher['id'], $this->candidateUserIds, true))
                                                <flux:select.option :value="$savedTeacher['id']" disabled wire:key="subject-teacher-disabled-{{ $subject->id }}">
                                                    {{ $savedTeacher['name'] }} ({{ __('Disabled') }})
                                                </flux:select.option>
                                            @endif

                                            @foreach ($this->candidates as $candidate)
                                                @php($candidateRole = $this->candidateRoleLabels[$candidate->user_id] ?? null)
                                                <flux:select.option :value="$candidate->user_id" wire:key="subject-teacher-{{ $subject->id }}-{{ $candidate->user_id }}">
                                                    {{ $candidate->user?->name ?? '' }}@if ($candidateRole !== null) ({{ $candidateRole }})@endif
                                                </flux:select.option>
                                            @endforeach
                                        </flux:select>
                                        <flux:error name="teachers.{{ $subject->id }}" />
                                    @endif
                                </div>
                            </div>
                        @endforeach
                    </div>
                @endif

                <flux:error name="teachers" />

                <div class="flex justify-end gap-2">
                    <flux:modal.close>
                        <flux:button variant="filled" type="button" wire:loading.attr="disabled" wire:target="save">{{ $isReadOnly ? __('Close') : __('Cancel') }}</flux:button>
                    </flux:modal.close>

                    @if (! $isReadOnly && $this->subjects->isNotEmpty())
                        <flux:button variant="primary" type="submit" :loading="true" data-test="save-subject-teachers-button">
                            {{ __('Save subject teachers') }}
                        </flux:button>
                    @endif
                </div>
            </form>
        @endif
    </flux:modal>
</div>
