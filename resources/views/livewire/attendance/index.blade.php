<div class="flex flex-col gap-5">
    <x-dashboard.school-header
        :school="$this->school"
        :academic-year="$this->currentAcademicYear"
        :title="__('Attendance')"
        :text="__('Take daily attendance and review monthly attendance.')"
    />

    <div class="page-tabs" x-data="edutechDragScroll">
        <flux:navbar scrollable aria-label="{{ __('Attendance sections') }}">
            @foreach (\App\Enums\AttendanceTab::cases() as $tabOption)
                <flux:navbar.item
                    wire:key="attendance-tab-{{ $tabOption->value }}"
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
        @if ($activeTab === \App\Enums\AttendanceTab::DailyAttendance->value)
            <livewire:attendance.daily-attendance :key="'attendance-tab-panel-daily-attendance'" />
        @elseif ($activeTab === \App\Enums\AttendanceTab::MonthlyAttendance->value)
            <livewire:attendance.monthly-attendance :key="'attendance-tab-panel-monthly-attendance'" />
        @endif
    </div>
</div>
