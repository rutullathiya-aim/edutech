<?php

namespace App\Livewire\Students\Show;

use App\Actions\Guardians\InviteGuardianPortal;
use App\Actions\Guardians\RegenerateGuardianActivationLink;
use App\Actions\Guardians\ResendGuardianInvitation;
use App\Actions\Guardians\RevokeGuardianInvitation;
use App\Actions\Guardians\UnlinkGuardianAccount;
use App\Enums\SchoolRole;
use App\Livewire\Students\GuardianFormModal;
use App\Models\Guardian;
use App\Models\Invitation;
use App\Models\School;
use App\Models\Scopes\SchoolScope;
use App\Models\Student;
use App\Models\StudentGuardian;
use App\Models\User;
use App\Support\EmailMasker;
use App\Support\IndianDate;
use App\Support\MobileMasker;
use App\Tenant\CurrentSchool;
use Flux\Flux;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;

/**
 * Guardians tab displaying linked contacts, sibling links, and parent portal access controls.
 *
 * @property-read School $school
 * @property-read Student $student
 * @property-read bool $canManage
 */
class Guardians extends Component
{
    /**
     * Session key holding the activation link made when a student was added, shown once on the Guardians tab.
     */
    public const string ADMISSION_ACTIVATION_LINK_SESSION_KEY = 'students.admission_activation_link';

    #[Locked]
    public string $studentId = '';

    #[Locked]
    public ?string $unlinkingGuardianId = null;

    #[Locked]
    public ?string $unlinkingGuardianName = null;

    #[Locked]
    public ?string $unlinkingMaskedContact = null;

    #[Locked]
    public int $unlinkingStudentCount = 0;

    #[Locked]
    public ?string $generatedActivationUrl = null;

    #[Locked]
    public ?string $activationLinkGuardianName = null;

    #[Locked]
    public ?string $activationLinkMaskedMobile = null;

    #[Locked]
    public ?string $activationLinkExpiresAtLabel = null;

    #[Locked]
    public bool $activationLinkIsRecovery = false;

    public bool $showUnlinkPortalModal = false;

    public bool $showActivationLinkModal = false;

    /**
     * Re-authorize viewing access on every Livewire request once bound (403 before 404).
     *
     * Relies on SetCurrentSchool persistent middleware to manage Spatie team context cleanly via TenantPermissions.
     */
    public function boot(): void
    {
        $this->authorize('viewAny', Student::class);

        if ($this->studentId !== '') {
            if (! Str::isUlid($this->studentId)) {
                abort(404);
            }

            $this->authorize('view', $this->student);
        }
    }

    /**
     * Mount the guardians tab for the student the parent page already authorized; the tab always loads its own portal data.
     */
    public function mount(Student $student): void
    {
        if ($student->school_id !== $this->school->id) {
            abort(404);
        }

        $this->authorize('view', $student);

        $this->studentId = $student->id;

        $this->presentAdmissionActivationLink();
    }

    /**
     * Show, once, the activation link made for a mobile-only primary guardian when the student was added.
     */
    private function presentAdmissionActivationLink(): void
    {
        $staged = session()->pull(self::ADMISSION_ACTIVATION_LINK_SESSION_KEY);

        if (! is_array($staged) || ! is_string($staged['invitation_id'] ?? null) || ! is_string($staged['activation_url'] ?? null)) {
            return;
        }

        if (! $this->canManage) {
            return;
        }

        $invitation = Invitation::query()
            ->withoutGlobalScope(SchoolScope::class)
            ->where('school_id', $this->school->id)
            ->whereKey($staged['invitation_id'])
            ->whereIn('guardian_id', StudentGuardian::query()
                ->withoutGlobalScope(SchoolScope::class)
                ->where('school_id', $this->school->id)
                ->where('student_id', $this->studentId)
                ->select('guardian_id'))
            ->with('guardian')
            ->first();

        if (! $invitation instanceof Invitation || ! $invitation->isPending() || $invitation->guardian === null) {
            return;
        }

        $this->presentActivationLinkModal(
            guardianName: $invitation->guardian->name,
            invitation: $invitation,
            activationUrl: $staged['activation_url'],
            isRecovery: false,
        );
    }

