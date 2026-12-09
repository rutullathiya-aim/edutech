<?php

namespace App\Actions\Fees;

use App\Actions\Fees\Concerns\AuthorizesLockedFeeActions;
use App\Actions\Students\Import\StudentImportColumns;
use App\Enums\FeeChargeKind;
use App\Models\AcademicYear;
use App\Models\Enrollment;
use App\Models\FeeCharge;
use App\Models\FeeHead;
use App\Models\User;
use App\Support\Money;
use App\Tenant\CurrentSchool;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class AddManualCharge
{
    use AuthorizesLockedFeeActions;

    /**
     * Add an ad-hoc manual fee charge onto an enrollment inside a year-first locked transaction.
     */
    public function handle(
        User $actor,
        Enrollment $enrollment,
        FeeHead $feeHead,
        int $amountPaise,
        CarbonInterface|string $dueDate,
        string $description,
    ): FeeCharge {
        $school = CurrentSchool::getOrFail();

        if ($enrollment->school_id !== $school->id) {
            throw (new ModelNotFoundException)->setModel(Enrollment::class, [$enrollment->id]);
        }

        if ($feeHead->school_id !== $school->id) {
            throw (new ModelNotFoundException)->setModel(FeeHead::class, [$feeHead->id]);
        }

        Gate::forUser($actor)->authorize('create', FeeCharge::class);

        $rawDueDate = $dueDate instanceof CarbonInterface ? $dueDate->toDateString() : trim($dueDate);
        $trimmedDescription = trim($description);

        Validator::make(
            [
                'amount_paise' => $amountPaise,
                'due_date' => $rawDueDate,
                'description' => $trimmedDescription,
            ],
            [
                'amount_paise' => ['bail', 'required', 'integer', 'min:1', 'max:'.Money::MAX_LINE_PAISE],
                'due_date' => ['bail', 'required', 'date_format:Y-m-d'],
                'description' => ['bail', 'required', 'string', 'max:150'],
            ],
            [
                'amount_paise.min' => __('Charge amount must be greater than zero.'),
                'amount_paise.max' => __('Charge amount cannot exceed :max.', ['max' => Money::format(Money::MAX_LINE_PAISE)]),
                'due_date.required' => __('Please enter a due date.'),
                'due_date.date_format' => __('Due date must be in YYYY-MM-DD format.'),
                'description.required' => __('Please enter a description for this charge.'),
                'description.max' => __('Description may not exceed 150 characters.'),
            ],
        )->validate();

        if (StudentImportColumns::startsWithDisallowedFormulaCharacter($trimmedDescription)) {
            throw ValidationException::withMessages([
                'description' => __('Description cannot start with = or @.'),
            ]);
        }

        $parsedDueDate = CarbonImmutable::createFromFormat('!Y-m-d', $rawDueDate);

        if (! $parsedDueDate instanceof CarbonImmutable || $parsedDueDate->toDateString() !== $rawDueDate) {
            throw ValidationException::withMessages([
                'due_date' => __('Please enter a valid due date.'),
            ]);
        }

        $academicYearId = Enrollment::query()
            ->whereKey($enrollment->id)
            ->value('academic_year_id');

        if (! is_string($academicYearId)) {
            throw (new ModelNotFoundException)->setModel(Enrollment::class, [$enrollment->id]);
        }

        return DB::transaction(function () use (
            $actor,
            $school,
            $academicYearId,
            $enrollment,
            $feeHead,
            $amountPaise,
            $rawDueDate,
            $trimmedDescription,
        ): FeeCharge {
            $lockedYear = AcademicYear::query()
                ->where('school_id', $school->id)
                ->whereKey($academicYearId)
                ->lockForUpdate()
                ->firstOrFail();

            $lockedEnrollment = Enrollment::query()
                ->where('academic_year_id', $lockedYear->id)
                ->whereKey($enrollment->id)
                ->lockForUpdate()
                ->firstOrFail();

            $lockedHead = FeeHead::query()
                ->whereKey($feeHead->id)
                ->lockForUpdate()
                ->firstOrFail();

            $this->authorizeLockedActor($actor, $school->id, 'create', FeeCharge::class);

            if ($lockedYear->isClosed()) {
                throw ValidationException::withMessages([
                    'academic_year_id' => __('Cannot add manual charges in a closed academic year.'),
                ]);
            }

            if (! $lockedHead->is_active) {
                throw ValidationException::withMessages([
                    'fee_head_id' => __('Inactive fee heads cannot be used for new manual charges.'),
                ]);
            }

            $charge = FeeCharge::create([
                'academic_year_id' => $lockedYear->id,
                'enrollment_id' => $lockedEnrollment->id,
                'fee_head_id' => $lockedHead->id,
                'fee_installment_id' => null,
                'kind' => FeeChargeKind::Manual,
                'amount_paise' => $amountPaise,
                'concession_paise' => 0,
                'paid_paise' => 0,
                'due_date' => $rawDueDate,
                'description' => $trimmedDescription,
                'created_by' => $actor->id,
            ]);

            activity('fee_charge')
                ->causedBy($actor)
                ->performedOn($charge)
                ->event('manual_charge_added')
                ->withProperties([
                    'fee_charge_id' => $charge->id,
                    'enrollment_id' => $lockedEnrollment->id,
                    'student_id' => $lockedEnrollment->student_id,
                    'academic_year_id' => $lockedYear->id,
                    'fee_head_id' => $lockedHead->id,
                    'fee_head_name' => $lockedHead->name,
                    'amount_paise' => $charge->amount_paise,
                    'due_date' => $rawDueDate,
                    'description' => $trimmedDescription,
                ])
                ->log(sprintf('Manual charge added (%s)', Money::format($charge->amount_paise)));

            return $charge->refresh();
        }, self::TRANSACTION_ATTEMPTS);
    }
}
