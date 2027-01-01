<div class="flex flex-col gap-5">
    @php
        $schoolId = $this->school->id;
        $canCollectFees = $this->canCollectFees;
        $defaulters = $this->defaultersReport;
    @endphp

    <flux:heading class="text-xl">{{ __('Defaulters') }}</flux:heading>

    <flux:card class="space-y-4" data-test="defaulters-filters">
        <div class="flex flex-wrap items-end justify-between gap-4">
            <div class="grid flex-1 gap-4 sm:grid-cols-2 lg:grid-cols-5">
                <flux:select wire:model.live="defaultersYearId" :label="__('Academic year')" data-test="defaulters-year-select">
                    @foreach ($this->academicYears as $yearOption)
                        <flux:select.option :value="$yearOption->id" wire:key="defaulters-year-{{ $yearOption->id }}">{{ $yearOption->name }}</flux:select.option>
                    @endforeach
                </flux:select>

                <div>
                    <x-date-picker wire:model.live="defaultersAsOfDate" :label="__('As of date')" :invalid="isset($defaulters['errors']['defaultersAsOfDate'])" data-test="defaulters-as-of-input" />
                    <flux:error :message="$defaulters['errors']['defaultersAsOfDate'] ?? null" data-test="defaulters-as-of-error" />
                </div>

                <flux:select wire:model.live="defaultersClassId" :label="__('Class')" data-test="defaulters-class-select">
                    <flux:select.option value="">{{ __('All classes') }}</flux:select.option>
                    @foreach ($this->classes as $classOption)
                        <flux:select.option :value="$classOption->id" wire:key="defaulters-class-{{ $classOption->id }}">{{ $classOption->name }}</flux:select.option>
                    @endforeach
                </flux:select>

                <div>
                    <flux:select wire:model.live="defaultersSectionId" :label="__('Section')" data-test="defaulters-section-select">
                        <flux:select.option value="">{{ __('All sections') }}</flux:select.option>
                        @foreach ($this->defaultersSections as $sectionOption)
                            <flux:select.option :value="$sectionOption->id" wire:key="defaulters-section-{{ $sectionOption->id }}">{{ $sectionOption->schoolClass->name }} - {{ $sectionOption->name }}</flux:select.option>
                        @endforeach
                    </flux:select>
                    <flux:error :message="$defaulters['errors']['defaultersSectionId'] ?? null" />
                </div>

                <div>
                    <flux:select wire:model.live="defaultersInstallmentId" :label="__('Instalment')" data-test="defaulters-installment-select">
                        <flux:select.option value="">{{ __('All due instalments') }}</flux:select.option>
                        @foreach ($this->defaultersInstallments as $instOption)
                            <flux:select.option :value="$instOption->id" wire:key="defaulters-installment-{{ $instOption->id }}">{{ $instOption->name }}</flux:select.option>
                        @endforeach
                    </flux:select>
                    <flux:error :message="$defaulters['errors']['defaultersInstallmentId'] ?? null" />
                </div>
            </div>

            <flux:button
                variant="outline"
                icon="arrow-down-tray"
                wire:click="exportDefaulters"
                wire:loading.attr="disabled"
                wire:target="exportDefaulters"
                data-test="export-defaulters-button"
            >
                {{ __('Export Excel (.xlsx)') }}
            </flux:button>
        </div>
    </flux:card>

    <div class="grid gap-5 sm:grid-cols-2" data-test="defaulters-kpis">
        <x-dashboard.stat-card
            :label="__('Students with balance due')"
            :value="number_format($defaulters['defaulters_count'])"
            icon="users"
            tone="violet"
            data-test="defaulters-count"
        >
            {{ __('Due by :date, still unpaid', ['date' => $defaulters['as_of_date'] !== '' ? \App\Support\IndianDate::format($defaulters['as_of_date']) : '—']) }}
        </x-dashboard.stat-card>

        <x-dashboard.stat-card
            :label="__('Total overdue outstanding')"
            :value="\App\Support\Money::format($defaulters['total_outstanding_paise'])"
            icon="exclamation-triangle"
            tone="amber"
            data-test="defaulters-total-outstanding"
        >
            <span>{{ __('Due by :date, still unpaid', ['date' => $defaulters['as_of_date'] !== '' ? \App\Support\IndianDate::format($defaulters['as_of_date']) : '—']) }}</span>
            @if (($defaulters['total_previous_years_paise'] ?? 0) > 0)
                <span class="text-amber-700 dark:text-amber-400" data-test="defaulters-previous-years-total">
                    {{ __('Includes :amount from previous academic years', ['amount' => \App\Support\Money::format($defaulters['total_previous_years_paise'])]) }}
                </span>
            @endif
        </x-dashboard.stat-card>
    </div>

    <flux:card class="space-y-3" data-test="defaulters-table">
        <div class="flex flex-wrap items-center justify-between gap-2">
            <flux:heading size="lg">{{ __('Defaulters list') }}</flux:heading>
            <flux:text class="text-xs text-zinc-500">
                {{ __('Due by :date, still unpaid', ['date' => $defaulters['as_of_date'] !== '' ? \App\Support\IndianDate::format($defaulters['as_of_date']) : '—']) }}
            </flux:text>
        </div>

        @if ($defaulters['rows'] === [])
            <flux:text>{{ __('No unpaid dues found as of the selected date and filters.') }}</flux:text>
        @else
            <flux:table>
                <flux:table.columns>
                    <flux:table.column>{{ __('Student') }}</flux:table.column>
                    <flux:table.column>{{ __('Class') }}</flux:table.column>
                    <flux:table.column>{{ __('Guardian') }}</flux:table.column>
                    @if ($defaulters['can_view_guardian_phone'])
                        <flux:table.column>{{ __('Phone') }}</flux:table.column>
                    @endif
                    <flux:table.column>{{ __('Due items') }}</flux:table.column>
                    <flux:table.column>{{ __('Earliest due') }}</flux:table.column>
                    <flux:table.column align="end">{{ __('Outstanding') }}</flux:table.column>
                    @if ($canCollectFees)
                        <flux:table.column align="end">{{ __('Action') }}</flux:table.column>
                    @endif
                </flux:table.columns>
                <flux:table.rows>
                    @foreach ($defaulters['rows'] as $row)
                        <flux:table.row :key="'defaulter-'.$row['enrollment_id']" data-test="defaulter-row-{{ $row['enrollment_id'] }}">
                            <flux:table.cell variant="strong">
                                <div class="flex items-center gap-2">
                                    <flux:avatar size="sm" :src="\App\Models\Student::photoUrlFor($row['photo_path'])" :name="$row['student_name']" :initials="\App\Models\Student::initialsFor($row['student_name'])" color="auto" />
                                    <div>
                                        <div>
                                            <a href="{{ route('students.show', ['school' => $schoolId, 'student' => $row['student_id'], 'tab' => 'fees']) }}" class="hover:underline" wire:navigate>
                                                {{ $row['student_name'] }}
                                            </a>
                                        </div>
                                        <div class="text-xs font-mono text-zinc-500">{{ $row['admission_no'] }}</div>
                                    </div>
                                </div>
                            </flux:table.cell>
                            <flux:table.cell>{{ $row['class_name'] }} - {{ $row['section_name'] }}</flux:table.cell>
                            <flux:table.cell>{{ $row['guardian_name'] ?? '—' }}</flux:table.cell>
                            @if ($defaulters['can_view_guardian_phone'])
                                <flux:table.cell class="font-mono text-xs">
                                    @if ($row['guardian_mobile'] !== null)
                                        <span class="inline-flex items-center gap-1.5 whitespace-nowrap">
                                            <flux:icon.phone variant="mini" class="size-4 shrink-0 text-(--color-accent)" />
                                            {{ $row['guardian_mobile'] }}
                                        </span>
                                    @else
                                        <flux:text>—</flux:text>
                                    @endif
                                </flux:table.cell>
                            @endif
                            <flux:table.cell>{{ $row['due_items_label'] }}</flux:table.cell>
                            <flux:table.cell>
                                <flux:text class="inline-flex items-center gap-1.5">
                                    <flux:icon.calendar-days variant="mini" class="size-4 shrink-0 text-(--color-accent)" />
                                    {{ \App\Support\IndianDate::format($row['earliest_due_date']) }}
                                </flux:text>
                                @if ($row['days_overdue'] > 0)
                                    <div class="text-xs text-rose-600 dark:text-rose-400">{{ __(':days days overdue', ['days' => $row['days_overdue']]) }}</div>
                                @endif
                            </flux:table.cell>
                            <flux:table.cell align="end" class="font-semibold">
                                <div>{{ \App\Support\Money::format($row['outstanding_paise']) }}</div>
                                @if ($row['previous_years_paise'] > 0)
                                    <div class="text-xs font-normal text-amber-700 dark:text-amber-400" data-test="defaulter-previous-years-{{ $row['enrollment_id'] }}">
                                        {{ __(':amount from previous years', ['amount' => \App\Support\Money::format($row['previous_years_paise'])]) }}
                                    </div>
                                @endif
                            </flux:table.cell>
                            @if ($canCollectFees)
                                <flux:table.cell align="end">
                                    <flux:button
                                        size="sm"
                                        variant="ghost"
                                        :href="route('fees.collect', ['school' => $schoolId, 'enrollment' => $row['enrollment_id']])"
                                        wire:navigate
                                    >
                                        {{ __('Collect') }}
                                    </flux:button>
                                </flux:table.cell>
                            @endif
                        </flux:table.row>
                    @endforeach
                </flux:table.rows>
            </flux:table>

            @if ($defaulters['paginator'] !== null)
                <x-table.pagination :paginator="$defaulters['paginator']" per-page-model="defaultersPerPage" class="mt-4" />
            @endif
        @endif
    </flux:card>
</div>
