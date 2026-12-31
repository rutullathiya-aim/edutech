<?php

namespace App\Actions\Fees;

use App\Actions\Fees\Concerns\AuthorizesLockedFeeActions;
use App\Actions\Fees\Data\SaveOpeningBalancesResult;
use App\Enums\FeeChargeKind;
use App\Models\AcademicYear;
use App\Models\Enrollment;
use App\Models\FeeCharge;
use App\Models\FeeHead;
use App\Models\Scopes\SchoolScope;
use App\Models\Section;
use App\Models\User;
use App\Support\Money;
use App\Tenant\CurrentSchool;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * Set the dues the students of one section brought from before the school used this system, under one fee head.
 *
 * A student has at most one opening balance per fee head. It is billed as an opening-balance charge due on the first
 * day of the academic year. Changing the amount updates that charge and clearing it cancels the charge. Money already
 * paid against an opening balance stays, so the amount cannot go below it.
 */
class SaveOpeningBalances
{
    use AuthorizesLockedFeeActions;

    public const string STALE_VERSION_MESSAGE = 'These opening balances were changed in another session. The latest amounts are shown; check them and save again.';

    /**
     * The most students one save may touch; a section is far smaller.
     */
    private const int MAX_STUDENTS = 300;

    /**
     * Query the opening balances, not cancelled, that the given enrollments have under one fee head.
     *
     * @param  list<string>  $enrollmentIds
     * @return Builder<FeeCharge>
     */
    public static function openingChargesQuery(string $schoolId, array $enrollmentIds, string $feeHeadId): Builder
    {
        return FeeCharge::query()
            ->withoutGlobalScope(SchoolScope::class)
            ->where('school_id', $schoolId)
            ->whereIn('enrollment_id', $enrollmentIds)
            ->where('fee_head_id', $feeHeadId)
            ->where('kind', FeeChargeKind::OpeningBalance)
            ->whereNull('cancelled_at');
    }

    /**
     * Build the version token of one section's opening balances under one fee head.
     *
     * @param  iterable<FeeCharge>  $openingCharges
     */
    public static function versionTokenFor(iterable $openingCharges): string
    {
        $rows = [];

        foreach ($openingCharges as $charge) {
            $rows[] = [$charge->enrollment_id, $charge->id, $charge->amount_paise, $charge->concession_paise, $charge->paid_paise];
        }

        usort($rows, static fn (array $first, array $second): int => [$first[0], $first[1]] <=> [$second[0], $second[1]]);

        return hash('sha256', json_encode($rows, JSON_THROW_ON_ERROR));
    }

    /**
     * Authorize, lock, and apply the requested opening balances, logging one summary of every change.
     *
     * @param  mixed  $amountsByEnrollment  Map of enrollment ID to the amount in rupees; a blank amount means none.
     *                                      Students left out of the map keep their opening balance.
     *
     * @throws AuthorizationException
     * @throws ValidationException
     */
    public function handle(User $actor, Section $section, FeeHead $feeHead, mixed $amountsByEnrollment, mixed $expectedVersion): SaveOpeningBalancesResult
    {
        $school = CurrentSchool::getOrFail();

        if ($section->school_id !== $school->id) {
            throw (new ModelNotFoundException)->setModel(Section::class, [$section->id]);
        }

        if ($feeHead->school_id !== $school->id) {
            throw (new ModelNotFoundException)->setModel(FeeHead::class, [$feeHead->id]);
        }

        Gate::forUser($actor)->authorize('create', FeeCharge::class);

        $requestedPaise = $this->parseAmounts($amountsByEnrollment);

        return DB::transaction(function () use ($actor, $school, $section, $feeHead, $requestedPaise, $expectedVersion): SaveOpeningBalancesResult {
            $lockedYear = AcademicYear::query()
                ->withoutGlobalScope(SchoolScope::class)
                ->where('school_id', $school->id)
                ->whereKey($section->academic_year_id)
                ->lockForUpdate()
                ->firstOrFail();

            /** @var Collection<string, Enrollment> $enrollments */
            $enrollments = Enrollment::query()
                ->withoutGlobalScope(SchoolScope::class)
                ->where('school_id', $school->id)
                ->where('academic_year_id', $lockedYear->id)
                ->where('section_id', $section->id)
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            $lockedHead = FeeHead::query()
                ->withoutGlobalScope(SchoolScope::class)
                ->where('school_id', $school->id)
                ->whereKey($feeHead->id)
                ->lockForUpdate()
                ->firstOrFail();

            $this->authorizeLockedActor($actor, $school->id, 'create', FeeCharge::class);

            $openingCharges = self::openingChargesQuery($school->id, array_keys($enrollments->all()), $lockedHead->id)
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            $this->ensureExpectedVersion(
                self::versionTokenFor($openingCharges),
                $expectedVersion,
                'opening_balances',
                __(self::STALE_VERSION_MESSAGE),
            );

            if ($lockedYear->isClosed()) {
                throw ValidationException::withMessages([
                    'academic_year_id' => __('This academic year is closed, so its opening balances cannot be changed.'),
                ]);
            }

            if (! $lockedHead->is_active) {
                throw ValidationException::withMessages([
                    'fee_head_id' => __(':head is inactive. Choose another fee head or make it active in Fee setup.', ['head' => $lockedHead->name]),
                ]);
            }

            if (array_diff_key($requestedPaise, $enrollments->all()) !== []) {
                throw ValidationException::withMessages([
                    'opening_balances' => __('The students in this section changed in another session. Reload the page and try again.'),
                ]);
            }

            $chargesByEnrollment = $openingCharges->keyBy('enrollment_id');
            $errors = [];

            /** @var list<array{enrollment: Enrollment, charge: FeeCharge|null, amount_paise: int}> $plan */
            $plan = [];

            foreach ($requestedPaise as $enrollmentId => $amountPaise) {
                /** @var FeeCharge|null $charge */
                $charge = $chargesByEnrollment->get($enrollmentId);

                if ($charge === null ? $amountPaise === 0 : $amountPaise === $charge->amount_paise) {
                    continue;
                }

                $settledPaise = $charge !== null ? $charge->paid_paise + $charge->concession_paise : 0;

                if ($amountPaise < $settledPaise) {
                    $errors["amounts.{$enrollmentId}"] = __(':paid is already paid against this opening balance, so it cannot be less than that.', [
                        'paid' => Money::format($settledPaise),
                    ]);

                    continue;
                }

                $plan[] = [
                    'enrollment' => $enrollments->get($enrollmentId) ?? throw (new ModelNotFoundException)->setModel(Enrollment::class, [$enrollmentId]),
                    'charge' => $charge,
                    'amount_paise' => $amountPaise,
                ];
            }

            if ($errors !== []) {
                throw ValidationException::withMessages($errors);
            }

            return $this->applyPlan($actor, $section, $lockedYear, $lockedHead, $plan);
        }, self::TRANSACTION_ATTEMPTS);
    }

