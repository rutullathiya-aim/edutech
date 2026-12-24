@php
    $student = $this->student;
@endphp

<div class="space-y-4" data-test="guardians-tab-content">
    @if ($errors->hasAny(['guardian', 'invitation']))
        <flux:callout
            variant="danger"
            icon="exclamation-triangle"
            :heading="$errors->first('guardian') ?: $errors->first('invitation')"
            data-test="portal-action-error"
        />
    @endif

    @forelse ($student->studentGuardians as $link)
        @php
            $guardian = $link->guardian;
            $portalUser = $guardian->user;
            $openInvitation = $guardian->invitations->first();
            $siblings = $guardian->studentGuardians->filter(static fn ($otherLink): bool => $otherLink->student_id !== $student->id);
        @endphp
        <flux:card class="space-y-3" wire:key="profile-guardian-{{ $link->id }}" data-test="guardian-card-{{ $guardian->id }}">
            <div class="flex flex-wrap items-center justify-between gap-2">
                <div class="flex flex-wrap items-center gap-2.5">
                    <flux:avatar size="sm" :name="$guardian->name" color="auto" />
                    <flux:heading size="lg">{{ $guardian->name }}</flux:heading>
                    <flux:badge color="zinc" size="sm">&#9679; {{ $link->relationship->label() }}</flux:badge>
                    @if ($link->isPrimary())
                        <flux:badge color="green" size="sm">&#9679; {{ __('Primary contact') }}</flux:badge>
                    @endif
                    @if ($guardian->user_id !== null)
                        <flux:badge color="green" size="sm" data-test="guardian-portal-badge-{{ $guardian->id }}">
                            &#9679; {{ __('Connected') }}
                        </flux:badge>
                    @elseif ($openInvitation !== null && $openInvitation->isPending())
                        <flux:badge color="sky" size="sm" data-test="guardian-portal-badge-{{ $guardian->id }}">
                            &#9679; {{ __('Invite pending') }}
                        </flux:badge>
                    @elseif ($openInvitation !== null)
                        <flux:badge color="amber" size="sm" data-test="guardian-portal-badge-{{ $guardian->id }}">
                            &#9679; {{ __('Invite expired') }}
                        </flux:badge>
                    @else
                        <flux:badge color="zinc" size="sm" data-test="guardian-portal-badge-{{ $guardian->id }}">
                            &#9679; {{ __('Not enabled') }}
                        </flux:badge>
                    @endif
                </div>

                <div class="flex flex-wrap items-center gap-2">
                    @if ($guardian->mobile !== null)
                        <div class="flex items-center gap-1.5">
                            <flux:icon.phone variant="mini" class="size-4 shrink-0 text-[var(--color-accent)]" />
                            <flux:link :href="'tel:' . $guardian->mobile" variant="subtle" class="font-mono text-sm whitespace-nowrap">
                                {{ $guardian->mobile }}
                            </flux:link>
                        </div>
                    @endif

                    @if ($this->canManage)
                        <flux:button
                            size="sm"
                            variant="outline"
                            icon="pencil-square"
                            wire:click="openEditGuardianModal({{ \Illuminate\Support\Js::from($guardian->id) }})"
                            data-test="edit-guardian-{{ $guardian->id }}"
                        >
                            {{ __('Edit') }}
                        </flux:button>
                    @endif
                </div>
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

            <div class="flex flex-col gap-3 border-t border-zinc-200 pt-3 sm:flex-row sm:items-center sm:justify-between dark:border-zinc-700" data-test="guardian-portal-section-{{ $guardian->id }}">
                <div class="space-y-1">
                    <div class="text-xs font-semibold uppercase tracking-wide text-zinc-500 dark:text-zinc-400">
                        {{ __('Parent portal access') }}
                    </div>

                    @if ($guardian->user_id !== null)
                        <flux:text>
                            {{ __('Portal account: :contact', ['contact' => $this->maskedUserContact($portalUser)]) }}
                        </flux:text>

                        @if ($openInvitation !== null && $openInvitation->isPending())
                            <flux:text class="text-xs">
                                {{ __('Password recovery link active (expires :date).', [
                                    'date' => \App\Support\IndianDate::formatDateTime($openInvitation->expires_at),
                                ]) }}
                            </flux:text>
                        @elseif ($openInvitation !== null)
                            <flux:text class="text-xs">
                                {{ __('Previous password recovery link expired.') }}
                            </flux:text>
                        @elseif ($portalUser?->email !== null)
                            <flux:text class="text-xs">
                                {{ __('Uses email login — parent can reset password via Forgot Password.') }}
                            </flux:text>
                        @endif
                    @elseif ($openInvitation !== null)
                        <flux:text>
                            @if ($openInvitation->email !== null)
                                {{ __('Email invitation sent to :email', ['email' => $openInvitation->maskedEmail()]) }}
                            @else
                                {{ __('Mobile activation link generated for :mobile', ['mobile' => $openInvitation->maskedMobile()]) }}
                            @endif
                        </flux:text>

                        <flux:text class="text-xs">
                            @if ($openInvitation->isPending() && $openInvitation->expires_at !== null)
                                {{ __('Expires :date', ['date' => \App\Support\IndianDate::formatDateTime($openInvitation->expires_at)]) }}
                            @elseif ($openInvitation->expires_at !== null)
                                {{ __('Expired on :date', ['date' => \App\Support\IndianDate::formatDateTime($openInvitation->expires_at)]) }}
                            @endif
                        </flux:text>
                    @else
                        <flux:text>
                            @if ($guardian->email === null && $guardian->mobile === null)
                                {{ __('Add an email address or mobile number to enable portal access.') }}
                            @elseif ($guardian->email !== null)
                                {{ __('Portal access not enabled. Sends an email invitation when enabled.') }}
                            @else
                                {{ __('Portal access not enabled. Generates a one-time activation link when enabled.') }}
                            @endif
                        </flux:text>
                    @endif
                </div>

                @if ($this->canManage)
                    <div class="flex flex-wrap items-center gap-2">
                        @if ($guardian->user_id !== null)
                            @if ($portalUser?->email === null && $portalUser?->mobile !== null)
                                <flux:button
                                    size="sm"
                                    variant="outline"
                                    icon="key"
                                    wire:click="sendPortalInvite({{ \Illuminate\Support\Js::from($guardian->id) }})"
                                    wire:loading.attr="disabled"
                                    wire:target="sendPortalInvite"
                                    data-test="reset-password-link-{{ $guardian->id }}"
                                >
                                    {{ __('Reset password link') }}
                                </flux:button>
                            @endif

                            @if ($openInvitation !== null)
                                <flux:button
                                    size="sm"
                                    variant="ghost"
                                    wire:click="revokePortalInvite({{ \Illuminate\Support\Js::from($openInvitation->id) }})"
                                    wire:confirm="{{ __('Revoke the open recovery link for :name?', ['name' => $guardian->name]) }}"
                                    data-test="revoke-portal-invite-{{ $guardian->id }}"
                                >
                                    {{ __('Revoke link') }}
                                </flux:button>
                            @endif

                            <flux:button
                                size="sm"
                                variant="danger"
                                icon="link-slash"
                                wire:click="openUnlinkPortalModal({{ \Illuminate\Support\Js::from($guardian->id) }})"
                                data-test="unlink-portal-{{ $guardian->id }}"
                            >
                                {{ __('Unlink account') }}
                            </flux:button>
                        @elseif ($openInvitation !== null)
                            @if ($openInvitation->email !== null)
                                <flux:button
                                    size="sm"
                                    variant="outline"
                                    icon="paper-airplane"
                                    wire:click="resendPortalInvite({{ \Illuminate\Support\Js::from($openInvitation->id) }})"
                                    wire:loading.attr="disabled"
                                    wire:target="resendPortalInvite"
                                    data-test="resend-portal-invite-{{ $guardian->id }}"
                                >
                                    {{ __('Resend invite') }}
                                </flux:button>
                            @else
                                <flux:button
                                    size="sm"
                                    variant="outline"
                                    icon="link"
                                    wire:click="regenerateActivationLink({{ \Illuminate\Support\Js::from($guardian->id) }})"
                                    wire:loading.attr="disabled"
                                    wire:target="regenerateActivationLink"
                                    data-test="regenerate-activation-link-{{ $guardian->id }}"
                                >
                                    {{ __('New activation link') }}
                                </flux:button>
                            @endif

                            <flux:button
                                size="sm"
                                variant="danger"
                                wire:click="revokePortalInvite({{ \Illuminate\Support\Js::from($openInvitation->id) }})"
                                wire:confirm="{{ __('Revoke the portal invitation for :name? Any existing link will stop working immediately.', ['name' => $guardian->name]) }}"
                                data-test="revoke-portal-invite-{{ $guardian->id }}"
                            >
                                {{ __('Revoke') }}
                            </flux:button>
                        @elseif ($guardian->email === null && $guardian->mobile === null)
                            <flux:button
                                size="sm"
                                variant="outline"
                                icon="user-plus"
                                disabled
                                data-test="enable-portal-{{ $guardian->id }}"
                            >
                                {{ __('Enable portal access') }}
                            </flux:button>
                        @else
                            <flux:button
                                size="sm"
                                variant="primary"
                                icon="user-plus"
                                wire:click="sendPortalInvite({{ \Illuminate\Support\Js::from($guardian->id) }})"
                                wire:loading.attr="disabled"
                                wire:target="sendPortalInvite"
                                data-test="enable-portal-{{ $guardian->id }}"
                            >
                                {{ __('Enable portal access') }}
                            </flux:button>
                        @endif
                    </div>
                @endif
            </div>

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

    @if ($this->canManage)
        <flux:modal
            name="guardian-activation-link-modal"
            wire:model.self="showActivationLinkModal"
            @close="resetActivationLinkModal"
            class="w-full max-w-lg"
            data-test="guardian-activation-link-modal"
        >
            @if ($showActivationLinkModal && $generatedActivationUrl !== null)
                @php
                    $whatsappMessage = $activationLinkIsRecovery
                        ? __('Hello :name, use this one-time link to reset your :school Parent Portal password (expires :expiry): :url', [
                            'name' => $activationLinkGuardianName ?? '',
                            'school' => $this->school->name,
                            'expiry' => $activationLinkExpiresAtLabel ?? '',
                            'url' => $generatedActivationUrl,
                        ])
                        : __('Hello :name, use this one-time link to activate your :school Parent Portal account (expires :expiry): :url', [
                            'name' => $activationLinkGuardianName ?? '',
                            'school' => $this->school->name,
                            'expiry' => $activationLinkExpiresAtLabel ?? '',
                            'url' => $generatedActivationUrl,
                        ]);
                @endphp

                <div class="space-y-5">
                    <div>
                        <flux:heading size="lg">
                            {{ $activationLinkIsRecovery ? __('One-time password recovery link') : __('One-time activation link') }}
                        </flux:heading>
                        <flux:subheading>
                            {{ __('Share this private link with :name (:mobile).', [
                                'name' => $activationLinkGuardianName ?? '',
                                'mobile' => $activationLinkMaskedMobile ?? '***',
                            ]) }}
                        </flux:subheading>
                    </div>

                    <flux:callout variant="warning" icon="exclamation-triangle" data-test="activation-link-one-time-warning">
                        <flux:callout.heading>{{ __('Shown once only') }}</flux:callout.heading>
                        <flux:callout.text>
                            {{ __('Copy this link now. For security, it cannot be viewed again after closing this window or refreshing the page. Expires :expiry.', [
                                'expiry' => $activationLinkExpiresAtLabel ?? '',
                            ]) }}
                        </flux:callout.text>
                    </flux:callout>

                    <flux:field>
                        <flux:label>{{ __('Activation URL') }}</flux:label>
                        <flux:input
                            type="text"
                            :value="$generatedActivationUrl"
                            disabled
                            copyable
                            data-test="activation-url-input"
                        />
                    </flux:field>

                    <div class="flex flex-wrap items-center gap-2">
                        <div
                            x-data="{
                                copied: false,
                                async copy() {
                                    try {
                                        await navigator.clipboard?.writeText(@js($generatedActivationUrl));
                                        this.copied = true;
                                        setTimeout(() => this.copied = false, 1800);
                                    } catch (e) {}
                                }
                            }"
                        >
                            <flux:button
                                type="button"
                                variant="primary"
                                size="sm"
                                icon="clipboard-document"
                                x-on:click="copy()"
                                data-test="copy-activation-link-button"
                            >
                                <span x-show="! copied">{{ __('Copy link') }}</span>
                                <span x-show="copied" x-cloak>{{ __('Copied!') }}</span>
                            </flux:button>
                        </div>

                        <div
                            x-data="{
                                copied: false,
                                async copy() {
                                    try {
                                        await navigator.clipboard?.writeText(@js($whatsappMessage));
                                        this.copied = true;
                                        setTimeout(() => this.copied = false, 1800);
                                    } catch (e) {}
                                }
                            }"
                        >
                            <flux:button
                                type="button"
                                variant="outline"
                                size="sm"
                                icon="chat-bubble-left-ellipsis"
                                x-on:click="copy()"
                                data-test="copy-whatsapp-message-button"
                            >
                                <span x-show="! copied">{{ __('Copy WhatsApp message') }}</span>
                                <span x-show="copied" x-cloak>{{ __('WhatsApp message copied!') }}</span>
                            </flux:button>
                        </div>
                    </div>

                    <div class="flex justify-end pt-1">
                        <flux:modal.close>
                            <flux:button type="button" variant="ghost" data-test="close-activation-link-modal">
                                {{ __('Done') }}
                            </flux:button>
                        </flux:modal.close>
                    </div>
                </div>
            @endif
        </flux:modal>

        <flux:modal
            name="unlink-guardian-portal-modal"
            wire:model.self="showUnlinkPortalModal"
            @close="resetUnlinkPortalModal"
            class="w-full max-w-md"
            data-test="unlink-guardian-portal-modal"
        >
            @if ($showUnlinkPortalModal)
                <form wire:submit="unlinkPortalAccount" class="space-y-5">
                    <div>
                        <flux:heading size="lg">{{ __('Unlink parent portal account') }}</flux:heading>
                        <flux:subheading>
                            {{ __('Disconnect :name (:contact) from the parent portal in this school.', [
                                'name' => $unlinkingGuardianName ?? '',
                                'contact' => $unlinkingMaskedContact ?? '***',
                            ]) }}
                        </flux:subheading>
                    </div>

                    <flux:callout variant="danger" icon="exclamation-triangle" data-test="unlink-guardian-warning">
                        <flux:callout.heading>{{ __('Immediate access revocation') }}</flux:callout.heading>
                        <flux:callout.text>
                            {{ __('This clears the linked user account, revokes any open recovery or invitation links, and disables parent-only portal access in this school. Any other school memberships or staff roles remain untouched.') }}
                        </flux:callout.text>
                    </flux:callout>

                    @if ($unlinkingStudentCount > 1)
                        <flux:callout variant="warning" icon="information-circle" data-test="unlink-siblings-warning">
                            <flux:callout.text>
                                {{ __('This guardian is linked to :count students in this school. Unlinking removes parent portal access for all linked students.', [
                                    'count' => $unlinkingStudentCount,
                                ]) }}
                            </flux:callout.text>
                        </flux:callout>
                    @endif

                    <div class="flex justify-end gap-2 pt-2">
                        <flux:modal.close>
                            <flux:button type="button" variant="ghost">
                                {{ __('Cancel') }}
                            </flux:button>
                        </flux:modal.close>
                        <flux:button type="submit" variant="danger" data-test="confirm-unlink-portal-button">
                            {{ __('Unlink account') }}
                        </flux:button>
                    </div>
                </form>
            @endif
        </flux:modal>

        <flux:modal
            name="edit-guardian-modal"
            wire:model.self="showEditGuardianModal"
            @close="resetEditGuardianModal"
            class="w-full max-w-md"
            data-test="edit-guardian-modal"
        >
            @if ($showEditGuardianModal)
                <form wire:submit="saveEditedGuardian" class="space-y-5">
                    <div>
                        <flux:heading size="lg">{{ __('Edit guardian') }}</flux:heading>
                        <flux:subheading>{{ __('Update directory contact details for this guardian across their linked students in this school.') }}</flux:subheading>
                    </div>

                    @if ($editingGuardianHasPortalAccount)
                        <flux:callout color="sky" icon="information-circle" data-test="edit-guardian-portal-notice">
                            <flux:callout.heading>{{ __('Linked parent portal account') }}</flux:callout.heading>
                            <flux:callout.text>
                                {{ __("Updates saved here only change the school directory record. They do not alter the parent's signed-in User login email or mobile.") }}
                            </flux:callout.text>
                        </flux:callout>
                    @endif

                    <div class="space-y-4">
                        <flux:field>
                            <flux:label>{{ __('Name') }}</flux:label>
                            <flux:input wire:model="edit_guardian_name" required data-test="edit-guardian-name-input" />
                            <flux:error name="edit_guardian_name" />
                        </flux:field>

                        <flux:field>
                            <flux:label>{{ $editingGuardianIsPrimary ? __('Mobile number') : __('Mobile number (optional)') }}</flux:label>
                            <flux:input wire:model="edit_guardian_mobile" :required="$editingGuardianIsPrimary" data-test="edit-guardian-mobile-input" />
                            <flux:error name="edit_guardian_mobile" />
                        </flux:field>

                        <flux:field>
                            <flux:label>{{ __('Email (optional)') }}</flux:label>
                            <flux:input wire:model="edit_guardian_email" type="email" data-test="edit-guardian-email-input" />
                            <flux:error name="edit_guardian_email" />
                        </flux:field>

                        <flux:field>
                            <flux:label>{{ __('Occupation (optional)') }}</flux:label>
                            <flux:input wire:model="edit_guardian_occupation" data-test="edit-guardian-occupation-input" />
                            <flux:error name="edit_guardian_occupation" />
                        </flux:field>
                    </div>

                    <div class="flex justify-end gap-2 pt-2">
                        <flux:modal.close>
                            <flux:button type="button" variant="ghost">
                                {{ __('Cancel') }}
                            </flux:button>
                        </flux:modal.close>
                        <flux:button type="submit" variant="primary" data-test="save-edited-guardian-button">
                            {{ __('Save guardian') }}
                        </flux:button>
                    </div>
                </form>
            @endif
        </flux:modal>
    @endif
</div>
