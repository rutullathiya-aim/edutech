<div class="flex flex-col gap-5">
    @php
        $school = $this->school;
        $schoolId = $school->id;
        $schoolToday = $school->today();
        $openAcademicYears = $this->openAcademicYears;
        $activeClasses = $this->activeClasses;
        $sections = $this->sections;
        $siblingSuggestions = $this->siblingSuggestions;
        $canViewSensitive = $this->canViewSensitive;
        $guardianCount = count($guardians);
    @endphp

    <flux:breadcrumbs class="flex-wrap">
        <flux:breadcrumbs.item
            :href="route('students.index', ['school' => $schoolId])"
            wire:navigate
            data-test="back-to-students"
        >
            {{ __('Students') }}
        </flux:breadcrumbs.item>
        <flux:breadcrumbs.item aria-current="page">{{ __('Add student') }}</flux:breadcrumbs.item>
    </flux:breadcrumbs>

    <div class="min-w-0 space-y-1">
        <flux:heading size="xl" level="1">{{ __('Add student') }}</flux:heading>
        <flux:text>{{ __('Enter birth-certificate details, class placement, guardians, address, IDs, and DPDP consent.') }}</flux:text>
    </div>

    <form wire:submit="save" novalidate class="flex flex-col gap-5">
        @if ($errors->any())
            <flux:callout variant="danger" icon="exclamation-triangle" data-test="form-error-summary">
                <flux:callout.heading>{{ __('Please fix the following errors before saving.') }}</flux:callout.heading>
                <flux:callout.text>
                    <ul class="mt-1 list-disc space-y-0.5 ps-5 text-sm">
                        @foreach ($errors->all() as $message)
                            <li>{{ $message }}</li>
                        @endforeach
                    </ul>
                </flux:callout.text>
            </flux:callout>
        @endif

        {{-- Group 1: Student details --}}
        <flux:card body="separated" class="p-0!">
            <flux:card.header class="flex items-center gap-2.5">
                <flux:icon.user variant="outline" class="size-5 shrink-0 text-(--color-accent)" />
                <flux:heading size="lg">{{ __('Student details') }}</flux:heading>
            </flux:card.header>

            <flux:card.body class="p-6">
                <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
                    <flux:input
                        wire:model="form.admission_no"
                        maxlength="30"
                        :label="__('Admission number')"
                        required
                        label:required="true"
                        :placeholder="__('e.g. SPS-0143')"
                        data-test="admit-admission-no"
                    />

                    <x-date-picker
                        wire:model="form.admission_date"
                        :label="__('Admission date')"
                        :max="$schoolToday->addYear()->toDateString()"
                        required
                        data-test="admit-admission-date"
                    />

                    <flux:select
                        wire:model="form.gender"
                        :label="__('Gender')"
                        required
                        label:required="true"
                        data-test="admit-gender"
                    >
                        @foreach (\App\Enums\Gender::cases() as $genderCase)
                            <flux:select.option :value="$genderCase->value" wire:key="admit-gender-{{ $genderCase->value }}">
                                {{ $genderCase->label() }}
                            </flux:select.option>
                        @endforeach
                    </flux:select>

                    <div class="sm:col-span-2">
                        <flux:input
                            wire:model="form.name"
                            maxlength="150"
                            :label="__('Full name (as per birth certificate)')"
                            required
                            label:required="true"
                            :placeholder="__('e.g. Aarav Rajesh Sharma')"
                            data-test="admit-name"
                        />
                    </div>

                    <x-date-picker
                        wire:model="form.date_of_birth"
                        :label="__('Date of birth')"
                        :max="$schoolToday->subDay()->toDateString()"
                        required
                        data-test="admit-dob"
                    />

                    <flux:input
                        wire:model="form.nationality"
                        maxlength="50"
                        :label="__('Nationality')"
                        :placeholder="__('Indian')"
                        data-test="admit-nationality"
                    />

                    <flux:input
                        wire:model="form.mother_tongue"
                        maxlength="50"
                        :label="__('Mother tongue')"
                        :placeholder="__('Optional')"
                        data-test="admit-mother-tongue"
                    />

                    <flux:select wire:model="form.blood_group" :label="__('Blood group')" data-test="admit-blood-group">
                        <flux:select.option value="">{{ __('Select blood group (optional)') }}</flux:select.option>
                        @foreach (\App\Enums\BloodGroup::cases() as $bloodGroupCase)
                            <flux:select.option :value="$bloodGroupCase->value" wire:key="admit-blood-group-{{ $bloodGroupCase->value }}">
                                {{ $bloodGroupCase->label() }}
                            </flux:select.option>
                        @endforeach
                    </flux:select>
                </div>
            </flux:card.body>
        </flux:card>

        {{-- Group 2: Class and section placement --}}
        <flux:card body="separated" class="p-0!">
            <flux:card.header class="flex items-center gap-2.5">
                <flux:icon.academic-cap variant="outline" class="size-5 shrink-0 text-(--color-accent)" />
                <flux:heading size="lg">{{ __('Class and section placement') }}</flux:heading>
            </flux:card.header>

            <flux:card.body class="space-y-5 p-6">
                <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
                    <div>
                        <flux:select
                            wire:model.live="academic_year_id"
                            :label="__('Academic year')"
                            required
                            label:required="true"
                            data-test="admit-year-select"
                        >
                            <flux:select.option value="">{{ __('Select academic year') }}</flux:select.option>
                            @foreach ($openAcademicYears as $year)
                                <flux:select.option :value="$year->id" wire:key="admit-year-{{ $year->id }}">
                                    {{ $year->name }}@if ($year->is_current) ({{ __('Current') }})@endif
                                </flux:select.option>
                            @endforeach
                        </flux:select>
                        <flux:error name="enrolled_on" />
                    </div>

                    <flux:select
                        wire:model.live="class_id"
                        :label="__('Class')"
                        required
                        label:required="true"
                        data-test="admit-class-select"
                    >
                        <flux:select.option value="">{{ __('Select class') }}</flux:select.option>
                        @foreach ($activeClasses as $schoolClass)
                            <flux:select.option :value="$schoolClass->id" wire:key="admit-class-{{ $schoolClass->id }}">
                                {{ $schoolClass->name }}
                            </flux:select.option>
                        @endforeach
                    </flux:select>

                    <flux:select
                        wire:model.live="section_id"
                        :label="__('Section')"
                        required
                        label:required="true"
                        data-test="admit-section-select"
                    >
                        <flux:select.option value="">{{ __('Select section') }}</flux:select.option>
                        @foreach ($sections as $section)
                            <flux:select.option :value="$section->id" wire:key="admit-section-{{ $section->id }}">
                                {{ $section->name }}
                            </flux:select.option>
                        @endforeach
                    </flux:select>

                    <flux:input
                        wire:model="roll_number"
                        type="number"
                        min="1"
                        max="65535"
                        step="1"
                        :label="__('Roll number (optional)')"
                        data-test="admit-roll-number"
                    />
                </div>
            </flux:card.body>
        </flux:card>

        {{-- Group 3: Guardians --}}
        <flux:card body="separated" class="p-0!">
            <flux:card.header class="flex flex-wrap items-center justify-between gap-3">
                <div class="flex items-start gap-2.5">
                    <flux:icon.users variant="outline" class="mt-0.5 size-5 shrink-0 text-(--color-accent)" />
                    <div>
                        <flux:heading size="lg">{{ __('Guardians') }}</flux:heading>
                        <flux:text size="sm">{{ __('Add 1 to 3 guardians. At least one guardian and a primary contact mobile number are required.') }}</flux:text>
                    </div>
                </div>

                @if ($guardianCount < 3)
                    <flux:button type="button" size="sm" variant="filled" icon="plus" wire:click="addGuardian" data-test="add-guardian-row">
                        {{ __('Add guardian') }}
                    </flux:button>
                @endif
            </flux:card.header>

            <flux:card.body class="space-y-4 p-6">
                <flux:error name="guardians" />

                @foreach ($guardians as $index => $guardianRow)
                    @php
                        $linkedId = $linkedGuardianIds[$index] ?? null;
                        $suggestions = $siblingSuggestions[$index] ?? [];
                    @endphp
                    <div
                        wire:key="admit-guardian-{{ $index }}"
                        class="space-y-4 rounded-lg border border-zinc-800/10 bg-zinc-50/50 p-4 dark:border-white/10 dark:bg-white/[2%]"
                        data-test="admit-guardian-row-{{ $index }}"
                    >
                        <div class="flex flex-wrap items-center justify-between gap-2 border-b border-zinc-800/10 pb-3 dark:border-white/10">
                            <div class="flex items-center gap-2">
                                <flux:heading>{{ __('Guardian :number', ['number' => $index + 1]) }}</flux:heading>

                                @if ($guardianRow['is_primary'])
                                    <flux:badge color="green" size="sm" class="flex gap-1"><span aria-hidden="true">&#9679;</span> {{ __('Primary contact') }}</flux:badge>
                                @else
                                    <flux:button type="button" size="xs" variant="ghost" wire:click="setPrimaryGuardian({{ $index }})">
                                        {{ __('Set primary') }}
                                    </flux:button>
                                @endif
                            </div>

                            <div class="flex items-center gap-2">
                                @if ($linkedId !== null)
                                    <flux:button type="button" size="xs" variant="filled" wire:click="unlinkSiblingGuardian({{ $index }})">
                                        {{ __('Unlink sibling guardian') }}
                                    </flux:button>
                                @endif

                                @if ($guardianCount > 1)
                                    <flux:button type="button" size="xs" variant="ghost" icon="trash" wire:click="removeGuardian({{ $index }})">
                                        {{ __('Remove') }}
                                    </flux:button>
                                @endif
                            </div>
                        </div>

                        @if ($linkedId !== null)
                            <flux:callout variant="success" icon="link" data-test="linked-guardian-callout-{{ $index }}">
                                <flux:callout.heading>{{ __('Linked existing guardian: :label', ['label' => $linkedGuardianLabels[$index] ?? $guardianRow['name']]) }}</flux:callout.heading>
                            </flux:callout>
                        @endif

                        <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
                            <flux:input
                                wire:model="guardians.{{ $index }}.name"
                                maxlength="150"
                                :label="__('Guardian name')"
                                :disabled="$linkedId !== null"
                                required
                                :label:required="$linkedId === null"
                                data-test="guardian-name-{{ $index }}"
                            />

                            <flux:input
                                wire:model.live.debounce.300ms="guardians.{{ $index }}.mobile"
                                :label="__('Mobile number')"
                                :disabled="$linkedId !== null"
                                :placeholder="__('10-digit Indian mobile')"
                                data-test="guardian-mobile-{{ $index }}"
                            />

                            <flux:select
                                wire:model="guardians.{{ $index }}.relationship"
                                :label="__('Relationship')"
                                required
                                label:required="true"
                                data-test="guardian-relationship-{{ $index }}"
                            >
                                @foreach (\App\Enums\GuardianRelationship::cases() as $rel)
                                    <flux:select.option :value="$rel->value" wire:key="guardian-rel-{{ $index }}-{{ $rel->value }}">
                                        {{ $rel->label() }}
                                    </flux:select.option>
                                @endforeach
                            </flux:select>

                            <flux:input
                                wire:model="guardians.{{ $index }}.email"
                                maxlength="255"
                                type="email"
                                :label="__('Email (optional)')"
                                :disabled="$linkedId !== null"
                            />

                            <flux:input
                                wire:model="guardians.{{ $index }}.occupation"
                                maxlength="100"
                                :label="__('Occupation (optional)')"
                                :disabled="$linkedId !== null"
                            />
                        </div>

                        @if ($linkedId === null && $suggestions !== [])
                            <flux:callout variant="warning" icon="user-group" data-test="sibling-suggestions-{{ $index }}">
                                <flux:callout.heading>{{ __('Matching guardian already exists in this school:') }}</flux:callout.heading>
                                <flux:callout.text>
                                    <div class="mt-2 space-y-2">
                                        @foreach ($suggestions as $suggestion)
                                            <div class="flex flex-wrap items-center justify-between gap-2" wire:key="sibling-suggestion-{{ $index }}-{{ $suggestion['id'] }}">
                                                <span class="text-sm">{{ $suggestion['label'] }}</span>
                                                <flux:button
                                                    type="button"
                                                    size="xs"
                                                    variant="filled"
                                                    wire:click="linkSiblingGuardian({{ $index }}, {{ \Illuminate\Support\Js::from($suggestion['id']) }})"
                                                    data-test="link-sibling-{{ $index }}-{{ $suggestion['id'] }}"
                                                >
                                                    {{ __('Link instead?') }}
                                                </flux:button>
                                            </div>
                                        @endforeach
                                    </div>
                                </flux:callout.text>
                            </flux:callout>
                        @endif
                    </div>
                @endforeach
            </flux:card.body>
        </flux:card>

        {{-- Group 4: Address and previous schooling --}}
        <flux:card body="separated" class="p-0!">
            <flux:card.header class="flex items-center gap-2.5">
                <flux:icon.map-pin variant="outline" class="size-5 shrink-0 text-(--color-accent)" />
                <flux:heading size="lg">{{ __('Address and previous schooling') }}</flux:heading>
            </flux:card.header>

            <flux:card.body class="space-y-5 p-6">
                <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
                    <div class="sm:col-span-2 lg:col-span-3">
                        <flux:input wire:model="form.address_line" maxlength="255" :label="__('Address line')" />
                    </div>

                    <flux:input wire:model="form.city" maxlength="100" :label="__('City / Village')" />

                    <flux:select wire:model="form.state" :label="__('State / UT')">
                        <flux:select.option value="">{{ __('Select state (optional)') }}</flux:select.option>
                        @foreach (\App\Enums\IndianState::cases() as $stateCase)
                            <flux:select.option :value="$stateCase->value" wire:key="admit-state-{{ \Illuminate\Support\Str::slug($stateCase->value) }}">
                                {{ $stateCase->value }}
                            </flux:select.option>
                        @endforeach
                    </flux:select>

                    <flux:input wire:model="form.pincode" maxlength="6" :label="__('PIN code')" :placeholder="__('6 digits')" />
                </div>

                <div class="grid gap-4 border-t border-zinc-800/10 pt-5 sm:grid-cols-2 dark:border-white/10">
                    <flux:input wire:model="form.previous_school" maxlength="150" :label="__('Previous school (optional)')" />

                    <flux:input wire:model="form.previous_tc_no" maxlength="50" :label="__('Previous TC number (optional)')" />
                </div>
            </flux:card.body>
        </flux:card>

        {{-- Group 5: Statutory details and consent --}}
        <flux:card body="separated" class="p-0!">
            <flux:card.header class="flex items-center gap-2.5">
                <flux:icon.shield-check variant="outline" class="size-5 shrink-0 text-(--color-accent)" />
                <flux:heading size="lg">{{ __('Statutory details and consent') }}</flux:heading>
            </flux:card.header>

            <flux:card.body class="space-y-5 p-6">
                @if ($canViewSensitive)
                    <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
                        <flux:select wire:model="form.social_category" :label="__('Social category')" data-test="admit-social-category">
                            <flux:select.option value="">{{ __('Select category (optional)') }}</flux:select.option>
                            @foreach (\App\Enums\SocialCategory::cases() as $categoryCase)
                                <flux:select.option :value="$categoryCase->value" wire:key="admit-category-{{ $categoryCase->value }}">
                                    {{ $categoryCase->label() }}
                                </flux:select.option>
                            @endforeach
                        </flux:select>

                        <flux:select wire:model="form.religion" :label="__('Religion')" data-test="admit-religion">
                            <flux:select.option value="">{{ __('Select religion (optional)') }}</flux:select.option>
                            @foreach (\App\Enums\Religion::cases() as $religionCase)
                                <flux:select.option :value="$religionCase->value" wire:key="admit-religion-{{ $religionCase->value }}">
                                    {{ $religionCase->label() }}
                                </flux:select.option>
                            @endforeach
                        </flux:select>

                        <flux:input wire:model="form.apaar_id" maxlength="12" :label="__('APAAR ID (12 digits, optional)')" data-test="admit-apaar-id" />

                        <flux:input wire:model="form.pen" maxlength="11" :label="__('UDISE+ PEN (11 digits, optional)')" data-test="admit-pen" />

                        <flux:input wire:model="form.aadhaar_last4" :label="__('Aadhaar (last 4 digits, optional)')" maxlength="4" data-test="admit-aadhaar-last4" />
                    </div>
                @endif

                <div @class(['border-t border-zinc-800/10 pt-4 dark:border-white/10' => $canViewSensitive])>
                    <flux:checkbox
                        wire:model="consent_confirmed"
                        :label="__('Parent/guardian consent obtained')"
                        required
                        data-test="admit-consent-checkbox"
                    />
                    <flux:error name="consent_confirmed" />
                </div>
            </flux:card.body>
        </flux:card>

        <div class="flex flex-col-reverse gap-2 sm:flex-row sm:justify-end">
            <flux:button
                variant="filled"
                :href="route('students.index', ['school' => $schoolId])"
                wire:navigate
                wire:loading.attr="disabled"
                wire:target="save"
            >
                {{ __('Cancel') }}
            </flux:button>

            <flux:button type="submit" variant="primary" :loading="true" data-test="admit-submit-button">
                {{ __('Add student') }}
            </flux:button>
        </div>
    </form>
</div>