    /**
     * Re-read guardians after the shared guardian modal saved or found them changed elsewhere.
     */
    #[On(GuardianFormModal::GUARDIAN_CHANGED_EVENT)]
    public function refreshGuardians(): void
    {
        $this->clearComputedCaches();
    }

    /**
     * Clear unlink-portal modal state when closed or block unauthorized client opens.
     */
    public function updatedShowUnlinkPortalModal(mixed $value): void
    {
        if ($value !== true || ! $this->canManage || $this->unlinkingGuardianId === null) {
            $this->resetUnlinkPortalModal();
        }
    }

    /**
     * Clear transient activation-link modal state when closed or block unauthorized client opens.
     */
    public function updatedShowActivationLinkModal(mixed $value): void
    {
        if ($value !== true || ! $this->canManage || $this->generatedActivationUrl === null) {
            $this->resetActivationLinkModal();
        }
    }

    /**
     * Send an initial portal invite (email or mobile link) or issue a single-school recovery link.
     */
    public function sendPortalInvite(mixed $guardianId, InviteGuardianPortal $inviteGuardianPortal): void
    {
        $actor = $this->authorizeAndPrepareMutation();

        $guardian = $this->findStudentGuardianOrFail($guardianId);
        Gate::forUser($actor)->authorize('update', $guardian);

        try {
            $result = $inviteGuardianPortal->handle($actor, $guardian);
        } catch (ValidationException $exception) {
            $this->toastValidationError($exception, __('Unable to send portal invitation.'));

            throw $exception;
        }

        $this->clearComputedCaches();

        if ($result['activation_url'] !== null) {
            $this->presentActivationLinkModal(
                guardianName: $guardian->name,
                invitation: $result['invitation'],
                activationUrl: $result['activation_url'],
                isRecovery: $result['is_recovery'],
            );

            Flux::toast(
                variant: 'success',
                text: $result['is_recovery']
                    ? __('One-time password recovery link generated.')
                    : __('One-time activation link generated.'),
            );

            return;
        }

        Flux::toast(
            variant: 'success',
            text: __('Portal invitation sent to :email.', [
                'email' => $result['invitation']->maskedEmail(),
            ]),
        );
    }

    /**
     * Resend an open email-based guardian portal invitation after cooldown verification.
     */
    public function resendPortalInvite(mixed $invitationId, ResendGuardianInvitation $resendGuardianInvitation): void
    {
        $actor = $this->authorizeAndPrepareMutation();

        $invitation = $this->findStudentGuardianInvitationOrFail($invitationId);
        $guardian = $this->guardianFromInvitationOrFail($invitation);
        Gate::forUser($actor)->authorize('update', $guardian);

        try {
            $resent = $resendGuardianInvitation->handle($actor, $invitation);
        } catch (ValidationException $exception) {
            $this->toastValidationError($exception, __('Unable to resend portal invitation.'));

            throw $exception;
        }

        $this->clearComputedCaches();

        Flux::toast(
            variant: 'success',
            text: __('Portal invitation resent to :email.', [
                'email' => $resent->maskedEmail(),
            ]),
        );
    }

    /**
     * Revoke any open link for a mobile-only guardian and generate a fresh one-time activation link.
     */
    public function regenerateActivationLink(
        mixed $guardianId,
        RegenerateGuardianActivationLink $regenerateGuardianActivationLink,
    ): void {
        $actor = $this->authorizeAndPrepareMutation();

        $guardian = $this->findStudentGuardianOrFail($guardianId);
        Gate::forUser($actor)->authorize('update', $guardian);

        try {
            $result = $regenerateGuardianActivationLink->handle($actor, $guardian);
        } catch (ValidationException $exception) {
            $this->toastValidationError($exception, __('Unable to generate activation link.'));

            throw $exception;
        }

        $this->clearComputedCaches();

        $isRecovery = $guardian->user_id !== null;
        $this->presentActivationLinkModal(
            guardianName: $guardian->name,
            invitation: $result['invitation'],
            activationUrl: $result['activation_url'],
            isRecovery: $isRecovery,
        );

        Flux::toast(
            variant: 'success',
            text: $isRecovery
                ? __('New password recovery link generated.')
                : __('New activation link generated.'),
        );
    }

