<?php

namespace App\Actions\Fees;

use App\Actions\Fees\Concerns\AuthorizesLockedFeeActions;
use App\Enums\LateFeeMode;
use App\Models\AcademicYear;
use App\Models\FeeInstallment;
use App\Models\User;
use App\Support\Money;
use App\Support\Spreadsheet;
use App\Tenant\CurrentSchool;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class SaveFeeInstallment
{
    use AuthorizesLockedFeeActions;

    /**
     * Create or update a billing instalment ensuring open year, within-year due date, and strictly increasing dates by sort_order.
     *
     * Updates require the `expectedVersion` token read when the edit started, so concurrent edits are never silently overwritten.
     */
    public function handle(
        User $actor,
        AcademicYear $academicYear,
        string $name,
        CarbonInterface|string $dueDate,
        int $graceDays,
        int $lateFeePaise,
        int $sortOrder,
        ?FeeInstallment $existing = null,
        ?string $expectedVersion = null,
        LateFeeMode $lateFeeMode = LateFeeMode::Flat,
        ?int $lateFeeCapPaise = null,
    ): FeeInstallment {
        $school = CurrentSchool::getOrFail();

        if ($academicYear->school_id !== $school->id) {
            throw (new ModelNotFoundException)->setModel(AcademicYear::class, [$academicYear->id]);
        }

        if (
            $existing instanceof FeeInstallment
            && ($existing->school_id !== $school->id || $existing->academic_year_id !== $academicYear->id)
        ) {
            throw (new ModelNotFoundException)->setModel(FeeInstallment::class, [$existing->id]);
        }

        $ability = $existing instanceof FeeInstallment ? 'update' : 'create';
        Gate::forUser($actor)->authorize($ability, $existing ?? FeeInstallment::class);

        $trimmedName = trim($name);
        $rawDate = $dueDate instanceof CarbonInterface ? $dueDate->format('Y-m-d') : trim($dueDate);

        Validator::make(
            [
                'name' => $trimmedName,
                'due_date' => $rawDate,
                'grace_days' => $graceDays,
                'late_fee_paise' => $lateFeePaise,
                'late_fee_cap_paise' => $lateFeeCapPaise,
                'sort_order' => $sortOrder,
            ],
            [
                'name' => ['bail', 'required', 'string', 'max:60'],
                'due_date' => ['bail', 'required', 'date_format:Y-m-d'],
                'grace_days' => ['bail', 'integer', 'min:0', 'max:365'],
                'late_fee_paise' => ['bail', 'integer', 'min:0', 'max:'.Money::MAX_LINE_PAISE],
                'late_fee_cap_paise' => ['bail', 'nullable', 'integer', 'min:1', 'max:'.Money::MAX_LINE_PAISE],
                'sort_order' => ['bail', 'integer', 'min:1', 'max:65535'],
            ],
            [
                'name.required' => __('Please enter an instalment name.'),
                'name.max' => __('Instalment name may not exceed 60 characters.'),
                'due_date.required' => __('Please enter a due date.'),
                'due_date.date_format' => __('Please enter a valid due date in YYYY-MM-DD format.'),
                'grace_days.min' => __('Grace days cannot be negative.'),
                'grace_days.max' => __('Grace days may not exceed 365.'),
                'late_fee_paise.min' => __('Late fee cannot be negative.'),
                'late_fee_paise.max' => __('Late fee cannot exceed :max.', ['max' => Money::format(Money::MAX_LINE_PAISE)]),
                'late_fee_cap_paise.min' => __('The late fee cap must be more than zero, or left empty for no cap.'),
                'late_fee_cap_paise.max' => __('The late fee cap cannot exceed :max.', ['max' => Money::format(Money::MAX_LINE_PAISE)]),
                'sort_order.min' => __('Sort order must be at least 1.'),
            ],
        )->validate();

        if (Spreadsheet::startsWithDisallowedFormulaCharacter($trimmedName)) {
            throw ValidationException::withMessages([
                'name' => __('Instalment name cannot start with = or @.'),
            ]);
        }

        $parsedDueDate = CarbonImmutable::createFromFormat('!Y-m-d', $rawDate);

        if (! $parsedDueDate instanceof CarbonImmutable || $parsedDueDate->toDateString() !== $rawDate) {
            throw ValidationException::withMessages([
                'due_date' => __('Please enter a valid due date in YYYY-MM-DD format.'),
            ]);
        }

        if ($lateFeeMode === LateFeeMode::Flat || $lateFeePaise === 0) {
            $lateFeeCapPaise = null;
        } elseif ($lateFeeCapPaise !== null && $lateFeeCapPaise < $lateFeePaise) {
            throw ValidationException::withMessages([
                'late_fee_cap_paise' => __('The late fee cap cannot be less than one day\'s or one month\'s late fee.'),
            ]);
        }

        $dueDateStr = $parsedDueDate->toDateString();

        return DB::transaction(function () use (
            $actor,
            $school,
            $academicYear,
            $trimmedName,
            $parsedDueDate,
            $dueDateStr,
            $graceDays,
            $lateFeePaise,
            $sortOrder,
            $existing,
            $ability,
            $expectedVersion,
            $lateFeeMode,
            $lateFeeCapPaise,
        ): FeeInstallment {
            $lockedYear = AcademicYear::query()
                ->where('school_id', $school->id)
                ->whereKey($academicYear->id)
                ->lockForUpdate()
                ->firstOrFail();

            $yearInstallments = FeeInstallment::query()
                ->where('academic_year_id', $lockedYear->id)
                ->orderBy('sort_order')
                ->lockForUpdate()
                ->get();

            $lockedInstallment = $existing instanceof FeeInstallment
                ? $yearInstallments->firstWhere('id', $existing->id)
                : null;

            if ($existing instanceof FeeInstallment && ! $lockedInstallment instanceof FeeInstallment) {
                throw (new ModelNotFoundException)->setModel(FeeInstallment::class, [$existing->id]);
            }

            $this->authorizeLockedActor($actor, $school->id, $ability, $lockedInstallment ?? FeeInstallment::class);

            if ($lockedYear->isClosed()) {
                throw ValidationException::withMessages([
                    'academic_year_id' => __('Cannot modify instalments in a closed academic year.'),
                ]);
            }

            if ($lockedInstallment instanceof FeeInstallment) {
                $this->ensureExpectedVersion(
                    $lockedInstallment->versionToken(),
                    $expectedVersion,
                    'fee_installment',
                    __('This instalment was updated in another session. Reopen the modal and try again.'),
                );
            }

            if ($lockedInstallment instanceof FeeInstallment) {
                $dueDateChanged = $lockedInstallment->due_date->toDateString() !== $dueDateStr;
                $sortOrderChanged = $lockedInstallment->sort_order !== $sortOrder;

                if (($dueDateChanged || $sortOrderChanged) && $lockedInstallment->feeCharges()->exists()) {
                    $freezeErrors = [];

                    if ($dueDateChanged) {
                        $freezeErrors['due_date'] = __('Due date cannot be changed once fee charges exist for this instalment.');
                    }

                    if ($sortOrderChanged) {
                        $freezeErrors['sort_order'] = __('Sort order cannot be changed once fee charges exist for this instalment.');
                    }

                    throw ValidationException::withMessages($freezeErrors);
                }
            }

            if (
                $parsedDueDate->lessThan($lockedYear->starts_on->startOfDay())
                || $parsedDueDate->greaterThan($lockedYear->ends_on->startOfDay())
            ) {
                throw ValidationException::withMessages([
                    'due_date' => __('Instalment due date must fall between :start and :end for :year.', [
                        'start' => $lockedYear->starts_on->format('d/m/Y'),
                        'end' => $lockedYear->ends_on->format('d/m/Y'),
                        'year' => $lockedYear->name,
                    ]),
                ]);
            }

            $others = $yearInstallments->reject(
                static fn (FeeInstallment $row): bool => $lockedInstallment instanceof FeeInstallment && $row->id === $lockedInstallment->id,
            );

            if ($others->contains(static fn (FeeInstallment $row): bool => mb_strtolower($row->name) === mb_strtolower($trimmedName))) {
                throw ValidationException::withMessages([
                    'name' => __('An instalment with this name already exists in this academic year.'),
                ]);
            }

            if ($others->contains(static fn (FeeInstallment $row): bool => $row->sort_order === $sortOrder)) {
                throw ValidationException::withMessages([
                    'sort_order' => __('Another instalment in this year already uses that sort order.'),
                ]);
            }

            /** @var list<array{sort_order: int, due_date: string, name: string}> $timeline */
            $timeline = [];

            foreach ($others as $other) {
                $timeline[] = [
                    'sort_order' => $other->sort_order,
                    'due_date' => $other->due_date->toDateString(),
                    'name' => $other->name,
                ];
            }

            $timeline[] = [
                'sort_order' => $sortOrder,
                'due_date' => $dueDateStr,
                'name' => $trimmedName,
            ];

            usort($timeline, static fn (array $a, array $b): int => $a['sort_order'] <=> $b['sort_order']);

            $count = count($timeline);

            for ($i = 1; $i < $count; $i++) {
                $prev = $timeline[$i - 1];
                $curr = $timeline[$i];

                if ($curr['due_date'] <= $prev['due_date']) {
                    throw ValidationException::withMessages([
                        'due_date' => __('Due dates must be strictly increasing by sort order (:curr must be after :prev).', [
                            'curr' => $curr['name'],
                            'prev' => $prev['name'],
                        ]),
                    ]);
                }
            }

            if ($lockedInstallment instanceof FeeInstallment) {
                $oldValues = [
                    'name' => $lockedInstallment->name,
                    'due_date' => $lockedInstallment->due_date->toDateString(),
                    'grace_days' => $lockedInstallment->grace_days,
                    'late_fee_paise' => $lockedInstallment->late_fee_paise,
                    'late_fee_mode' => $lockedInstallment->late_fee_mode->value,
                    'late_fee_cap_paise' => $lockedInstallment->late_fee_cap_paise,
                    'sort_order' => $lockedInstallment->sort_order,
                ];

                $lockedInstallment->fill([
                    'name' => $trimmedName,
                    'due_date' => $dueDateStr,
                    'grace_days' => $graceDays,
                    'late_fee_paise' => $lateFeePaise,
                    'late_fee_mode' => $lateFeeMode,
                    'late_fee_cap_paise' => $lateFeeCapPaise,
                    'sort_order' => $sortOrder,
                ]);

                if (! $lockedInstallment->isDirty()) {
                    return $lockedInstallment;
                }

                $lockedInstallment->save();

                activity('fee_setup')
                    ->causedBy($actor)
                    ->performedOn($lockedInstallment)
                    ->event('fee_installment_updated')
                    ->withProperties([
                        'academic_year_id' => $lockedYear->id,
                        'old' => $oldValues,
                        'attributes' => [
                            'name' => $lockedInstallment->name,
                            'due_date' => $lockedInstallment->due_date->toDateString(),
                            'grace_days' => $lockedInstallment->grace_days,
                            'late_fee_paise' => $lockedInstallment->late_fee_paise,
                            'late_fee_mode' => $lockedInstallment->late_fee_mode->value,
                            'late_fee_cap_paise' => $lockedInstallment->late_fee_cap_paise,
                            'sort_order' => $lockedInstallment->sort_order,
                        ],
                    ])
                    ->log('Fee instalment updated');

                return $lockedInstallment->refresh();
            }

            $installment = FeeInstallment::create([
                'academic_year_id' => $lockedYear->id,
                'name' => $trimmedName,
                'due_date' => $dueDateStr,
                'grace_days' => $graceDays,
                'late_fee_paise' => $lateFeePaise,
                'late_fee_mode' => $lateFeeMode,
                'late_fee_cap_paise' => $lateFeeCapPaise,
                'sort_order' => $sortOrder,
            ]);

            activity('fee_setup')
                ->causedBy($actor)
                ->performedOn($installment)
                ->event('fee_installment_created')
                ->withProperties([
                    'academic_year_id' => $lockedYear->id,
                    'name' => $installment->name,
                    'due_date' => $installment->due_date->toDateString(),
                    'grace_days' => $installment->grace_days,
                    'late_fee_paise' => $installment->late_fee_paise,
                    'late_fee_mode' => $installment->late_fee_mode->value,
                    'late_fee_cap_paise' => $installment->late_fee_cap_paise,
                    'sort_order' => $installment->sort_order,
                ])
                ->log('Fee instalment created');

            return $installment->refresh();
        }, self::TRANSACTION_ATTEMPTS);
    }
}