    /**
     * Add, change, and cancel the planned opening balances and log what changed.
     *
     * @param  list<array{enrollment: Enrollment, charge: FeeCharge|null, amount_paise: int}>  $plan
     */
    private function applyPlan(User $actor, Section $section, AcademicYear $lockedYear, FeeHead $lockedHead, array $plan): SaveOpeningBalancesResult
    {
        $added = 0;
        $changed = 0;
        $cleared = 0;

        /** @var list<array{enrollment_id: string, student_id: string, old_amount_paise: int, new_amount_paise: int}> $changes */
        $changes = [];

        foreach ($plan as $step) {
            $charge = $step['charge'];
            $amountPaise = $step['amount_paise'];

            $changes[] = [
                'enrollment_id' => $step['enrollment']->id,
                'student_id' => $step['enrollment']->student_id,
                'old_amount_paise' => $charge !== null ? $charge->amount_paise : 0,
                'new_amount_paise' => $amountPaise,
            ];

            if ($charge === null) {
                FeeCharge::create([
                    'academic_year_id' => $lockedYear->id,
                    'enrollment_id' => $step['enrollment']->id,
                    'fee_head_id' => $lockedHead->id,
                    'fee_installment_id' => null,
                    'kind' => FeeChargeKind::OpeningBalance,
                    'amount_paise' => $amountPaise,
                    'concession_paise' => 0,
                    'paid_paise' => 0,
                    'due_date' => $lockedYear->starts_on->toDateString(),
                    'description' => null,
                    'created_by' => $actor->id,
                ]);
                $added++;

                continue;
            }

            if ($amountPaise === 0) {
                $charge->cancelled_at = now();
                $charge->cancelled_by = $actor->id;
                $charge->cancel_reason = __('Opening balance cleared');
                $charge->save();
                $cleared++;

                continue;
            }

            $charge->amount_paise = $amountPaise;
            $charge->save();
            $changed++;
        }

        if ($changes !== []) {
            activity('fee_charge')
                ->causedBy($actor)
                ->performedOn($section)
                ->event('opening_balances_saved')
                ->withProperties([
                    'section_id' => $section->id,
                    'academic_year_id' => $lockedYear->id,
                    'fee_head_id' => $lockedHead->id,
                    'fee_head_name' => $lockedHead->name,
                    'added' => $added,
                    'changed' => $changed,
                    'cleared' => $cleared,
                    'changes' => $changes,
                ])
                ->log(sprintf('Opening balances saved under %s (%d added, %d changed, %d cleared)', $lockedHead->name, $added, $changed, $cleared));
        }

        return new SaveOpeningBalancesResult(added: $added, changed: $changed, cleared: $cleared);
    }

    /**
     * Read the requested rupee amounts as paise per enrollment, a blank amount being zero.
     *
     * @return array<string, int>
     *
     * @throws ValidationException
     */
    private function parseAmounts(mixed $amountsByEnrollment): array
    {
        $unreadable = ValidationException::withMessages([
            'opening_balances' => __('The opening balances could not be read. Reload the page and try again.'),
        ]);

        if (! is_array($amountsByEnrollment) || count($amountsByEnrollment) > self::MAX_STUDENTS) {
            throw $unreadable;
        }

        $amountsPaise = [];
        $errors = [];

        foreach ($amountsByEnrollment as $enrollmentId => $rawAmount) {
            if (! is_string($enrollmentId) || ! Str::isUlid($enrollmentId) || ! (is_string($rawAmount) || is_int($rawAmount) || $rawAmount === null)) {
                throw $unreadable;
            }

            $amountText = trim((string) $rawAmount);

            if ($amountText === '') {
                $amountsPaise[$enrollmentId] = 0;

                continue;
            }

            try {
                $amountPaise = Money::toPaise($amountText);
            } catch (InvalidArgumentException) {
                $errors["amounts.{$enrollmentId}"] = __('Enter the amount in rupees, like 2500 or 2500.50.');

                continue;
            }

            if ($amountPaise > Money::MAX_LINE_PAISE) {
                $errors["amounts.{$enrollmentId}"] = __('An opening balance cannot be more than :max.', ['max' => Money::format(Money::MAX_LINE_PAISE)]);

                continue;
            }

            $amountsPaise[$enrollmentId] = $amountPaise;
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return $amountsPaise;
    }
}