    /**
     * Revoke an open guardian portal invitation in the current school.
     */
    public function revokePortalInvite(mixed $invitationId, RevokeGuardianInvitation $revokeGuardianInvitation): void
    {
        $actor = $this->authorizeAndPrepareMutation();

        $invitation = $this->findStudentGuardianInvitationOrFail($invitationId);
        $guardian = $this->guardianFromInvitationOrFail($invitation);
        Gate::forUser($actor)->authorize('update', $guardian);

        try {
            $revokeGuardianInvitation->handle($actor, $invitation);
        } catch (ValidationException $exception) {
            $this->toastValidationError($exception, __('Unable to revoke portal invitation.'));

            throw $exception;
        }

        $this->clearComputedCaches();
        Flux::toast(variant: 'success', text: __('Portal invitation revoked.'));
    }

    /**
     * Open the confirmation modal before unlinking a guardian's parent portal account.
     */
    public function openUnlinkPortalModal(mixed $guardianId): void
    {
        $actor = $this->authorizeAndPrepareMutation();

        $guardian = $this->findStudentGuardianOrFail($guardianId);
        Gate::forUser($actor)->authorize('update', $guardian);

        if ($guardian->user_id === null) {
            $this->resetUnlinkPortalModal();
            Flux::toast(variant: 'warning', text: __('This guardian does not have a connected portal account.'));

            return;
        }

        $this->resetUnlinkPortalModal();
        $this->unlinkingGuardianId = $guardian->id;
        $this->unlinkingGuardianName = $guardian->name;
        $this->unlinkingMaskedContact = $this->maskedUserContact($guardian->user);
        $this->unlinkingStudentCount = (int) ($guardian->getAttribute('school_students_count') ?? 1);
        $this->showUnlinkPortalModal = true;
    }

    /**
     * Unlink the selected guardian's parent portal account in the current school.
     */
    public function unlinkPortalAccount(UnlinkGuardianAccount $unlinkGuardianAccount, mixed $guardianId = null): void
    {
        $actor = $this->authorizeAndPrepareMutation();

        $targetId = $guardianId ?? $this->unlinkingGuardianId;

        if (! is_string($targetId) || trim($targetId) === '') {
            return;
        }

        $guardian = $this->findStudentGuardianOrFail($targetId);
        Gate::forUser($actor)->authorize('update', $guardian);

        $unlinkGuardianAccount->handle($actor, $guardian);

        $this->resetUnlinkPortalModal();
        $this->clearComputedCaches();

        Flux::toast(variant: 'success', text: __('Parent portal account unlinked.'));
    }

    /**
     * Reset the unlink-portal confirmation modal state cleanly.
     */
    public function resetUnlinkPortalModal(): void
    {
        $this->reset([
            'showUnlinkPortalModal',
            'unlinkingGuardianId',
            'unlinkingGuardianName',
            'unlinkingMaskedContact',
            'unlinkingStudentCount',
        ]);
        $this->resetValidation();
    }

    /**
     * Clear the transient one-time activation link and modal state completely.
     */
    public function resetActivationLinkModal(): void
    {
        $this->reset([
            'showActivationLinkModal',
            'generatedActivationUrl',
            'activationLinkGuardianName',
            'activationLinkMaskedMobile',
            'activationLinkExpiresAtLabel',
            'activationLinkIsRecovery',
        ]);
    }

    /**
     * Resolve the active tenant school.
     */
    #[Computed]
    public function school(): School
    {
        return CurrentSchool::getOrFail();
    }

