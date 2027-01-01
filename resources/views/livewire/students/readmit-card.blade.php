<div class="space-y-4" data-test="readmit-card">
    @if ($this->reinstatableEnrollment !== null)
        @php
            $leftEnrollment = $this->reinstatableEnrollment;
        @endphp
        <flux:callout icon="arrow-uturn-left" data-test="reinstate-callout">
            <flux:callout.heading>{{ __('Reinstate in :year', ['year' => $leftEnrollment->academicYear->name]) }}</flux:callout.heading>
            <flux:callout.text>
                {{ __('The student left :class - :section on :date. Reinstating reopens that enrollment as it was and restores the fee charges cancelled when they left. Use it when the leaving was recorded by mistake or the TC application was withdrawn.', [
                    'class' => $leftEnrollment->section->schoolClass->name,
                    'section' => $leftEnrollment->section->name,
                    'date' => $leftEnrollment->left_on?->format('d/m/Y') ?? '—',
                ]) }}
            </flux:callout.text>
            <div class="mt-3">
                <flux:button
                    type="button"
                    size="sm"
                    variant="primary"
                    wire:click="reinstate"
                    wire:confirm="{{ __('Reinstate this student in :year?', ['year' => $leftEnrollment->academicYear->name]) }}"
                    data-test="reinstate-button"
                >
                    {{ __('Reinstate student') }}
                </flux:button>
            </div>
        </flux:callout>
    @endif

    @if ($this->readmitYears->isNotEmpty())
        <div class="space-y-4 rounded-lg border border-zinc-200 p-4 dark:border-zinc-700" data-test="readmit-form">
            <div>
                <flux:heading>{{ __('Re-admit into a later year') }}</flux:heading>
                <flux:text>{{ __('The student keeps the same record and admission number.') }}</flux:text>
            </div>

            <div class="grid gap-4 sm:grid-cols-2">
                <flux:select wire:model.live="academic_year_id" :label="__('Academic year')" data-test="readmit-year-select">
                    @foreach ($this->readmitYears as $yearOption)
                        <flux:select.option :value="$yearOption->id" wire:key="readmit-year-{{ $yearOption->id }}">{{ $yearOption->name }}</flux:select.option>
                    @endforeach
                </flux:select>

                <flux:select wire:model.live="class_id" :label="__('Class')" data-test="readmit-class-select">
                    <flux:select.option value="">{{ __('Select class') }}</flux:select.option>
                    @foreach ($this->activeClasses as $classOption)
                        <flux:select.option :value="$classOption->id" wire:key="readmit-class-{{ $classOption->id }}">{{ $classOption->name }}</flux:select.option>
                    @endforeach
                </flux:select>

                <flux:select wire:model="section_id" :label="__('Section')" data-test="readmit-section-select">
                    <flux:select.option value="">{{ __('Select section') }}</flux:select.option>
                    @foreach ($this->sections as $sectionOption)
                        <flux:select.option :value="$sectionOption->id" wire:key="readmit-section-{{ $sectionOption->id }}">{{ $sectionOption->name }}</flux:select.option>
                    @endforeach
                </flux:select>

                <flux:input wire:model="roll_number" :label="__('Roll number (optional)')" type="number" min="1" data-test="readmit-roll-input" />

                <x-date-picker wire:model="enrolled_on" :label="__('Re-joining date')" required data-test="readmit-date-input" />
            </div>

            <flux:checkbox
                wire:model="is_new_admission"
                :label="__('Bill one-time admission fees again')"
                :description="__('Keep this ticked if your school charges an admission or re-admission fee.')"
                data-test="readmit-new-admission-checkbox"
            />

            <div class="flex justify-end">
                <flux:button type="button" variant="primary" wire:click="readmit" data-test="readmit-button">
                    {{ __('Re-admit student') }}
                </flux:button>
            </div>
        </div>
    @elseif ($this->reinstatableEnrollment === null)
        <flux:text data-test="readmit-no-open-year">{{ __('There is no open academic year to re-admit this student into. Create the next academic year first.') }}</flux:text>
    @endif
</div>
