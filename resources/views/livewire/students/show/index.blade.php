<div class="flex flex-col gap-5">
    @php
        $student = $this->student;
        $currentEnrollment = $this->currentEnrollment;
        $primaryGuardian = $this->primaryGuardian;
    @endphp

    <flux:breadcrumbs class="flex-wrap">
        <flux:breadcrumbs.item
            :href="route('students.index', ['school' => $this->school->id])"
            wire:navigate
            data-test="back-to-students"
        >
            {{ __('Students') }}
        </flux:breadcrumbs.item>
        <flux:breadcrumbs.item aria-current="page">{{ $student->name }}</flux:breadcrumbs.item>
    </flux:breadcrumbs>

    <flux:card class="relative">
        <div class="grid grid-cols-[auto_minmax(0,1fr)] gap-y-5 xl:gap-y-1 gap-x-3">
            <flux:avatar
                size="xl"
                :src="$student->photoUrl()"
                :name="$student->name"
                :initials="$student->initials()"
                color="auto"
                class="size-14 lg:size-16 xl:size-20 shrink-0 xl:row-span-2"
                data-test="student-avatar-image"
            />

            <div class="min-w-0 space-y-1 {{ $this->canManage ? 'pe-10' : '' }}">
                <div class="flex flex-wrap items-center gap-x-2 gap-y-1">
                    <flux:heading level="1" class="truncate text-lg! lg:text-xl! xl:text-2xl!">{{ $student->name }}</flux:heading>

                    <flux:badge :color="$student->status->badgeColor()" size="sm" class="flex gap-1" data-test="student-status-badge">
                        <span aria-hidden="true">&#9679;</span> {{ $student->status->label() }}
                    </flux:badge>
                </div>

                <flux:text class="xl:hidden">
                    {{ __('Admission No:') }} {{ $student->admission_no }}
                </flux:text>
            </div>

            <div class="col-span-2 flex flex-wrap md:flex-nowrap flex-col md:flex-row gap-3 md:gap-12 xl:gap-16 xl:col-span-1">
                <flux:text class="hidden xl:block" data-test="student-admission-no">
                    {{ __('Admission No:') }} {{ $student->admission_no }}
                </flux:text>
                <flux:separator vertical class="my-1 hidden xl:block" />
                <div class="flex gap-2.5 md:justify-center">
                    <flux:icon.academic-cap variant="outline" class="size-5 shrink-0 text-(--color-accent)" />
                    <div>
                        <flux:heading>{{ __('Class – Section') }}</flux:heading>
                        <flux:text>
                            @if ($currentEnrollment !== null)
                                {{ $currentEnrollment->section->schoolClass->name }} - {{ $currentEnrollment->section->name }}
                                @if ($currentEnrollment->roll_number !== null)
                                    · {{ __('Roll :roll', ['roll' => $currentEnrollment->roll_number]) }}
                                @endif
                            @else
                                —
                            @endif
                        </flux:text>
                    </div>
                </div>
                <flux:separator vertical class="my-1 hidden md:block" />
                <flux:separator class="md:hidden" />
                <div class="flex gap-2.5 md:justify-center min-w-0">
                    <flux:icon.users variant="outline" class="size-5 shrink-0 text-(--color-accent)" />
                    <div class="min-w-0">
                        <flux:heading>{{ __('Primary Guardian') }}</flux:heading>
                        <flux:text class="truncate">{{ $primaryGuardian?->name ?? '—' }}</flux:text>
                    </div>
                </div>
                <flux:separator vertical class="my-1 hidden md:block" />
                <flux:separator class="md:hidden" />
                <div class="flex gap-2.5 md:justify-center">
                    <flux:icon.phone variant="outline" class="size-5 shrink-0 text-(--color-accent)" />
                    <div>
                        <flux:heading>{{ __('Mobile') }}</flux:heading>
                        <flux:text>
                            @if ($primaryGuardian?->mobile !== null)
                                <flux:link :href="'tel:' . $primaryGuardian->mobile" variant="subtle" class="whitespace-nowrap">
                                    {{ $primaryGuardian->mobile }}
                                </flux:link>
                            @else
                                —
                            @endif
                        </flux:text>
                    </div>
                </div>
            </div>

            @if ($this->canManage)
                <div class="absolute top-5 right-5">
                    <flux:button
                        size="sm"
                        icon="pencil-square"
                        :href="route('students.edit', ['school' => $this->school->id, 'student' => $student->id])"
                        wire:navigate
                        variant="primary"
                        :aria-label="__('Edit student :name', ['name' => $student->name])"
                        data-test="edit-student-profile-button"
                    />
                </div>
            @endif
        </div>
    </flux:card>

    <div class="page-tabs" x-data="edutechDragScroll">
        <flux:navbar scrollable aria-label="{{ __('Student profile sections') }}">
            @foreach ($this->tabs as $tabOption)
                <flux:navbar.item
                    wire:key="student-tab-{{ $tabOption->value }}"
                    :icon="$tabOption->icon()"
                    :current="$activeTab === $tabOption->value"
                    :aria-current="$activeTab === $tabOption->value ? 'page' : null"
                    wire:click="setTab({{ \Illuminate\Support\Js::from($tabOption->value) }})"
                    wire:loading.attr="disabled"
                    wire:target="setTab"
                    data-test="tab-{{ $tabOption->value }}"
                >
                    {{ $tabOption->label() }}
                </flux:navbar.item>
            @endforeach
        </flux:navbar>
    </div>

    <div wire:loading.class="opacity-60 transition-opacity" wire:target="setTab">
        @if ($activeTab === \App\Enums\StudentTab::Overview->value)
            <livewire:students.show.overview
                :student="$student"
                :key="'student-tab-panel-overview-'.$student->versionToken()"
            />
        @elseif ($activeTab === \App\Enums\StudentTab::Guardians->value)
            <livewire:students.show.guardians
                :student="$student"
                :key="'student-tab-panel-guardians-'.$student->id"
            />
        @elseif ($activeTab === \App\Enums\StudentTab::History->value)
            <livewire:students.show.history
                :student="$student"
                :key="'student-tab-panel-history-'.$student->id"
            />
        @elseif ($activeTab === \App\Enums\StudentTab::Fees->value && $this->canViewFees)
            <livewire:students.show.fees
                :student="$student"
                :key="'student-tab-panel-fees-'.$student->id"
            />
        @endif
    </div>
</div>
