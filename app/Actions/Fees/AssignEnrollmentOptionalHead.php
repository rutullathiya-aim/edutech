<?php

namespace App\Actions\Fees;

use App\Actions\Fees\Concerns\AuthorizesLockedFeeActions;
use App\Models\AcademicYear;
use App\Models\Enrollment;
use App\Models\EnrollmentOptionalHead;
use App\Models\FeeHead;
use App\Models\User;
use App\Support\Money;
use App\Tenant\CurrentSchool;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class AssignEnrollmentOptionalHead
{
    use AuthorizesLockedFeeActions;

    /**
     * Opt an enrollment into an optional fee head, with an optional per-instalment amount override in paise.
     */
    public function handle(
        User $actor,
        Enrollment $enrollment,
        FeeHead $feeHead,
        ?int $amountPaise = null,
    ): EnrollmentOptionalHead {
        $school = CurrentSchool::getOrFail();

        if ($enrollment->school_id !== $school->id) {
            throw (new ModelNotFoundException)->setModel(Enrollment::class, [$enrollment->id]);
        }

        if ($feeHead->school_id !== $school->id) {
            throw (new ModelNotFoundException)->setModel(FeeHead::class, [$feeHead->id]);
        }

        Gate::forUser($actor)->authorize('create', EnrollmentOptionalHead::class);

        Validator::make(
            ['amount_paise' => $amountPaise],
            ['amount_paise' => ['bail', 'nullable', 'integer', 'min:1', 'max:'.Money::MAX_LINE_PAISE]],
            [
                'amount_paise.min' => __('Override amount must be greater than zero, or leave empty to use the class structure amount.'),
                'amount_paise.max' => __('Override amount cannot exceed :max.', ['max' => Money::format(Money::MAX_LINE_PAISE)]),
            ],
        )->validate();

        $academicYearId = Enrollment::query()
            ->whereKey($enrollment->id)
            ->value('academic_year_id');

        if (! is_string($academicYearId)) {
            throw (new ModelNotFoundException)->setModel(Enrollment::class, [$enrollment->id]);
        }

        return DB::transaction(function () use ($actor, $school, $academicYearId, $enrollment, $feeHead, $amountPaise): EnrollmentOptionalHead {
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

            $existing = EnrollmentOptionalHead::query()
                ->where('enrollment_id', $lockedEnrollment->id)
                ->where('fee_head_id', $lockedHead->id)
                ->lockForUpdate()
                ->first();

            $ability = $existing instanceof EnrollmentOptionalHead ? 'update' : 'create';
            $this->authorizeLockedActor($actor, $school->id, $ability, $existing ?? EnrollmentOptionalHead::class);

            if ($lockedYear->isClosed()) {
                throw ValidationException::withMessages([
                    'academic_year_id' => __('Cannot modify optional fee heads in a closed academic year.'),
                ]);
            }

            if (! $lockedHead->is_optional) {
                throw ValidationException::withMessages([
                    'fee_head_id' => __('Only optional fee heads can be assigned individually to students.'),
                ]);
            }

            if (! $existing instanceof EnrollmentOptionalHead && ! $lockedHead->is_active) {
                throw ValidationException::withMessages([
                    'fee_head_id' => __('Inactive fee heads cannot be assigned.'),
                ]);
            }

            if ($existing instanceof EnrollmentOptionalHead) {
                $oldAmount = $existing->amount_paise;

                if ($oldAmount === $amountPaise) {
                    return $existing;
                }

                $existing->amount_paise = $amountPaise;
                $existing->save();

                activity('fee_setup')
                    ->causedBy($actor)
                    ->performedOn($existing)
                    ->event('enrollment_optional_head_updated')
                    ->withProperties([
                        'enrollment_id' => $lockedEnrollment->id,
                        'student_id' => $lockedEnrollment->student_id,
                        'academic_year_id' => $lockedYear->id,
                        'fee_head_id' => $lockedHead->id,
                        'fee_head_name' => $lockedHead->name,
                        'old_amount_paise' => $oldAmount,
                        'amount_paise' => $amountPaise,
                    ])
                    ->log('Optional fee head override updated');

                return $existing->refresh();
            }

            $created = EnrollmentOptionalHead::create([
                'enrollment_id' => $lockedEnrollment->id,
                'fee_head_id' => $lockedHead->id,
                'amount_paise' => $amountPaise,
            ]);

            activity('fee_setup')
                ->causedBy($actor)
                ->performedOn($created)
                ->event('enrollment_optional_head_assigned')
                ->withProperties([
                    'enrollment_id' => $lockedEnrollment->id,
                    'student_id' => $lockedEnrollment->student_id,
                    'academic_year_id' => $lockedYear->id,
                    'fee_head_id' => $lockedHead->id,
                    'fee_head_name' => $lockedHead->name,
                    'amount_paise' => $amountPaise,
                ])
                ->log('Optional fee head assigned to student');

            return $created;
        }, self::TRANSACTION_ATTEMPTS);
    }
}
