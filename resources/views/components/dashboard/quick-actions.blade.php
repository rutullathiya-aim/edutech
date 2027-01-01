{{-- Shortcut buttons for the welcome panel, each shown only when the signed-in user may use it. Renders nothing when none apply. --}}
@props([
    'school',
])

@php
    $user = auth()->user();

    $actions = collect([
        [
            'key' => 'add-student',
            'label' => __('Add student'),
            'icon' => 'user-plus',
            'href' => route('students.create', ['school' => $school->id]),
            'allowed' => $user?->can('create', \App\Models\Student::class) ?? false,
        ],
        [
            'key' => 'attendance',
            'label' => __('Take attendance'),
            'icon' => 'clipboard-document-check',
            'href' => route('attendance.index', ['school' => $school->id]),
            'allowed' => $user?->can('viewAny', \App\Models\AttendanceSession::class) ?? false,
        ],
        [
            'key' => 'collect-fees',
            'label' => __('Collect fees'),
            'icon' => 'banknotes',
            'href' => route('fees.collect', ['school' => $school->id]),
            'allowed' => $user?->can('create', \App\Models\FeeReceipt::class) ?? false,
        ],
        [
            'key' => 'exams',
            'label' => __('Exams'),
            'icon' => 'document-text',
            'href' => route('exams.index', ['school' => $school->id]),
            'allowed' => $user?->can('viewAny', \App\Models\Exam::class) ?? false,
        ],
    ])->filter(fn (array $action): bool => $action['allowed'])->values();
@endphp

@foreach ($actions as $action)
    <flux:button
        :href="$action['href']"
        wire:navigate
        size="sm"
        :variant="$loop->first ? 'primary' : 'outline'"
        :icon="$action['icon']"
        wire:key="dashboard-action-{{ $action['key'] }}"
        data-test="dashboard-action-{{ $action['key'] }}"
    >
        {{ $action['label'] }}
    </flux:button>
@endforeach
