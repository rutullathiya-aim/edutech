<div class="flex w-full flex-1 flex-col gap-6">
    @php
        $student = $this->student;
        $currentEnrollment = $this->currentEnrollment;
        $primaryGuardian = $this->primaryGuardian;
    @endphp

    <flux:card>
        <div class="grid grid-cols-[auto_minmax(0,1fr)] gap-y-5 xl:gap-y-1 gap-x-3">
            <flux:avatar
                size="xl"
                :name="$student->name"
                :initials="$student->initials()"
                color="auto"
                class="size-14 lg:size-16 xl:size-20 shrink-0 xl:row-span-2"
                data-test="student-avatar-image"
            />

            <div class="min-w-0 space-y-1 {{ $this->canManage ? 'pe-24 sm:pe-32' : 'pe-20 sm:pe-28' }}">
                <div class="flex flex-wrap items-center gap-x-2 gap-y-1">
                    <flux:heading class="truncate !text-lg lg:!text-xl xl:!text-2xl">{{ $student->name }}</flux:heading>

                    <flux:badge :color="$student->status->badgeColor()" size="sm" data-test="student-status-badge">
                        &#9679; {{ $student->status->label() }}
                    </flux:badge>
                </div>

                <flux:text class="font-mono xl:hidden">
                    {{ __('Admission No:') }} {{ $student->admission_no }}
                </flux:text>
            </div>

            <div class="col-span-2 flex flex-wrap md:flex-nowrap flex-col md:flex-row gap-3 md:gap-10 xl:gap-14 xl:col-span-1">
                <flux:text class="hidden font-mono xl:block" data-test="student-admission-no">
                    {{ __('Admission No:') }} {{ $student->admission_no }}
                </flux:text>
                <flux:separator vertical class="my-1 hidden xl:block" />

                <div class="flex gap-2.5">
                    <flux:icon.academic-cap variant="outline" class="size-5 shrink-0 text-[var(--color-accent)]" />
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

                <div class="flex gap-2.5">
                    <flux:icon.users variant="outline" class="size-5 shrink-0 text-[var(--color-accent)]" />
                    <div class="min-w-0">
                        <flux:heading>{{ __('Primary guardian') }}</flux:heading>
                        <flux:text class="truncate">{{ $primaryGuardian?->name ?? '—' }}</flux:text>
                    </div>
                </div>

                <flux:separator vertical class="my-1 hidden md:block" />
                <flux:separator class="md:hidden" />

                <div class="flex gap-2.5">
                    <flux:icon.phone variant="outline" class="size-5 shrink-0 text-[var(--color-accent)]" />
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

            <div class="absolute top-5 right-5 flex items-center gap-2">
                <flux:button
                    size="sm"
                    variant="ghost"
                    icon="arrow-left"
                    :href="route('students.index', ['school' => $this->school->id])"
                    wire:navigate
                >
                    <span class="hidden sm:inline">{{ __('Back') }}</span>
                </flux:button>

                @if ($this->canManage)
                    <flux:button
                        size="sm"
                        icon="pencil-square"
                        :href="route('students.edit', ['school' => $this->school->id, 'student' => $student->id])"
                        wire:navigate
                        :aria-label="__('Edit student :name', ['name' => $student->name])"
                        data-test="edit-student-profile-button"
                    />
                @endif
            </div>
        </div>
    </flux:card>

    <div class="border-b border-zinc-200 dark:border-zinc-700">
        <flux:navbar scrollable aria-label="{{ __('Student profile sections') }}" class="page-tabs py-0!">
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

    @if ($activeTab === \App\Enums\StudentTab::Profile->value)
        <livewire:students.show.profile
            :student="$student"
            :key="'student-tab-panel-profile-'.$student->versionToken()"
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
