<?php

namespace App\Livewire\Fees;

use App\Actions\Fees\SaveOpeningBalances;
use App\Livewire\Fees\Setup\Concerns\SelectsFeeAcademicYear;
use App\Models\Enrollment;
use App\Models\FeeCharge;
use App\Models\FeeHead;
use App\Models\Section;
use App\Models\User;
use App\Support\Money;
use Flux\Flux;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * Enter the dues students brought from before the school used this system, one section and one fee head at a time.
 *
 * @property-read Collection<int, Section> $sections
 * @property-read Collection<int, FeeHead> $feeHeads
 * @property-read Section|null $selectedSection
 * @property-read FeeHead|null $selectedFeeHead
 * @property-read Collection<int, Enrollment> $students
 * @property-read Collection<string, FeeCharge> $openingCharges
 */
#[Title('Opening balances')]
class OpeningBalances extends Component
{
    use SelectsFeeAcademicYear;

    /** Selected section ULID. Not locked because it is bound with wire:model.live. */
    #[Url(as: 'section', except: '')]
    public mixed $sectionId = '';

    /** Selected fee head ULID. Not locked because it is bound with wire:model.live. */
    #[Url(as: 'head', except: '')]
    public mixed $feeHeadId = '';

    /** Rupee amounts keyed by enrollment ULID. Not locked because the cells are bound with wire:model. */
    public mixed $amounts = [];

    /** Server-locked version token of the opening balances the amounts were loaded from. */
    #[Locked]
    public string $version = '';

    /**
     * Re-authorize raising charges on every Livewire request.
     */
    public function boot(): void
    {
        $this->authorize('create', FeeCharge::class);
    }

    /**
     * Select a valid year, section, and fee head, then load the saved opening balances.
     */
    public function mount(): void
    {
        $this->normalizeAcademicYearId();
        $this->normalizeSectionId();
        $this->normalizeFeeHeadId();
        $this->loadAmounts();
    }

    /**
     * Reload the grid for the first section of a newly chosen year.
     */
    public function updatedAcademicYearId(): void
    {
        $this->normalizeAcademicYearId();
        unset($this->sections, $this->selectedSection);
        $this->sectionId = '';
        $this->normalizeSectionId();
        $this->loadAmounts();
    }

    /**
     * Reload the grid for a newly chosen section.
     */
    public function updatedSectionId(): void
    {
        $this->normalizeSectionId();
        $this->loadAmounts();
    }

    /**
     * Reload the grid for a newly chosen fee head.
     */
    public function updatedFeeHeadId(): void
    {
        $this->normalizeFeeHeadId();
        $this->loadAmounts();
    }

    /**
     * Save the section's opening balances, reloading the latest ones when they changed in another session.
     */
    public function save(SaveOpeningBalances $saveOpeningBalances): void
    {
        $actor = auth()->user();

        if (! $actor instanceof User) {
            abort(403);
        }

        $section = $this->selectedSection;
        $feeHead = $this->selectedFeeHead;

        if (! $section instanceof Section || ! $feeHead instanceof FeeHead) {
            Flux::toast(variant: 'danger', text: __('Choose a section and a fee head first.'));

            return;
        }

        $this->resetValidation();

        try {
            $result = $saveOpeningBalances->handle($actor, $section, $feeHead, $this->amounts, $this->version);
        } catch (ValidationException $exception) {
            $errors = $exception->errors();
            $conflictMessage = $errors['opening_balances'][0] ?? $errors['academic_year_id'][0] ?? $errors['fee_head_id'][0] ?? null;

            if (is_string($conflictMessage)) {
                unset($this->feeHeads, $this->selectedFeeHead);
                $this->clearAcademicYearSelectorCaches();
                $this->loadAmounts();
                Flux::toast(variant: 'danger', text: $conflictMessage);

                return;
            }

            throw $exception;
        }

        $this->loadAmounts();

        if (! $result->hasChanges()) {
            Flux::toast(text: __('No opening balances changed.'));

            return;
        }

        Flux::toast(variant: 'success', text: __('Opening balances saved: :added added, :changed changed, :cleared cleared.', [
            'added' => $result->added,
            'changed' => $result->changed,
            'cleared' => $result->cleared,
        ]));
    }

