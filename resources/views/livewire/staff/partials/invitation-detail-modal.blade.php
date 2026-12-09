<flux:modal
    name="invitation-detail-modal"
    wire:model="showInvitationModal"
    class="max-w-lg"
    data-test="invitation-detail-modal"
>
    @if ($showInvitationModal && ($viewingInvitation = $this->viewingInvitation) !== null)
        @php($sentAt = ($viewingInvitation->last_sent_at ?? $viewingInvitation->created_at)?->timezone(\App\Support\IndianDate::TIMEZONE))
        @php($expiresAt = $viewingInvitation->expires_at?->timezone(\App\Support\IndianDate::TIMEZONE))
        @php($isExpired = $viewingInvitation->isExpired())

        <div class="space-y-6">
            <div class="flex items-start justify-between gap-3 pr-8">
                <div>
                    <flux:heading size="lg">{{ __('Invitation details') }}</flux:heading>
                    <flux:subheading>{{ __('Delivery timing and recipient summary for this staff invitation.') }}</flux:subheading>
                </div>

                @if ($isExpired)
                    <flux:badge color="amber" size="sm" data-test="invitation-modal-status">{{ __('Expired') }}</flux:badge>
                @else
                    <flux:badge color="sky" size="sm" data-test="invitation-modal-status">{{ __('Pending') }}</flux:badge>
                @endif
            </div>

            <div class="flex items-center justify-between gap-3 rounded-xl border border-zinc-200 bg-zinc-50/80 p-4 dark:border-zinc-700 dark:bg-zinc-800/60">
                <div class="flex min-w-0 items-center gap-3">
                    <div class="flex size-10 shrink-0 items-center justify-center rounded-lg bg-violet-100 text-violet-700 dark:bg-violet-500/20 dark:text-violet-300">
                        <flux:icon.envelope-open class="size-5" />
                    </div>

                    <div class="min-w-0">
                        <div class="truncate font-semibold text-zinc-900 dark:text-zinc-100" data-test="invitation-modal-name">
                            {{ $viewingInvitation->name }}
                        </div>
                        <div class="truncate text-sm text-zinc-600 dark:text-zinc-400" data-test="invitation-modal-email">
                            @if (filled($viewingInvitation->email))
                                <flux:link :href="'mailto:' . $viewingInvitation->email" variant="ghost">
                                    {{ $viewingInvitation->email }}
                                </flux:link>
                            @else
                                <flux:text variant="subtle" inline>—</flux:text>
                            @endif
                        </div>
                        @if (filled($viewingInvitation->mobile))
                            <div class="truncate text-sm text-zinc-600 dark:text-zinc-400" data-test="invitation-modal-mobile">
                                <flux:link :href="'tel:' . $viewingInvitation->mobile" variant="ghost" class="whitespace-nowrap">
                                    {{ $viewingInvitation->mobile }}
                                </flux:link>
                            </div>
                        @endif
                    </div>
                </div>

                @if ($viewingInvitation->role === \App\Enums\SchoolRole::Owner)
                    <flux:badge color="purple" size="sm" class="shrink-0" data-test="invitation-modal-role">
                        {{ $viewingInvitation->role->value }}
                    </flux:badge>
                @elseif ($viewingInvitation->role === \App\Enums\SchoolRole::Admin)
                    <flux:badge color="blue" size="sm" class="shrink-0" data-test="invitation-modal-role">
                        {{ $viewingInvitation->role->value }}
                    </flux:badge>
                @elseif ($viewingInvitation->role === \App\Enums\SchoolRole::Accountant)
                    <flux:badge color="teal" size="sm" class="shrink-0" data-test="invitation-modal-role">
                        {{ $viewingInvitation->role->value }}
                    </flux:badge>
                @elseif ($viewingInvitation->role === \App\Enums\SchoolRole::Teacher)
                    <flux:badge color="orange" size="sm" class="shrink-0" data-test="invitation-modal-role">
                        {{ $viewingInvitation->role->value }}
                    </flux:badge>
                @else
                    <flux:badge color="zinc" size="sm" class="shrink-0" data-test="invitation-modal-role">
                        {{ $viewingInvitation->role->value }}
                    </flux:badge>
                @endif
            </div>

            <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
                <div class="rounded-xl border border-zinc-200 p-3.5 dark:border-zinc-700">
                    <div class="flex items-center gap-2 text-xs font-medium uppercase tracking-wide text-zinc-500 dark:text-zinc-400">
                        <flux:icon.paper-airplane class="size-3.5" />
                        <span>{{ __('Sent on') }}</span>
                    </div>
                    <div class="mt-1.5 text-sm font-semibold text-zinc-900 dark:text-zinc-100" data-test="invitation-modal-sent-on">
                        {{ $sentAt?->format('d M Y, g:i A') ?? '—' }}
                    </div>
                    @if ($sentAt !== null)
                        <div class="mt-0.5 text-xs text-zinc-500 dark:text-zinc-400">
                            {{ $sentAt->diffForHumans() }}
                        </div>
                    @endif
                </div>

                <div @class([
                    'rounded-xl border p-3.5',
                    'border-amber-200 bg-amber-50/60 dark:border-amber-800/70 dark:bg-amber-950/30' => $isExpired,
                    'border-zinc-200 dark:border-zinc-700' => ! $isExpired,
                ])>
                    <div @class([
                        'flex items-center gap-2 text-xs font-medium uppercase tracking-wide',
                        'text-amber-700 dark:text-amber-400' => $isExpired,
                        'text-zinc-500 dark:text-zinc-400' => ! $isExpired,
                    ])>
                        <flux:icon.clock class="size-3.5" />
                        <span>{{ __('Expires on') }}</span>
                    </div>
                    <div @class([
                        'mt-1.5 text-sm font-semibold',
                        'text-amber-900 dark:text-amber-200' => $isExpired,
                        'text-zinc-900 dark:text-zinc-100' => ! $isExpired,
                    ]) data-test="invitation-modal-expires-on">
                        {{ $expiresAt?->format('d M Y, g:i A') ?? '—' }}
                    </div>
                    @if ($expiresAt !== null)
                        <div @class([
                            'mt-0.5 text-xs',
                            'text-amber-700 dark:text-amber-400' => $isExpired,
                            'text-zinc-500 dark:text-zinc-400' => ! $isExpired,
                        ])>
                            {{ $isExpired ? __('Expired :time', ['time' => $expiresAt->diffForHumans()]) : __('Expires :time', ['time' => $expiresAt->diffForHumans()]) }}
                        </div>
                    @endif
                </div>

                <div class="rounded-xl border border-zinc-200 p-3.5 dark:border-zinc-700">
                    <div class="flex items-center gap-2 text-xs font-medium uppercase tracking-wide text-zinc-500 dark:text-zinc-400">
                        <flux:icon.user class="size-3.5" />
                        <span>{{ __('Invited by') }}</span>
                    </div>
                    <div class="mt-1.5 text-sm font-medium text-zinc-900 dark:text-zinc-100" data-test="invitation-modal-inviter">
                        {{ $viewingInvitation->inviter?->name ?? __('System') }}
                    </div>
                </div>

                <div class="rounded-xl border border-zinc-200 p-3.5 dark:border-zinc-700">
                    <div class="flex items-center gap-2 text-xs font-medium uppercase tracking-wide text-zinc-500 dark:text-zinc-400">
                        <flux:icon.arrow-path class="size-3.5" />
                        <span>{{ __('Times sent') }}</span>
                    </div>
                    <div class="mt-1.5 text-sm font-medium text-zinc-900 dark:text-zinc-100" data-test="invitation-modal-send-count">
                        {{ trans_choice(':count time|:count times', $viewingInvitation->send_count, ['count' => $viewingInvitation->send_count]) }}
                    </div>
                </div>
            </div>

            <div class="flex flex-wrap items-center justify-between gap-2 border-t border-zinc-200 pt-4 dark:border-zinc-700">
                <div>
                    @can('revoke', $viewingInvitation)
                        <flux:button
                            variant="danger"
                            size="sm"
                            icon="trash"
                            wire:click="revokeInvitation(@js($viewingInvitation->id))"
                            wire:confirm="{{ __('Revoke the invitation for :name? They will no longer be able to accept it.', ['name' => $viewingInvitation->name]) }}"
                            data-test="invitation-modal-revoke"
                        >
                            {{ __('Revoke') }}
                        </flux:button>
                    @endcan
                </div>

                <div class="flex items-center gap-2">
                    @can('resend', $viewingInvitation)
                        <flux:button
                            variant="outline"
                            icon="paper-airplane"
                            wire:click="resendInvitation(@js($viewingInvitation->id))"
                            data-test="invitation-modal-resend"
                        >
                            {{ __('Resend') }}
                        </flux:button>
                    @endcan

                    <flux:modal.close>
                        <flux:button variant="filled" type="button" data-test="invitation-modal-close">{{ __('Close') }}</flux:button>
                    </flux:modal.close>
                </div>
            </div>
        </div>
    @endif
</flux:modal>
