{{-- Who took a register and who last edited it. Times on another day than today also show the date. --}}
{{-- Stacked puts "by name" on its own line and links names that have a staff profile in profileMembershipIds. --}}
@props([
    'session',
    'today',
    'stacked' => false,
    'profileMembershipIds' => [],
])

@php
    $formatStamp = static fn (\Carbon\CarbonInterface $stamp): string => $stamp->toDateString() === $today
        ? $stamp->format('g:i A')
        : $stamp->format('j M Y, g:i A');

    $wasEdited = $session->version > 1 && $session->updated_at !== null;
@endphp

@if ($stacked)
    @php
        $entries = [['label' => __('Marked :time', ['time' => $formatStamp($session->taken_at)]), 'user' => $session->takenBy, 'key' => 'taken']];

        if ($wasEdited) {
            $entries[] = ['label' => __('Edited :time', ['time' => $formatStamp($session->updated_at)]), 'user' => $session->updatedBy, 'key' => 'edited'];
        }
    @endphp

    <div {{ $attributes->class('flex flex-col gap-1') }}>
        @foreach ($entries as $entry)
            @php
                $membershipId = $profileMembershipIds[$entry['user']->id] ?? null;
            @endphp
            <div class="flex flex-col">
                <span>{{ $entry['label'] }}</span>
                <span class="text-zinc-500 dark:text-zinc-400">
                    {{ __('by') }}
                    @if ($membershipId !== null)
                        <flux:link
                            :href="route('staff.show', ['school' => \App\Tenant\CurrentSchool::idOrFail(), 'membership' => $membershipId])"
                            wire:navigate
                            variant="subtle"
                            class="font-medium"
                            data-test="marked-by-{{ $entry['key'] }}-link"
                        >{{ $entry['user']->name }}</flux:link>
                    @else
                        <span class="font-medium text-zinc-700 dark:text-zinc-300">{{ $entry['user']->name }}</span>
                    @endif
                </span>
            </div>
        @endforeach
    </div>
@else
    @php
        $markedLine = __('Marked :time by :name', [
            'time' => $formatStamp($session->taken_at),
            'name' => $session->takenBy->name,
        ]);

        $editedLine = $wasEdited
            ? __('edited :time by :name', [
                'time' => $formatStamp($session->updated_at),
                'name' => $session->updatedBy->name,
            ])
            : null;

        $summaryLine = $editedLine !== null ? $markedLine.' · '.$editedLine : $markedLine;
    @endphp

    <span {{ $attributes }}>{{ $summaryLine }}</span>
@endif
