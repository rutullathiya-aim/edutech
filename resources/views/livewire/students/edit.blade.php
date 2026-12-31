<div class="mx-auto flex w-full max-w-5xl flex-1 flex-col gap-6 py-4">
    @php
        $student = $this->student;
        $enrollment = $this->activeEnrollment;
        $links = $student->studentGuardians;
        $profileErrors = collect($errors->getMessages())
            ->filter(static fn (array $messages, string $key): bool => str_starts_with($key, 'form.'))
            ->flatten();
    @endphp

    <div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
        <div class="space-y-1">
            <flux:heading size="xl">{{ __('Edit student: :name', ['name' => $student->name]) }}</flux:heading>
            <flux:subheading class="font-mono">{{ $student->admission_no }}</flux:subheading>
        </div>

        <flux:button
            variant="ghost"
            :href="route('students.show', ['school' => $this->school->id, 'student' => $student->id])"
            wire:navigate
        >
            {{ __('Back to profile') }}
        </flux:button>
    </div>

    {{-- Section A: Profile --}}
    @if ($profileErrors->isNotEmpty())
        <flux:callout variant="danger" icon="exclamation-triangle" data-test="form-error-summary">
            <flux:callout.heading>{{ __('Please fix the following errors before saving.') }}</flux:callout.heading>
            <flux:callout.text>
                <ul class="mt-1 list-disc space-y-0.5 ps-5 text-sm">
                    @foreach ($profileErrors as $message)
                        <li>{{ $message }}</li>
                    @endforeach
                </ul>
            </flux:callout.text>
        </flux:callout>
    @endif

    <form wire:submit="saveProfile" novalidate class="space-y-6">
        <flux:card class="space-y-4 p-6">
            <flux:heading size="lg">{{ __('Profile details') }}</flux:heading>

            <div class="grid gap-4 sm:grid-cols-2">
                <flux:input wire:model="form.admission_no" maxlength="30" :label="__('Admission number')" required data-test="edit-admission-no" />
                <x-date-picker wire:model="form.admission_date" :label="__('Admission date')" :max="$this->school->today()->addYear()->toDateString()" required data-test="edit-admission-date" />

                <div class="sm:col-span-2">
                    <flux:input
                        wire:model.live.blur="form.name" maxlength="150"
                        :label="__('Full name')"
                        :disabled="! $this->canCorrectIdentity"
                        :description="$this->canCorrectIdentity ? null : __('Only the principal or an admin can correct the name or date of birth.')"
                        required
                        data-test="edit-name"
                    />
                </div>

                <x-date-picker
                    wire:model.live="form.date_of_birth"
                    :label="__('Date of birth')"
                    :max="$this->school->today()->subDay()->toDateString()"
                    :disabled="! $this->canCorrectIdentity"
                    required
                    data-test="edit-dob"
                />

                @if ($this->canCorrectIdentity && $this->isIdentityChange)
                    <div class="sm:col-span-2" data-test="correction-reason-field">
                        <flux:input
                            wire:model="form.correction_reason"
                            :label="__('Reason for correcting the name or date of birth')"
                            :description="__('Recorded in the audit log, for example: Corrected as per birth certificate no. 1234.')"
                            maxlength="255"
                            required
                            data-test="correction-reason-input"
                        />
                    </div>
                @endif

                <flux:select wire:model="form.gender" :label="__('Gender')" required data-test="edit-gender">
                    @foreach (\App\Enums\Gender::cases() as $genderCase)
                        <flux:select.option :value="$genderCase->value">{{ $genderCase->label() }}</flux:select.option>
                    @endforeach
                </flux:select>

                <flux:input wire:model="form.nationality" maxlength="50" :label="__('Nationality')" />
                <flux:input wire:model="form.mother_tongue" maxlength="50" :label="__('Mother tongue')" />

                <flux:select wire:model="form.blood_group" :label="__('Blood group')">
                    <flux:select.option value="">{{ __('None') }}</flux:select.option>
                    @foreach (\App\Enums\BloodGroup::cases() as $bloodGroupCase)
                        <flux:select.option :value="$bloodGroupCase->value">{{ $bloodGroupCase->label() }}</flux:select.option>
                    @endforeach
                </flux:select>

                <div class="sm:col-span-2">
                    <flux:input wire:model="form.address_line" maxlength="255" :label="__('Address line')" />
                </div>

                <flux:input wire:model="form.city" maxlength="100" :label="__('City / Village')" />

                <flux:select wire:model="form.state" :label="__('State / UT')">
                    <flux:select.option value="">{{ __('Select state (optional)') }}</flux:select.option>
                    @foreach (\App\Enums\IndianState::cases() as $stateCase)
                        <flux:select.option :value="$stateCase->value">{{ $stateCase->value }}</flux:select.option>
                    @endforeach
                </flux:select>

                <flux:input wire:model="form.pincode" maxlength="6" :label="__('PIN code')" />
                <flux:input wire:model="form.previous_school" maxlength="150" :label="__('Previous school')" />
                <flux:input wire:model="form.previous_tc_no" maxlength="50" :label="__('Previous TC number')" />
            </div>

            @if ($this->canViewSensitive)
                <div class="border-t border-zinc-200 pt-4 dark:border-zinc-700" data-test="edit-sensitive-fields">
                    <flux:heading size="sm" class="mb-3">{{ __('Statutory and sensitive details') }}</flux:heading>

                    <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
                        <flux:select wire:model="form.social_category" :label="__('Social category')" data-test="edit-social-category">
                            <flux:select.option value="">{{ __('None') }}</flux:select.option>
                            @foreach (\App\Enums\SocialCategory::cases() as $categoryCase)
                                <flux:select.option :value="$categoryCase->value">{{ $categoryCase->label() }}</flux:select.option>
                            @endforeach
                        </flux:select>

                        <flux:select wire:model="form.religion" :label="__('Religion')" data-test="edit-religion">
                            <flux:select.option value="">{{ __('Not recorded') }}</flux:select.option>
                            @foreach (\App\Enums\Religion::cases() as $religionCase)
                                <flux:select.option :value="$religionCase->value">{{ $religionCase->label() }}</flux:select.option>
                            @endforeach
                        </flux:select>
                        <flux:input wire:model="form.apaar_id" maxlength="12" :label="__('APAAR ID')" data-test="edit-apaar-id" />
                        <flux:input wire:model="form.pen" maxlength="11" :label="__('UDISE+ PEN')" data-test="edit-pen" />
                        <flux:input wire:model="form.aadhaar_last4" :label="__('Aadhaar (last 4 digits)')" maxlength="4" data-test="edit-aadhaar-last4" />
                    </div>
                </div>
            @endif

            <flux:error name="form.student" />

            <div class="flex justify-end pt-2">
                <flux:button type="submit" variant="primary" :loading="true" data-test="save-profile-button">
                    {{ __('Save profile') }}
                </flux:button>
            </div>
        </flux:card>
    </form>

    <div class="grid gap-6 lg:grid-cols-2">
        <livewire:students.photo-card :student-id="$student->id" :key="'student-photo-card-'.$student->id" />
        <livewire:students.documents-card :student-id="$student->id" :key="'student-documents-card-'.$student->id" />
    </div>

    {{-- Section B: Section transfer within same academic year --}}
    <flux:card class="space-y-4 p-6">
        <flux:heading size="lg">{{ __('Class and section placement') }}</flux:heading>

        @if ($enrollment === null)
            <flux:text>{{ __('This student does not have an active enrollment.') }}</flux:text>

            @if ($student->status !== \App\Enums\StudentStatus::Active)
                <livewire:students.readmit-card :student-id="$student->id" :key="'student-readmit-card-'.$student->id" />
            @endif
        @elseif ($enrollment->academicYear->isClosed())
            <flux:callout variant="warning" icon="lock-closed">
                <flux:callout.heading>
                    {{ __('Enrollment year :year is closed and read-only.', ['year' => $enrollment->academicYear->name]) }}
                </flux:callout.heading>
            </flux:callout>
        @else
            <form wire:submit="saveSection" novalidate class="space-y-4">
                <flux:text class="text-sm">
                    {{ __('Moving sections within academic year :year keeps the enrollment record continuous.', ['year' => $enrollment->academicYear->name]) }}
                </flux:text>

                <div class="grid gap-4 sm:grid-cols-3">
                    <flux:select wire:model.live="class_id" :label="__('Class')" required data-test="edit-section-class">
                        <flux:select.option value="">{{ __('Select class') }}</flux:select.option>
                        @foreach ($this->activeClasses as $schoolClass)
                            <flux:select.option :value="$schoolClass->id">{{ $schoolClass->name }}</flux:select.option>
                        @endforeach
                    </flux:select>

                    <flux:select wire:model="section_id" :label="__('Section')" required data-test="edit-section-select">
                        <flux:select.option value="">{{ __('Select section') }}</flux:select.option>
                        @foreach ($this->sections as $section)
                            <flux:select.option :value="$section->id">{{ $section->name }}</flux:select.option>
                        @endforeach
                    </flux:select>

                    <flux:input wire:model="roll_number" type="number" min="1" max="65535" :label="__('Roll number (optional)')" data-test="edit-roll-number" />
                </div>

                @if ($this->isClassChange)
                    <flux:callout variant="warning" icon="exclamation-triangle" data-test="class-change-warning">
                        <flux:callout.heading>{{ __('This moves the student to another class') }}</flux:callout.heading>
                        <flux:callout.text>
                            {{ __('Use this only to correct a wrong class. The student\'s fees are billed again for the new class: unpaid charges change to the new class\'s fees, and charges already paid are kept as they are.') }}
                            @if ($this->hasExamMarks)
                                {{ __('Marks already entered stay with the old class\'s exams and will not appear in the new class\'s results.') }}
                            @endif
                        </flux:callout.text>
                    </flux:callout>

                    <flux:checkbox wire:model="confirmClassChange" :label="__('This is a class correction')" data-test="confirm-class-change-checkbox" />
                @endif

                <div class="flex justify-end">
                    <flux:button type="submit" variant="outline" :loading="true" data-test="save-section-button">
                        {{ __('Update section') }}
                    </flux:button>
                </div>
            </form>
        @endif
    </flux:card>

    {{-- Section C: Guardians --}}
    <flux:card class="space-y-5 p-6">
        <flux:heading size="lg">{{ __('Guardians') }}</flux:heading>

        <div class="space-y-3">
            @foreach ($links as $link)
                @php
                    $guardian = $link->guardian;
                    $detachWarning = $links->count() > 1 ? $this->guardianDetachWarning($guardian) : null;
                    $guardianTarget = ['studentId' => $student->id, 'guardianId' => $guardian->id];
                @endphp
                <div
                    wire:key="edit-guardian-link-{{ $link->id }}"
                    class="flex flex-col gap-3 rounded-lg border border-zinc-200 p-4 sm:flex-row sm:items-center sm:justify-between dark:border-zinc-700"
                    data-test="edit-guardian-row-{{ $guardian->id }}"
                >
                    <div class="space-y-1">
                        <div class="flex flex-wrap items-center gap-2">
                            <span class="font-semibold text-zinc-900 dark:text-zinc-100">{{ $guardian->name }}</span>
                            <flux:badge size="sm" color="zinc">{{ $link->relationship->label() }}</flux:badge>
                            @if ($link->isPrimary())
                                <flux:badge size="sm" color="green">{{ __('Primary contact') }}</flux:badge>
                            @endif
                        </div>

                        <div class="text-sm text-zinc-600 dark:text-zinc-400">
                            {{ $guardian->mobile ?? __('No mobile') }}
                            @if ($guardian->email !== null)
                                · {{ $guardian->email }}
                            @endif
                            @if ($guardian->occupation !== null)
                                · {{ $guardian->occupation }}
                            @endif
                        </div>

                        @if ($detachWarning !== null)
                            <div class="pt-1 text-xs font-medium text-amber-700 dark:text-amber-300" data-test="detach-portal-warning-{{ $guardian->id }}">
                                {{ $detachWarning }}
                            </div>
                        @endif
                    </div>

                    <div class="flex items-center gap-2">
                        <flux:button
                            size="sm"
                            variant="outline"
                            wire:click="$dispatch({{ \Illuminate\Support\Js::from(\App\Livewire\Students\GuardianFormModal::OPEN_EDIT_EVENT) }}, {{ \Illuminate\Support\Js::from($guardianTarget) }})"
                            data-test="edit-guardian-{{ $guardian->id }}"
                        >
                            {{ __('Edit') }}
                        </flux:button>

                        @if (! $link->isPrimary() && $guardian->mobile !== null)
                            <flux:button
                                size="sm"
                                variant="outline"
                                wire:click="setPrimaryGuardian({{ \Illuminate\Support\Js::from($guardian->id) }})"
                                data-test="make-primary-{{ $guardian->id }}"
                            >
                                {{ __('Make primary') }}
                            </flux:button>
                        @endif

                        @if ($links->count() > 1)
                            @if ($link->isPrimary())
                                <flux:button
                                    size="sm"
                                    variant="danger"
                                    wire:click="$dispatch({{ \Illuminate\Support\Js::from(\App\Livewire\Students\RemovePrimaryGuardianModal::OPEN_EVENT) }}, {{ \Illuminate\Support\Js::from($guardianTarget) }})"
                                    data-test="detach-primary-{{ $guardian->id }}"
                                >
                                    {{ __('Remove') }}
                                </flux:button>
                            @else
                                @php
                                    $detachConfirm = $detachWarning !== null
                                        ? __('Remove :name from this student? :warning', ['name' => $guardian->name, 'warning' => $detachWarning])
                                        : __('Remove :name from this student?', ['name' => $guardian->name]);
                                @endphp
                                <flux:button
                                    size="sm"
                                    variant="danger"
                                    wire:click="detachGuardian({{ \Illuminate\Support\Js::from($guardian->id) }})"
                                    wire:confirm="{{ $detachConfirm }}"
                                    data-test="detach-guardian-{{ $guardian->id }}"
                                >
                                    {{ __('Remove') }}
                                </flux:button>
                            @endif
                        @endif
                    </div>
                </div>
            @endforeach
        </div>

        @if ($links->count() < 3)
            <form wire:submit="attachGuardian" novalidate class="space-y-4 border-t border-zinc-200 pt-4 dark:border-zinc-700" data-test="attach-guardian-form">
                <flux:heading size="sm">{{ __('Add another guardian (max 3)') }}</flux:heading>

                @if ($linkedGuardianId !== null)
                    <flux:callout variant="success" icon="link" class="flex items-center justify-between gap-2">
                        <flux:callout.heading>{{ __('Linked existing guardian: :label', ['label' => $linkedGuardianLabel]) }}</flux:callout.heading>
                        <flux:button type="button" size="xs" variant="outline" wire:click="unlinkExistingGuardian">
                            {{ __('Unlink') }}
                        </flux:button>
                    </flux:callout>
                @endif

                <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
                    <flux:input wire:model="new_guardian_name" maxlength="150" :label="__('Name')" :disabled="$linkedGuardianId !== null" required data-test="attach-guardian-name" />
                    <flux:input wire:model.live.debounce.300ms="new_guardian_mobile" :label="__('Mobile number')" :disabled="$linkedGuardianId !== null" data-test="attach-guardian-mobile" />

                    <flux:select wire:model="new_guardian_relationship" :label="__('Relationship')" required data-test="attach-guardian-relationship">
                        @foreach (\App\Enums\GuardianRelationship::cases() as $rel)
                            <flux:select.option :value="$rel->value">{{ $rel->label() }}</flux:select.option>
                        @endforeach
                    </flux:select>

                    <flux:input wire:model="new_guardian_email" maxlength="255" type="email" :label="__('Email (optional)')" :disabled="$linkedGuardianId !== null" />
                    <flux:input wire:model="new_guardian_occupation" maxlength="100" :label="__('Occupation (optional)')" :disabled="$linkedGuardianId !== null" />

                    <div class="flex items-end pb-1">
                        <flux:checkbox wire:model="new_guardian_is_primary" :label="__('Set as primary contact')" />
                    </div>
                </div>

                @if ($linkedGuardianId === null && $this->siblingSuggestions !== [])
                    <div class="space-y-2 rounded-md bg-amber-50 p-3 dark:bg-amber-950/40" data-test="edit-sibling-suggestions">
                        <div class="text-xs font-medium text-amber-800 dark:text-amber-200">
                            {{ __('Matching guardian in this school:') }}
                        </div>
                        @foreach ($this->siblingSuggestions as $suggestion)
                            <div class="flex flex-wrap items-center justify-between gap-2 text-sm">
                                <span>{{ $suggestion['label'] }}</span>
                                <flux:button
                                    type="button"
                                    size="xs"
                                    variant="outline"
                                    wire:click="linkExistingGuardian({{ \Illuminate\Support\Js::from($suggestion['id']) }})"
                                >
                                    {{ __('Link instead?') }}
                                </flux:button>
                            </div>
                        @endforeach
                    </div>
                @endif

                <div class="flex justify-end">
                    <flux:button type="submit" variant="outline" :loading="true" data-test="attach-guardian-submit">
                        {{ __('Add guardian') }}
                    </flux:button>
                </div>
            </form>
        @endif
    </flux:card>

    @if ($leaveSyncMessage !== null)
        <flux:callout
            :variant="$leaveSyncVariant"
            :icon="$leaveSyncVariant === 'success' ? 'check-circle' : 'exclamation-triangle'"
            data-test="mark-student-left-sync-notice"
        >
            {{ $leaveSyncMessage }}
        </flux:callout>
    @endif

    @if ($this->activeEnrollment !== null)
        <flux:card class="space-y-4 p-6" data-test="mark-student-left-card">
            <div>
                <flux:heading size="lg">{{ __('Mark student left') }}</flux:heading>
                <flux:text class="mt-1 text-sm text-zinc-600 dark:text-zinc-400">
                    {{ __('Records a leaving date on :year (:class - :section) and cancels unpaid future fee instalments once synced.', [
                        'year' => $this->activeEnrollment->academicYear->name,
                        'class' => $this->activeEnrollment->section->schoolClass->name,
                        'section' => $this->activeEnrollment->section->name,
                    ]) }}
                </flux:text>
            </div>

            <div class="flex flex-wrap items-end gap-4">
                <x-date-picker
                    wire:model="leaveDate"
                    :label="__('Leaving date')"
                    :max="$this->school->today()->toDateString()"
                    required
                    class="min-w-48"
                    data-test="leave-date-input"
                />

                <flux:select wire:model="leavingReason" :label="__('Reason for leaving')" required class="min-w-64" data-test="leaving-reason-select">
                    <flux:select.option value="">{{ __('Select reason') }}</flux:select.option>
                    @foreach (\App\Enums\LeavingReason::leavingCases() as $leavingReasonOption)
                        <flux:select.option :value="$leavingReasonOption->value" wire:key="leaving-reason-{{ $leavingReasonOption->value }}">{{ $leavingReasonOption->label() }}</flux:select.option>
                    @endforeach
                </flux:select>

                <flux:input
                    wire:model="leavingRemarks"
                    :label="__('Remarks')"
                    :placeholder="__('e.g. Name of the new school')"
                    maxlength="255"
                    class="min-w-64 flex-1"
                    data-test="leaving-remarks-input"
                />

                <flux:modal.trigger name="mark-student-left-modal">
                    <flux:button type="button" variant="danger" data-test="mark-student-left-button">
                        {{ __('Mark as left') }}
                    </flux:button>
                </flux:modal.trigger>
            </div>
        </flux:card>

        <flux:modal name="mark-student-left-modal" class="w-full max-w-md" data-test="mark-student-left-modal">
            <div class="space-y-5">
                <div>
                    <flux:heading size="lg">{{ __('Mark student as left?') }}</flux:heading>
                    <flux:text class="mt-2">
                        {{ __(':name will be marked as left from the selected leaving date. This cannot be undone from this page.', ['name' => $student->name]) }}
                    </flux:text>
                </div>

                @if ($this->canViewFees && $this->enrollmentFeePosition['owed_due_paise'] > 0)
                    <flux:callout variant="warning" icon="exclamation-triangle" data-test="mark-left-dues-warning">
                        <flux:callout.text>
                            {{ __(':amount is still owed for fees already due. Schools usually collect dues before issuing the transfer certificate; leaving does not cancel them.', ['amount' => \App\Support\Money::format($this->enrollmentFeePosition['owed_due_paise'])]) }}
                        </flux:callout.text>
                    </flux:callout>
                @endif

                <div class="flex justify-end gap-2">
                    <flux:modal.close>
                        <flux:button type="button" variant="ghost" wire:loading.attr="disabled" wire:target="markStudentLeft">
                            {{ __('Cancel') }}
                        </flux:button>
                    </flux:modal.close>
                    <flux:button
                        type="button"
                        variant="danger"
                        wire:click="markStudentLeft"
                        :loading="true"
                        data-test="confirm-mark-student-left-button"
                    >
                        {{ __('Mark as left') }}
                    </flux:button>
                </div>
            </div>
        </flux:modal>

        @if ($this->activeEnrollment->is_new_admission)
            <flux:card class="space-y-4 p-6" data-test="withdraw-admission-card">
                <div>
                    <flux:heading size="lg">{{ __('Withdraw admission') }}</flux:heading>
                    <flux:text class="mt-1 text-sm text-zinc-600 dark:text-zinc-400">
                        {{ __('Use this when parents cancel a new admission. Every unpaid fee is cancelled, and amounts already paid are kept so a refund can be given under the school\'s refund policy. The admission number stays used.') }}
                    </flux:text>
                </div>

                <div class="flex flex-wrap items-end gap-4">
                    <x-date-picker
                        wire:model="withdrawalDate"
                        :label="__('Date of withdrawal')"
                        :max="$this->school->today()->toDateString()"
                        required
                        class="min-w-48"
                        data-test="withdrawal-date-input"
                    />

                    <flux:input
                        wire:model="withdrawalRemarks"
                        :label="__('Remarks (optional)')"
                        :placeholder="__('e.g. Parents moved to another city')"
                        maxlength="255"
                        class="min-w-64 flex-1"
                        data-test="withdrawal-remarks-input"
                    />

                    <flux:modal.trigger name="withdraw-admission-modal">
                        <flux:button type="button" variant="danger" data-test="withdraw-admission-button">
                            {{ __('Withdraw admission') }}
                        </flux:button>
                    </flux:modal.trigger>
                </div>
            </flux:card>

            <flux:modal name="withdraw-admission-modal" class="w-full max-w-md" data-test="withdraw-admission-modal">
                <div class="space-y-5">
                    <div>
                        <flux:heading size="lg">{{ __('Withdraw this admission?') }}</flux:heading>
                        <flux:text class="mt-2">
                            {{ __(':name\'s admission will be withdrawn and every unpaid fee cancelled. This cannot be undone from this page.', ['name' => $student->name]) }}
                        </flux:text>
                    </div>

                    @if ($this->canViewFees && $this->enrollmentFeePosition['paid_paise'] > 0)
                        <flux:callout variant="warning" icon="banknotes" data-test="withdraw-paid-warning">
                            <flux:callout.text>
                                {{ __(':amount has already been paid. It is kept on record; refund it under the school\'s refund policy.', ['amount' => \App\Support\Money::format($this->enrollmentFeePosition['paid_paise'])]) }}
                            </flux:callout.text>
                        </flux:callout>
                    @endif

                    <div class="flex justify-end gap-2">
                        <flux:modal.close>
                            <flux:button type="button" variant="ghost" wire:loading.attr="disabled" wire:target="withdrawAdmission">
                                {{ __('Cancel') }}
                            </flux:button>
                        </flux:modal.close>
                        <flux:button
                            type="button"
                            variant="danger"
                            wire:click="withdrawAdmission"
                            :loading="true"
                            data-test="confirm-withdraw-admission-button"
                        >
                            {{ __('Withdraw admission') }}
                        </flux:button>
                    </div>
                </div>
            </flux:modal>
        @endif
    @endif

    <livewire:students.guardian-form-modal />
    <livewire:students.remove-primary-guardian-modal />
</div>
