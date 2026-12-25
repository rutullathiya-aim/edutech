{{-- Who took a register and who last edited it. Times on another day than today also show the date. --}}
@props([
    'session',
    'today',
])

@php
    $formatStamp = static fn (\Carbon\CarbonInterface $stamp): string => $stamp->toDateString() === $today
        ? $stamp->format('g:i A')
        : $stamp->format('j M Y, g:i A');

    $markedLine = __('Marked :time by :name', [
        'time' => $formatStamp($session->taken_at),
        'name' => $session->takenBy->name,
    ]);

    $editedLine = $session->version > 1 && $session->updated_at !== null
        ? __('edited :time by :name', [
            'time' => $formatStamp($session->updated_at),
            'name' => $session->updatedBy->name,
        ])
        : null;

    $summaryLine = $editedLine !== null ? $markedLine.' · '.$editedLine : $markedLine;
@endphp

<span {{ $attributes }}>{{ $summaryLine }}</span>