    /**
     * Determine whether the signed-in user may manage guardians and portal invitations in this school.
     */
    #[Computed]
    public function canManage(): bool
    {
        return auth()->user()?->can('create', Guardian::class) ?? false;
    }

    /**
     * Load the student's guardians, linked portal accounts, open invitations, and sibling links strictly within the school.
     */
    #[Computed]
    public function student(): Student
    {
        $schoolId = $this->school->id;

        return Student::query()
            ->withoutGlobalScope(SchoolScope::class)
            ->where('school_id', $schoolId)
            ->select(['id', 'school_id', 'name', 'admission_no', 'status'])
            ->with([
                'studentGuardians' => static function ($query) use ($schoolId): void {
                    $query->withoutGlobalScope(SchoolScope::class)
                        ->where('school_id', $schoolId)
                        ->orderByDesc('is_primary')
                        ->with([
                            'guardian' => static function ($guardianQuery) use ($schoolId): void {
                                $guardianQuery->withoutGlobalScope(SchoolScope::class)
                                    ->where('school_id', $schoolId)
                                    ->select(['id', 'school_id', 'user_id', 'name', 'mobile', 'email', 'occupation'])
                                    ->with('user:id,email,mobile,email_verified_at,mobile_verified_at')
                                    ->with([
                                        'invitations' => static function ($invitationQuery) use ($schoolId): void {
                                            $invitationQuery->withoutGlobalScope(SchoolScope::class)
                                                ->where('school_id', $schoolId)
                                                ->open()
                                                ->latest('id')
                                                ->select([
                                                    'id',
                                                    'school_id',
                                                    'guardian_id',
                                                    'email',
                                                    'mobile',
                                                    'role',
                                                    'last_sent_at',
                                                    'expires_at',
                                                    'accepted_at',
                                                    'revoked_at',
                                                    'created_at',
                                                ]);
                                        },
                                    ])
                                    ->with([
                                        'studentGuardians' => static function ($siblingLinkQuery) use ($schoolId): void {
                                            $siblingLinkQuery->withoutGlobalScope(SchoolScope::class)
                                                ->where('school_id', $schoolId)
                                                ->with([
                                                    'student:id,school_id,admission_no,name',
                                                    'student.enrollments' => static function ($siblingEnrollmentQuery) use ($schoolId): void {
                                                        $siblingEnrollmentQuery->withoutGlobalScope(SchoolScope::class)
                                                            ->where('school_id', $schoolId)
                                                            ->with([
                                                                'academicYear:id,school_id,is_current,starts_on',
                                                                'section:id,school_id,class_id,academic_year_id,name',
                                                                'section.schoolClass:id,school_id,name',
                                                            ]);
                                                    },
                                                ]);
                                        },
                                    ])
                                    ->withCount([
                                        'studentGuardians as school_students_count' => static fn ($countQuery) => $countQuery
                                            ->withoutGlobalScope(SchoolScope::class)
                                            ->where('school_id', $schoolId),
                                    ]);
                            },
                        ]);
                },
            ])
            ->findOrFail($this->studentId);
    }

    /**
     * Format a user's login contact safely with masking for UI display.
     */
    private function maskedUserContact(?User $user): string
    {
        if (! $user instanceof User) {
            return '***';
        }

        if ($user->email !== null) {
            return EmailMasker::mask($user->email);
        }

        if ($user->mobile !== null) {
            return MobileMasker::mask($user->mobile);
        }

        return '***';
    }

    /**
     * Render the guardians tab view.
     */
    public function render(): View
    {
        return view('livewire.students.show.guardians');
    }

    /**
     * Resolve the authenticated user or abort with 403.
     */
    private function actor(): User
    {
        $actor = auth()->user();

        if (! $actor instanceof User) {
            abort(403);
        }

        return $actor;
    }

    /**
     * Authorize guardian management, clear stale validation/link modal state, and return the actor.
     */
    private function authorizeAndPrepareMutation(): User
    {
        $actor = $this->actor();
        Gate::forUser($actor)->authorize('create', Guardian::class);

        $this->resetValidation();
        $this->resetActivationLinkModal();

        return $actor;
    }

