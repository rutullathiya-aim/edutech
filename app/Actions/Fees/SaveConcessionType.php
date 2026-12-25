<?php

namespace App\Actions\Fees;

use App\Actions\Fees\Concerns\AuthorizesLockedFeeActions;
use App\Actions\Students\Import\StudentImportColumns;
use App\Enums\ConcessionKind;
use App\Models\ConcessionType;
use App\Models\FeeHead;
use App\Models\School;
use App\Models\User;
use App\Support\Money;
use App\Tenant\CurrentSchool;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class SaveConcessionType
{
    use AuthorizesLockedFeeActions;

    /**
     * Create or update a school-scoped concession type inside a locked transaction.
     *
     * Updates require the `expectedVersion` token read when the edit started, so concurrent edits are never silently overwritten.
     *
     * @param  list<string>  $feeHeadIds
     */
    public function handle(
        User $actor,
        string $name,
        ConcessionKind $kind,
        int $value,
        array $feeHeadIds,
        bool $isActive = true,
        ?ConcessionType $existing = null,
        ?string $expectedVersion = null,
    ): ConcessionType {
        $school = CurrentSchool::getOrFail();

        if ($existing instanceof ConcessionType && $existing->school_id !== $school->id) {
            throw (new ModelNotFoundException)->setModel(ConcessionType::class, [$existing->id]);
        }

        $ability = $existing instanceof ConcessionType ? 'update' : 'create';
        Gate::forUser($actor)->authorize($ability, $existing ?? ConcessionType::class);

        $trimmedName = trim($name);
        $normalizedHeadIds = array_values(array_unique(array_filter(
            array_map(static fn (string $id): string => trim($id), $feeHeadIds),
            static fn (string $id): bool => $id !== '',
        )));
        sort($normalizedHeadIds);

        $maxValue = $kind === ConcessionKind::Percent ? 10_000 : Money::MAX_LINE_PAISE;
        $maxMessage = $kind === ConcessionKind::Percent
            ? __('Percentage concession cannot exceed 100%.')
            : __('Fixed concession cannot exceed :max.', ['max' => Money::format(Money::MAX_LINE_PAISE)]);

        Validator::make(
            [
                'name' => $trimmedName,
                'kind' => $kind->value,
                'value' => $value,
                'fee_head_ids' => $normalizedHeadIds,
            ],
            [
                'name' => ['bail', 'required', 'string', 'max:60'],
                'kind' => ['bail', 'required', Rule::enum(ConcessionKind::class)],
                'value' => ['bail', 'required', 'integer', 'min:1', 'max:'.$maxValue],
                'fee_head_ids' => ['bail', 'required', 'array', 'min:1'],
                'fee_head_ids.*' => ['bail', 'required', 'string'],
            ],
            [
                'name.required' => __('Please enter a concession name.'),
                'name.max' => __('Concession name may not exceed 60 characters.'),
                'value.min' => $kind === ConcessionKind::Percent
                    ? __('Percentage concession must be greater than 0%.')
                    : __('Fixed concession amount must be greater than zero.'),
                'value.max' => $maxMessage,
                'fee_head_ids.required' => __('Select at least one fee head that this concession applies to.'),
                'fee_head_ids.min' => __('Select at least one fee head that this concession applies to.'),
            ],
        )->validate();

        if (StudentImportColumns::startsWithDisallowedFormulaCharacter($trimmedName)) {
            throw ValidationException::withMessages([
                'name' => __('Concession name cannot start with = or @.'),
            ]);
        }

        return DB::transaction(function () use (
            $actor,
            $school,
            $trimmedName,
            $kind,
            $value,
            $normalizedHeadIds,
            $isActive,
            $existing,
            $ability,
            $expectedVersion,
        ): ConcessionType {
            School::query()
                ->whereKey($school->id)
                ->lockForUpdate()
                ->firstOrFail();

            $lockedConcession = $existing instanceof ConcessionType
                ? ConcessionType::query()->whereKey($existing->id)->lockForUpdate()->firstOrFail()
                : null;

            $this->authorizeLockedActor($actor, $school->id, $ability, $lockedConcession ?? ConcessionType::class);

            if ($lockedConcession instanceof ConcessionType) {
                $this->ensureExpectedVersion(
                    $lockedConcession->versionToken(),
                    $expectedVersion,
                    'concession_type',
                    __('This concession was updated in another session. Reopen the modal and try again.'),
                );
            }

            $validHeadCount = FeeHead::query()
                ->whereIn('id', $normalizedHeadIds)
                ->count();

            if ($validHeadCount !== count($normalizedHeadIds)) {
                throw ValidationException::withMessages([
                    'fee_head_ids' => __('One or more selected fee heads do not belong to this school.'),
                ]);
            }

            $duplicateExists = ConcessionType::query()
                ->whereRaw('LOWER(name) = ?', [mb_strtolower($trimmedName)])
                ->when($lockedConcession instanceof ConcessionType, static function ($query) use ($lockedConcession): void {
                    $query->where('id', '!=', $lockedConcession->id);
                })
                ->exists();

            if ($duplicateExists) {
                throw ValidationException::withMessages([
                    'name' => __('A concession type with this name already exists in this school.'),
                ]);
            }

            if ($lockedConcession instanceof ConcessionType) {
                $oldValues = [
                    'name' => $lockedConcession->name,
                    'kind' => $lockedConcession->kind->value,
                    'value' => $lockedConcession->value,
                    'fee_head_ids' => $lockedConcession->fee_head_ids,
                    'is_active' => $lockedConcession->is_active,
                ];

                $lockedConcession->fill([
                    'name' => $trimmedName,
                    'kind' => $kind,
                    'value' => $value,
                    'fee_head_ids' => $normalizedHeadIds,
                    'is_active' => $isActive,
                ]);

                if (! $lockedConcession->isDirty()) {
                    return $lockedConcession;
                }

                $lockedConcession->save();

                activity('fee_concession')
                    ->causedBy($actor)
                    ->performedOn($lockedConcession)
                    ->event('concession_type_updated')
                    ->withProperties([
                        'old' => $oldValues,
                        'attributes' => [
                            'name' => $lockedConcession->name,
                            'kind' => $lockedConcession->kind->value,
                            'value' => $lockedConcession->value,
                            'fee_head_ids' => $lockedConcession->fee_head_ids,
                            'is_active' => $lockedConcession->is_active,
                        ],
                    ])
                    ->log('Concession type updated');

                return $lockedConcession->refresh();
            }

            $created = ConcessionType::create([
                'name' => $trimmedName,
                'kind' => $kind,
                'value' => $value,
                'fee_head_ids' => $normalizedHeadIds,
                'is_active' => $isActive,
            ]);

            activity('fee_concession')
                ->causedBy($actor)
                ->performedOn($created)
                ->event('concession_type_created')
                ->withProperties([
                    'name' => $created->name,
                    'kind' => $created->kind->value,
                    'value' => $created->value,
                    'fee_head_ids' => $created->fee_head_ids,
                    'is_active' => $created->is_active,
                ])
                ->log('Concession type created');

            return $created;
        }, self::TRANSACTION_ATTEMPTS);
    }
}
