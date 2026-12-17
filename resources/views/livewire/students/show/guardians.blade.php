@php
    $student = $this->student;
@endphp

<div class="space-y-4" data-test="guardians-tab-content">
    @forelse ($student->studentGuardians as $link)
        @php
            $guardian = $link->guardian;
            $siblings = $guardian->studentGuardians->filter(static fn ($otherLink): bool => $otherLink->student_id !== $student->id);
        @endphp
        <flux:card class="space-y-2.5" wire:key="profile-guardian-{{ $link->id }}">
            <div class="flex flex-wrap items-center justify-between gap-2">
                <div class="flex flex-wrap items-center gap-2.5">
                    <flux:avatar size="sm" :name="$guardian->name" color="auto" />
                    <flux:heading size="lg">{{ $guardian->name }}</flux:heading>
                    <flux:badge color="zinc" size="sm">&#9679; {{ $link->relationship->label() }}</flux:badge>
                    @if ($link->isPrimary())
                        <flux:badge color="green" size="sm">&#9679; {{ __('Primary contact') }}</flux:badge>
                    @endif
                </div>

                @if ($guardian->mobile !== null)
                    <div class="flex items-center gap-1.5">
                        <flux:icon.phone variant="mini" class="size-4 shrink-0 text-[var(--color-accent)]" />
                        <flux:link :href="'tel:' . $guardian->mobile" variant="subtle" class="font-mono text-sm whitespace-nowrap">
                            {{ $guardian->mobile }}
                        </flux:link>
                    </div>
                @endif
            </div>

            <flux:separator />

            <dl class="grid grid-cols-1 gap-y-3 sm:grid-cols-[10.5rem_1fr] sm:gap-x-4">
                <dt><flux:text>{{ __('Email') }}</flux:text></dt>
                <dd class="flex items-center gap-2">
                    <flux:icon.envelope variant="outline" class="size-4 shrink-0 text-[var(--color-accent)]" />
                    <flux:heading class="min-w-0 break-all">{{ $guardian->email ?? '—' }}</flux:heading>
                </dd>

                <dt><flux:text>{{ __('Occupation') }}</flux:text></dt>
                <dd class="flex items-center gap-2">
                    <flux:icon.briefcase variant="outline" class="size-4 shrink-0 text-[var(--color-accent)]" />
                    <flux:heading>{{ $guardian->occupation ?? '—' }}</flux:heading>
                </dd>
            </dl>

            @if ($siblings->isNotEmpty())
                <div class="border-t border-zinc-200 pt-3 dark:border-zinc-700" data-test="guardian-siblings-{{ $guardian->id }}">
                    <div class="mb-1.5 text-xs font-semibold uppercase tracking-wide text-zinc-500 dark:text-zinc-400">
                        {{ __('Siblings sharing this guardian') }}
                    </div>
                    <ul class="space-y-1 text-sm">
                        @foreach ($siblings as $siblingLink)
                            @php
                                $sibling = $siblingLink->student;
                                $siblingEnrollment = $sibling->enrollments
                                    ->sortByDesc(static fn ($row): string => ($row->academicYear->is_current ? '1' : '0').$row->academicYear->starts_on->format('Y-m-d'))
                                    ->first();
                            @endphp
                            <li wire:key="guardian-sibling-{{ $guardian->id }}-{{ $sibling->id }}">
                                <flux:link
                                    :href="route('students.show', ['school' => $this->school->id, 'student' => $sibling->id])"
                                    wire:navigate
                                    variant="subtle"
                                    class="font-medium"
                                >
                                    {{ $sibling->name }}
                                </flux:link>
                                <flux:text inline>
                                    ({{ $sibling->admission_no }}@if ($siblingEnrollment !== null) · {{ $siblingEnrollment->section->schoolClass->name }} - {{ $siblingEnrollment->section->name }}@endif)
                                </flux:text>
                            </li>
                        @endforeach
                    </ul>
                </div>
            @endif
        </flux:card>
    @empty
        <flux:card>
            <flux:text>{{ __('No guardians linked to this student.') }}</flux:text>
        </flux:card>
    @endforelse
</div>
