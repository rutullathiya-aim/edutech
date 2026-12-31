<div class="flex flex-col gap-5">
    <x-dashboard.school-header
        :school="$this->school"
        :academic-year="$this->currentAcademicYear"
        :title="__('Attendance')"
        :text="__('Take daily registers, follow up on absentees, and review monthly attendance.')"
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
</div>