    /**
     * Resolve a guardian belonging to the displayed student inside the current school or fail with 404.
     */
    private function findStudentGuardianOrFail(mixed $guardianId): Guardian
    {
        $trimmedId = is_string($guardianId) ? trim($guardianId) : '';

        if (! Str::isUlid($trimmedId)) {
            abort(404);
        }

        $schoolId = $this->school->id;

        return Guardian::query()
            ->withoutGlobalScope(SchoolScope::class)
            ->where('school_id', $schoolId)
            ->whereHas('studentGuardians', function ($query) use ($schoolId): void {
                $query->withoutGlobalScope(SchoolScope::class)
                    ->where('school_id', $schoolId)
                    ->where('student_id', $this->studentId);
            })
            ->with('user:id,email,mobile,email_verified_at,mobile_verified_at')
            ->withCount([
                'studentGuardians as school_students_count' => static fn ($countQuery) => $countQuery
                    ->withoutGlobalScope(SchoolScope::class)
                    ->where('school_id', $schoolId),
            ])
            ->findOrFail($trimmedId);
    }

    /**
     * Resolve a guardian-bound Parent invitation for the displayed student inside the current school or fail with 404.
     */
    private function findStudentGuardianInvitationOrFail(mixed $invitationId): Invitation
    {
        $trimmedId = is_string($invitationId) ? trim($invitationId) : '';

        if (! Str::isUlid($trimmedId)) {
            abort(404);
        }

        $schoolId = $this->school->id;

        return Invitation::query()
            ->withoutGlobalScope(SchoolScope::class)
            ->where('school_id', $schoolId)
            ->where('role', SchoolRole::Parent)
            ->whereNotNull('guardian_id')
            ->whereHas('guardian.studentGuardians', function ($query) use ($schoolId): void {
                $query->withoutGlobalScope(SchoolScope::class)
                    ->where('school_id', $schoolId)
                    ->where('student_id', $this->studentId);
            })
            ->with([
                'guardian' => static fn ($guardianQuery) => $guardianQuery
                    ->withoutGlobalScope(SchoolScope::class)
                    ->where('school_id', $schoolId)
                    ->select(['id', 'school_id', 'user_id', 'name', 'mobile', 'email']),
            ])
            ->findOrFail($trimmedId);
    }

    /**
     * Extract the loaded Guardian relation from an invitation or abort with 404.
     */
    private function guardianFromInvitationOrFail(Invitation $invitation): Guardian
    {
        $guardian = $invitation->guardian;

        if (! $guardian instanceof Guardian) {
            abort(404);
        }

        return $guardian;
    }

    /**
     * Stage the transient one-time activation URL modal for immediate display and 1-click copy.
     */
    private function presentActivationLinkModal(
        string $guardianName,
        Invitation $invitation,
        string $activationUrl,
        bool $isRecovery,
    ): void {
        $this->resetActivationLinkModal();
        $this->generatedActivationUrl = $activationUrl;
        $this->activationLinkGuardianName = $guardianName;
        $this->activationLinkMaskedMobile = $invitation->maskedMobile();
        $this->activationLinkExpiresAtLabel = $invitation->expires_at !== null
            ? IndianDate::formatDateTime($invitation->expires_at).' IST'
            : '';
        $this->activationLinkIsRecovery = $isRecovery;
        $this->showActivationLinkModal = true;
    }

    /**
     * Surface a danger toast for the first validation message thrown by a portal action.
     */
    private function toastValidationError(ValidationException $exception, string $fallback): void
    {
        $message = $exception->validator->errors()->first();
        Flux::toast(variant: 'danger', text: $message !== '' ? $message : $fallback);
    }

    /**
     * Invalidate request-scoped student and permission caches so re-render reflects fresh state.
     */
    private function clearComputedCaches(): void
    {
        unset($this->student, $this->canManage);
    }
}
