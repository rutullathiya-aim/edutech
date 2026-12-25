<div class="flex flex-col gap-5">
    @php
        $todaySummary = $this->todaySummary;
        $expectedRegisters = $this->expectedRegisters;
        $isDayOff = $this->todayContext['non_working_label'] !== null && $todaySummary['marked_sections'] === 0;
    @endphp

    <x-dashboard.school-header
        :school="$this->school"
        :academic-year="$this->currentAcademicYear"
        :title="__('Attendance')"
        :text="__('Take daily registers, follow up on absentees, and review monthly attendance.')"
    />

    <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-4" data-test="attendance-stats">
        <x-dashboard.stat-card
            :label="__('Attendance today')"
            :value="$todaySummary['percentage'] !== null ? number_format($todaySummary['percentage'], 1).'%' : '—'"
            icon="user-check"
            tone="emerald"
            data-test="stat-attendance-today"
        />

        <x-dashboard.stat-card
            :label="__('Registers marked today')"
            :value="$isDayOff ? __('Day off') : number_format($todaySummary['marked_sections']).' / '.number_format($expectedRegisters)"
            icon="clipboard-document-check"
            tone="violet"
            data-test="stat-registers-marked"
        />

        <x-dashboard.stat-card
            :label="__('Absent today')"
            :value="number_format($todaySummary['absent'])"
            icon="user-x"
            tone="amber"
            data-test="stat-absent-today"
        />

        <x-dashboard.stat-card
            :label="__('On leave today')"
            :value="number_format($todaySummary['leave'])"
            icon="calendar-off"
            tone="sky"
            data-test="stat-leave-today"
        />
    </div>

    <div class="page-tabs">
        <flux:navbar scrollable aria-label="{{ __('Attendance sections') }}">
            @foreach (\App\Enums\AttendanceTab::cases() as $tabOption)
                <flux:navbar.item
                    wire:key="attendance-tab-{{ $tabOption->value }}"
                    :icon="$tabOption->icon()"
                    :current="$activeTab === $tabOption->value"
                    :aria-current="$activeTab === $tabOption->value ? 'page' : null"
                    wire:click="setTab('{{ $tabOption->value }}')"
                    wire:loading.attr="disabled"
                    wire:target="setTab"
                    data-test="tab-{{ $tabOption->value }}"
                >
                    {{ $tabOption->label() }}
                </flux:navbar.item>
            @endforeach
        </flux:navbar>
    </div>

    @if ($activeTab === \App\Enums\AttendanceTab::Daily->value)
        <livewire:attendance.daily :key="'attendance-tab-panel-daily'" />
    @elseif ($activeTab === \App\Enums\AttendanceTab::Absentees->value)
        <livewire:attendance.absentees :key="'attendance-tab-panel-absentees'" />
    @elseif ($activeTab === \App\Enums\AttendanceTab::Register->value)
        <livewire:attendance.register :key="'attendance-tab-panel-register'" />
    @elseif ($activeTab === \App\Enums\AttendanceTab::Reports->value)
        <livewire:attendance.reports :key="'attendance-tab-panel-reports'" />
    @endif
</div>
