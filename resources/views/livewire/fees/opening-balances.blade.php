<div class="flex flex-col gap-5">
    <x-dashboard.school-header
        :school="$this->school"
        :academic-year="$this->currentAcademicYear"
        :title="__('Opening balances')"
        :text="__('Enter the dues students brought from before the school used this system, such as unpaid fees of earlier years. Each amount is billed under the chosen fee head, due on the first day of the academic year.')"
    />

    @if ($this->academicYears->isEmpty())
        <flux:card class="py-10 text-center">
            <flux:heading>{{ __('No academic years configured') }}</flux:heading>
            <flux:text class="mt-1">{{ __('Create an academic year and its sections before entering opening balances.') }}</flux:text>
        </flux:card>
    @else
        <flux:card>
            <div class="flex flex-col md:flex-row md:items-center gap-3 flex-wrap">
                <div class="w-full md:w-48">
                    <flux:select wire:model.live="academic_year_id" :aria-label="__('Academic year')" data-test="opening-balances-year-select">
                        @foreach ($this->academicYears as $yearOption)
                            <flux:select.option :value="$yearOption->id" wire:key="opening-balances-year-{{ $yearOption->id }}">
                                {{ $yearOption->name }}@if ($yearOption->is_current) ({{ __('Current') }})@elseif ($yearOption->isClosed()) ({{ __('Closed') }})@endif
                            </flux:select.option>
                        @endforeach
                    </flux:select>
                </div>

                <div class="w-full md:w-48">
                    <flux:select wire:model.live="sectionId" :aria-label="__('Section')" :disabled="$this->sections->isEmpty()" data-test="opening-balances-section-select">
                        @foreach ($this->sections as $sectionOption)
                            <flux:select.option :value="$sectionOption->id" wire:key="opening-balances-section-{{ $sectionOption->id }}">
                                {{ $sectionOption->schoolClass->name }} - {{ $sectionOption->name }}
                            </flux:select.option>
                        @endforeach
                    </flux:select>
                </div>

                <div class="w-full md:w-56">
                    <flux:select wire:model.live="feeHeadId" :aria-label="__('Fee head')" :disabled="$this->feeHeads->isEmpty()" data-test="opening-balances-head-select">
                        @foreach ($this->feeHeads as $headOption)
                            <flux:select.option :value="$headOption->id" wire:key="opening-balances-head-{{ $headOption->id }}">
                                {{ $headOption->name }} ({{ $headOption->code }})
                            </flux:select.option>
                        @endforeach
                    </flux:select>
                </div>

                <div class="w-full md:w-auto md:ml-auto">
                    <flux:button
                        icon="arrow-left"
                        class="w-full md:w-auto"
                        :href="route('fees.collect', ['school' => $this->school->id])"
                        wire:navigate
                        data-test="opening-balances-back-link"
                    >
                        {{ __('Collect fees') }}
                    </flux:button>
                </div>
            </div>

            <flux:text class="mt-3 text-sm">
                {{ __('Tip: create a fee head such as "Previous dues" for old balances. Enter tuition dues under a tuition fee head if they should count in the tuition fee certificate.') }}
            </flux:text>

            @if ($this->isSelectedYearClosed)
                <flux:callout
                    class="mt-5"
                    variant="warning"
                    icon="lock-closed"
                    :heading="__('Closed academic year')"
                    :text="__('Opening balances in a closed academic year are read-only.')"
                    data-test="opening-balances-closed-year-notice"
                />
            @endif

            @if ($this->feeHeads->isEmpty())
                <flux:callout
                    class="mt-5"
                    variant="warning"
                    icon="exclamation-triangle"
                    :heading="__('No active fee heads')"
                    :text="__('Ask an administrator to add a fee head in Fee setup first.')"
                    data-test="opening-balances-no-heads-notice"
                />
            @elseif ($this->sections->isEmpty())
                <flux:callout
                    class="mt-5"
                    variant="info"
                    icon="information-circle"
                    :heading="__('No sections in this academic year')"
                    :text="__('Add sections and admit students before entering opening balances.')"
                    data-test="opening-balances-no-sections-notice"
                />
            @elseif ($this->students->isEmpty())
                <flux:callout
                    class="mt-5"
                    variant="info"
                    icon="information-circle"
                    :heading="__('No students in this section')"
                    data-test="opening-balances-no-students-notice"
                />
            @else
                <form wire:submit="save" novalidate class="mt-5 space-y-4">
                    <flux:table>
                        <flux:table.columns>
                            <flux:table.column>{{ __('Roll no.') }}</flux:table.column>
                            <flux:table.column>{{ __('Student') }}</flux:table.column>
                            <flux:table.column align="end">{{ __('Paid so far') }}</flux:table.column>
                            <flux:table.column align="end">{{ __('Opening balance (₹)') }}</flux:table.column>
                        </flux:table.columns>

                        <flux:table.rows>
                            @foreach ($this->studentsPage as $enrollment)
                                @php($openingCharge = $this->openingCharges->get($enrollment->id))
                                <flux:table.row :key="'opening-balance-'.$enrollment->id" data-test="opening-balance-row-{{ $enrollment->id }}">
                                    <flux:table.cell>{{ $enrollment->roll_number ?? '—' }}</flux:table.cell>
                                    <flux:table.cell variant="strong">
                                        <div class="flex flex-wrap items-center gap-2">
                                            <flux:avatar size="sm" :src="$enrollment->student->photoUrl()" :name="$enrollment->student->name" :initials="$enrollment->student->initials()" color="auto" />
                                            <span>{{ $enrollment->student->name }}</span>
                                            <flux:badge size="sm" color="zinc" class="font-mono">{{ $enrollment->student->admission_no }}</flux:badge>
                                            @if ($enrollment->status === \App\Enums\EnrollmentStatus::Left)
                                                <flux:badge size="sm" color="amber">{{ __('Left') }}</flux:badge>
                                            @endif
                                        </div>
                                    </flux:table.cell>
                                    <flux:table.cell align="end">
                                        {{ $openingCharge !== null && $openingCharge->paid_paise > 0 ? \App\Support\Money::format($openingCharge->paid_paise) : '—' }}
                                    </flux:table.cell>
                                    <flux:table.cell align="end">
                                        <div class="ms-auto w-40">
                                            <flux:input
                                                type="text"
                                                inputmode="decimal"
                                                wire:model="amounts.{{ $enrollment->id }}"
                                                :disabled="$this->isSelectedYearClosed"
                                                :aria-label="__('Opening balance of :student', ['student' => $enrollment->student->name])"
                                                class="text-right"
                                                data-test="opening-balance-input-{{ $enrollment->id }}"
                                            />
                                            <flux:error name="amounts.{{ $enrollment->id }}" />
                                        </div>
                                    </flux:table.cell>
                                </flux:table.row>
                            @endforeach
                        </flux:table.rows>
                    </flux:table>

                    <x-table.pagination :paginator="$this->studentsPage" per-page-model="perPage" />

                    <div class="flex flex-wrap items-center justify-between gap-4">
                        <flux:text class="text-sm" data-test="opening-balances-saved-total">
                            {{ __('Saved for this section under :head: :amount', [
                                'head' => $this->selectedFeeHead?->name ?? '—',
                                'amount' => \App\Support\Money::format($this->openingCharges->sum('amount_paise')),
                            ]) }}
                        </flux:text>

                        @if (! $this->isSelectedYearClosed)
                            <div class="flex flex-wrap items-center gap-3">
                                @if ($this->studentsPage->hasPages())
                                    <flux:text class="text-sm" data-test="opening-balances-all-pages-note">{{ __('Saving covers every page of this section.') }}</flux:text>
                                @endif
                                <flux:button type="submit" variant="primary" :loading="true" data-test="save-opening-balances-button">
                                    {{ __('Save opening balances') }}
                                </flux:button>
                            </div>
                        @endif
                    </div>
                </form>
            @endif
        </flux:card>
    @endif
</div>