    /**
     * List the selected year's sections in class order.
     *
     * @return Collection<int, Section>
     */
    #[Computed]
    public function sections(): Collection
    {
        $year = $this->selectedAcademicYear;

        if ($year === null) {
            return new Collection;
        }

        return Section::query()
            ->select(['sections.id', 'sections.school_id', 'sections.academic_year_id', 'sections.class_id', 'sections.name'])
            ->join('classes', static function ($join): void {
                $join->on('classes.id', '=', 'sections.class_id')
                    ->on('classes.school_id', '=', 'sections.school_id');
            })
            ->where('sections.academic_year_id', $year->id)
            ->with('schoolClass:id,school_id,name,sort_order')
            ->orderBy('classes.sort_order')
            ->orderBy('classes.name')
            ->orderBy('sections.name')
            ->get();
    }

    /**
     * List the active fee heads an opening balance can be entered under.
     *
     * @return Collection<int, FeeHead>
     */
    #[Computed]
    public function feeHeads(): Collection
    {
        return FeeHead::query()
            ->active()
            ->ordered()
            ->get(['id', 'school_id', 'name', 'code', 'sort_order']);
    }

    /**
     * Get the chosen section, or null when the year has none.
     */
    #[Computed]
    public function selectedSection(): ?Section
    {
        return $this->sections->firstWhere('id', $this->sectionId);
    }

    /**
     * Get the chosen fee head, or null when the school has no active head.
     */
    #[Computed]
    public function selectedFeeHead(): ?FeeHead
    {
        return $this->feeHeads->firstWhere('id', $this->feeHeadId);
    }

    /**
     * List the section's students in roll number order, students who left included.
     *
     * @return Collection<int, Enrollment>
     */
    #[Computed]
    public function students(): Collection
    {
        $section = $this->selectedSection;

        if (! $section instanceof Section) {
            return new Collection;
        }

        return Enrollment::query()
            ->select('enrollments.*')
            ->join('students', static function ($join): void {
                $join->on('students.id', '=', 'enrollments.student_id')
                    ->on('students.school_id', '=', 'enrollments.school_id');
            })
            ->where('enrollments.section_id', $section->id)
            ->with('student:id,school_id,name,admission_no,photo_path')
            ->orderByRaw('enrollments.roll_number IS NULL')
            ->orderBy('enrollments.roll_number')
            ->orderBy('students.name')
            ->get();
    }

    /**
     * Get the saved opening balances of the section's students under the chosen fee head, keyed by enrollment.
     *
     * @return Collection<string, FeeCharge>
     */
    #[Computed]
    public function openingCharges(): Collection
    {
        $feeHead = $this->selectedFeeHead;

        if (! $feeHead instanceof FeeHead || $this->students->isEmpty()) {
            return new Collection;
        }

        /** @var list<string> $enrollmentIds */
        $enrollmentIds = array_values($this->students->map(static fn (Enrollment $enrollment): string => $enrollment->id)->all());

        return SaveOpeningBalances::openingChargesQuery($feeHead->school_id, $enrollmentIds, $feeHead->id)
            ->get()
            ->keyBy('enrollment_id');
    }

    /**
     * Render the opening balances page.
     */
    public function render(): View
    {
        return view('livewire.fees.opening-balances');
    }

    /**
     * Keep a section of the selected year, otherwise choose its first section.
     */
    private function normalizeSectionId(): void
    {
        $sectionId = is_string($this->sectionId) ? trim($this->sectionId) : '';

        if (! $this->sections->contains('id', $sectionId)) {
            $firstSection = $this->sections->first();
            $sectionId = $firstSection instanceof Section ? $firstSection->id : '';
        }

        $this->sectionId = $sectionId;
        unset($this->selectedSection);
    }

    /**
     * Keep an active fee head, otherwise choose the first one.
     */
    private function normalizeFeeHeadId(): void
    {
        $feeHeadId = is_string($this->feeHeadId) ? trim($this->feeHeadId) : '';

        if (! $this->feeHeads->contains('id', $feeHeadId)) {
            $firstHead = $this->feeHeads->first();
            $feeHeadId = $firstHead instanceof FeeHead ? $firstHead->id : '';
        }

        $this->feeHeadId = $feeHeadId;
        unset($this->selectedFeeHead);
    }

    /**
     * Fill the amount cells from the saved opening balances and remember their version.
     */
    private function loadAmounts(): void
    {
        $this->resetValidation();
        unset($this->students, $this->openingCharges);

        $amounts = [];

        foreach ($this->students as $enrollment) {
            $charge = $this->openingCharges->get($enrollment->id);
            $amounts[$enrollment->id] = $charge instanceof FeeCharge ? Money::toRupeeInput($charge->amount_paise) : '';
        }

        $this->amounts = $amounts;
        $this->version = SaveOpeningBalances::versionTokenFor($this->openingCharges);
    }
}
