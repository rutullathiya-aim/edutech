@php
    $orderedEnrollments = $this->student->enrollments
        ->sortByDesc(static fn (\App\Models\Enrollment $row): string => $row->recencySortKey());
@endphp

<flux:card data-test="history-tab-content">
    @if ($orderedEnrollments->isEmpty())
        <flux:text>{{ __('No enrollment history recorded yet.') }}</flux:text>
    @else
        <flux:table>
            <flux:table.columns>
                <flux:table.column>{{ __('Academic year') }}</flux:table.column>
                <flux:table.column>{{ __('Class – Section') }}</flux:table.column>
                <flux:table.column>{{ __('Roll') }}</flux:table.column>
                <flux:table.column>{{ __('Status') }}</flux:table.column>
                <flux:table.column>{{ __('Enrolled on') }}</flux:table.column>
                <flux:table.column>{{ __('Left on') }}</flux:table.column>
            </flux:table.columns>

            <flux:table.rows>
                @foreach ($orderedEnrollments as $enrollment)
                    <flux:table.row :key="$enrollment->id" data-test="enrollment-history-row-{{ $enrollment->id }}">
                        <flux:table.cell variant="strong">
                            <div class="flex flex-wrap items-center gap-2">
                                <span>{{ $enrollment->academicYear->name }}</span>
                                @if ($enrollment->academicYear->is_current)
                                    <flux:badge color="green" size="sm" class="flex gap-1"><span aria-hidden="true">&#9679;</span> {{ __('Current') }}</flux:badge>
                                @endif
                            </div>
                        </flux:table.cell>
                        <flux:table.cell>{{ $enrollment->section->schoolClass->name }} - {{ $enrollment->section->name }}</flux:table.cell>
                        <flux:table.cell>{{ $enrollment->roll_number ?? '—' }}</flux:table.cell>
                        <flux:table.cell>
                            <flux:badge size="sm" :color="$enrollment->status->badgeColor()" class="flex gap-1">
                                <span aria-hidden="true">&#9679;</span> {{ $enrollment->status->label() }}
                            </flux:badge>
                        </flux:table.cell>
                        <flux:table.cell>
                            <flux:text class="inline-flex items-center gap-1.5">
                                <flux:icon.calendar-days variant="mini" class="size-4 shrink-0 text-(--color-accent)" />
                                {{ \App\Support\IndianDate::format($enrollment->enrolled_on) }}
                            </flux:text>
                        </flux:table.cell>
                        <flux:table.cell>
                            @if ($enrollment->left_on !== null)
                                <flux:text class="inline-flex items-center gap-1.5">
                                    <flux:icon.calendar-days variant="mini" class="size-4 shrink-0 text-(--color-accent)" />
                                    {{ \App\Support\IndianDate::format($enrollment->left_on) }}
                                </flux:text>
                            @else
                                <flux:text>—</flux:text>
                            @endif
                        </flux:table.cell>
                    </flux:table.row>
                @endforeach
            </flux:table.rows>
        </flux:table>
    @endif
</flux:card>
