<?php

namespace App\Livewire\Fees\Setup;

use App\Actions\Fees\Data\GenerateFeeChargesResult;
use App\Actions\Fees\GenerateFeeCharges;
use App\Models\AcademicYear;
use App\Models\FeeCharge;
use App\Models\SchoolClass;
use App\Models\User;
use Flux\Flux;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;

/**
 * Preview-then-confirm modal that creates and syncs student fee charges for an academic year, embedded by the Fee structure tab.
 *
 * @property-read GenerateFeeChargesResult|null $preview
 */
class GenerateChargesModal extends Component
{
    /**
     * Browser event that opens the modal, with `academicYearId` and an optional `classId` parameter.
     */
    public const string OPEN_EVENT = 'open-fee-charges-generate';

    /** Server-locked ULID of the academic year to generate charges for. */
    #[Locked]
    public ?string $academicYearId = null;

    /** Server-locked academic year name shown in the modal subheading. */
    #[Locked]
    public ?string $academicYearName = null;

    /** Server-locked ULID of the class selected on the structure tab, offered as a narrower scope. */
    #[Locked]
    public ?string $classId = null;

    /** Server-locked class name shown in the scope picker. */
    #[Locked]
    public ?string $className = null;

    /** Generation scope: "all" classes or the selected "class". Not locked because it is bound with wire:model.live. */
    public mixed $scope = 'all';

    /** Whether the modal is visible. Not locked because it is bound with wire:model on <flux:modal>. */
    public bool $showModal = false;

    /**
     * Re-authorize charge generation on every Livewire request.
     */
    public function boot(): void
    {
        $this->authorize('create', FeeCharge::class);
    }

    /**
     * Clear the modal when it closes, or block a tampered client open that has no target year.
     */
    public function updatedShowModal(mixed $value): void
    {
        if ($value !== true || $this->academicYearId === null) {
            $this->resetModal();
        }
    }

    /**
     * Keep the scope to a supported value and refresh the preview.
     */
    public function updatedScope(): void
    {
        if ($this->scope !== 'class' || $this->classId === null) {
            $this->scope = 'all';
        }

        unset($this->preview);
    }

    /**
     * Open the preview for an open academic year of the current school.
     */
    #[On(self::OPEN_EVENT)]
    public function openModal(mixed $academicYearId, mixed $classId = null): void
    {
        $academicYear = $this->findAcademicYearOrFail($academicYearId);
        $schoolClass = $classId !== null ? $this->findClassOrFail($classId) : null;

        $this->resetModal();

        if ($academicYear->isClosed()) {
            Flux::toast(variant: 'danger', text: __('Charges cannot be generated in a closed academic year.'));

            return;
        }

        $this->academicYearId = $academicYear->id;
        $this->academicYearName = $academicYear->name;
        $this->classId = $schoolClass?->id;
        $this->className = $schoolClass?->name;
        $this->showModal = true;
    }

    /**
     * Create missing charges and sync unpaid charges for the chosen scope.
     */
    public function confirm(GenerateFeeCharges $generateFeeCharges): void
    {
        $actor = $this->actor();

        if ($this->academicYearId === null) {
            $this->resetModal();

            return;
        }

        try {
            $academicYear = $this->findAcademicYearOrFail($this->academicYearId);
            $schoolClass = $this->scope === 'class' && $this->classId !== null ? $this->findClassOrFail($this->classId) : null;
            $result = $generateFeeCharges->handle($actor, $academicYear, $schoolClass);
        } catch (AuthorizationException) {
            $this->closeWithError(__('You no longer have permission to generate fee charges.'));

            return;
        } catch (ModelNotFoundException) {
            $this->closeWithError(__('The selected academic year or class no longer exists.'));

            return;
        } catch (ValidationException $exception) {
            $message = collect($exception->errors())->flatten()->first();
            $this->closeWithError(is_string($message) ? $message : __('Unable to generate fee charges.'));

            return;
        }

        $this->resetModal();

        if (! $result->hasChanges()) {
            Flux::toast(
                variant: $result->chargesSkippedPaid > 0 ? 'warning' : null,
                text: $result->chargesSkippedPaid > 0
                    ? __('No unpaid charges changed; :count paid charge(s) were left untouched.', ['count' => $result->chargesSkippedPaid])
                    : __('Fee charges are already in sync — no changes needed.'),
            );

            return;
        }

        Flux::toast(
            variant: 'success',
            text: __('Synced charges (:summary) for :students students.', [
                'summary' => $result->summaryText(includeSkippedPaid: true),
                'students' => $result->studentsAffected,
            ]),
        );
    }

    /**
     * Preview what generation would change for the chosen scope without writing rows.
     */
    #[Computed]
    public function preview(): ?GenerateFeeChargesResult
    {
        if (! $this->showModal || $this->academicYearId === null) {
            return null;
        }

        $academicYear = $this->findAcademicYearOrFail($this->academicYearId);
        $schoolClass = $this->scope === 'class' && $this->classId !== null ? $this->findClassOrFail($this->classId) : null;

        return app(GenerateFeeCharges::class)->preview($this->actor(), $academicYear, $schoolClass);
    }

    /**
     * Render the charge generation modal.
     */
    public function render(): View
    {
        return view('livewire.fees.setup.generate-charges-modal');
    }

    /**
     * Clear the target and scope and close the modal.
     */
    private function resetModal(): void
    {
        $this->reset(['academicYearId', 'academicYearName', 'classId', 'className', 'scope']);
        $this->showModal = false;
        unset($this->preview);
    }

    /**
     * Close the modal and explain why generation could not continue.
     */
    private function closeWithError(string $message): void
    {
        $this->resetModal();
        Flux::toast(variant: 'danger', text: $message);
    }

    /**
     * Resolve the signed-in user or abort.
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
     * Resolve an academic year of the current school or abort cleanly for tampered input.
     *
     * @throws ModelNotFoundException<AcademicYear>
     */
    private function findAcademicYearOrFail(mixed $academicYearId): AcademicYear
    {
        if (! is_string($academicYearId) || ! Str::isUlid($academicYearId)) {
            abort(404);
        }

        return AcademicYear::query()->findOrFail($academicYearId);
    }

    /**
     * Resolve a class of the current school or abort cleanly for tampered input.
     *
     * @throws ModelNotFoundException<SchoolClass>
     */
    private function findClassOrFail(mixed $classId): SchoolClass
    {
        if (! is_string($classId) || ! Str::isUlid($classId)) {
            abort(404);
        }

        return SchoolClass::query()->findOrFail($classId);
    }
}
