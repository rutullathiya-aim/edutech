<?php

namespace App\Actions\Fees;

use App\Actions\Fees\Concerns\AuthorizesLockedFeeActions;
use App\Enums\FeeHeadAppliesTo;
use App\Enums\FeeHeadCategory;
use App\Models\FeeHead;
use App\Models\School;
use App\Models\User;
use App\Support\Spreadsheet;
use App\Tenant\CurrentSchool;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class SaveFeeHead
{
    use AuthorizesLockedFeeActions;

    /**
     * Create or update a school fee head inside a locked transaction with explicit auditing.
     *
     * Updates require the `expectedVersion` token read when the edit started, so concurrent edits are never silently overwritten.
     */
    public function handle(
        User $actor,
        string $name,
        string $code,
        FeeHeadAppliesTo $appliesTo,
        bool $isOptional,
        int $sortOrder,
        bool $isActive = true,
        ?FeeHead $existing = null,
        ?string $expectedVersion = null,
        FeeHeadCategory $category = FeeHeadCategory::Other,
        bool $isRefundable = false,
    ): FeeHead {
        $school = CurrentSchool::getOrFail();

        if ($existing instanceof FeeHead && $existing->school_id !== $school->id) {
            throw (new ModelNotFoundException)->setModel(FeeHead::class, [$existing->id]);
        }

        $ability = $existing instanceof FeeHead ? 'update' : 'create';
        Gate::forUser($actor)->authorize($ability, $existing ?? FeeHead::class);

        $trimmedName = trim($name);
        $normalizedCode = mb_strtoupper(trim($code));

        Validator::make(
            [
                'name' => $trimmedName,
                'code' => $normalizedCode,
                'sort_order' => $sortOrder,
            ],
            [
                'name' => ['bail', 'required', 'string', 'max:60'],
                'code' => ['bail', 'required', 'string', 'max:10'],
                'sort_order' => ['bail', 'integer', 'min:0', 'max:65535'],
            ],
            [
                'name.required' => __('Please enter the fee head name.'),
                'name.max' => __('Fee head name may not exceed 60 characters.'),
                'code.required' => __('Please enter a short fee head code.'),
                'code.max' => __('Fee head code may not exceed 10 characters.'),
                'sort_order.min' => __('Sort order must be 0 or greater.'),
                'sort_order.max' => __('Sort order is too large.'),
            ],
        )->validate();

        if (Spreadsheet::startsWithDisallowedFormulaCharacter($trimmedName)) {
            throw ValidationException::withMessages([
                'name' => __('Fee head name cannot start with = or @.'),
            ]);
        }

        if (Spreadsheet::startsWithDisallowedFormulaCharacter($normalizedCode)) {
            throw ValidationException::withMessages([
                'code' => __('Fee head code cannot start with = or @.'),
            ]);
        }

        return DB::transaction(function () use (
            $actor,
            $school,
            $trimmedName,
            $normalizedCode,
            $appliesTo,
            $isOptional,
            $sortOrder,
            $isActive,
            $existing,
            $ability,
            $expectedVersion,
            $category,
            $isRefundable,
        ): FeeHead {
            School::query()
                ->whereKey($school->id)
                ->lockForUpdate()
                ->firstOrFail();

            $lockedHead = $existing instanceof FeeHead
                ? FeeHead::query()->whereKey($existing->id)->lockForUpdate()->firstOrFail()
                : null;

            $this->authorizeLockedActor($actor, $school->id, $ability, $lockedHead ?? FeeHead::class);

            if ($lockedHead instanceof FeeHead) {
                $this->ensureExpectedVersion(
                    $lockedHead->versionToken(),
                    $expectedVersion,
                    'fee_head',
                    __('This fee head was updated in another session. Reopen the modal and try again.'),
                );
            }

            $duplicateExists = FeeHead::query()
                ->whereRaw('LOWER(name) = ?', [mb_strtolower($trimmedName)])
                ->when($lockedHead instanceof FeeHead, static function ($query) use ($lockedHead): void {
                    $query->where('id', '!=', $lockedHead->id);
                })
                ->exists();

            if ($duplicateExists) {
                throw ValidationException::withMessages([
                    'name' => __('A fee head with this name already exists in this school.'),
                ]);
            }

            $codeExists = FeeHead::query()
                ->whereRaw('LOWER(code) = ?', [mb_strtolower($normalizedCode)])
                ->when($lockedHead instanceof FeeHead, static function ($query) use ($lockedHead): void {
                    $query->where('id', '!=', $lockedHead->id);
                })
                ->exists();

            if ($codeExists) {
                throw ValidationException::withMessages([
                    'code' => __('A fee head with this code already exists in this school.'),
                ]);
            }

            if ($lockedHead instanceof FeeHead) {
                $oldValues = [
                    'name' => $lockedHead->name,
                    'code' => $lockedHead->code,
                    'applies_to' => $lockedHead->applies_to->value,
                    'category' => $lockedHead->category->value,
                    'is_optional' => $lockedHead->is_optional,
                    'is_refundable' => $lockedHead->is_refundable,
                    'sort_order' => $lockedHead->sort_order,
                    'is_active' => $lockedHead->is_active,
                ];

                $lockedHead->fill([
                    'name' => $trimmedName,
                    'code' => $normalizedCode,
                    'applies_to' => $appliesTo,
                    'category' => $category,
                    'is_optional' => $isOptional,
                    'is_refundable' => $isRefundable,
                    'sort_order' => $sortOrder,
                    'is_active' => $isActive,
                ]);

                if (! $lockedHead->isDirty()) {
                    return $lockedHead;
                }

                $lockedHead->save();

                activity('fee_setup')
                    ->causedBy($actor)
                    ->performedOn($lockedHead)
                    ->event('fee_head_updated')
                    ->withProperties([
                        'old' => $oldValues,
                        'attributes' => [
                            'name' => $lockedHead->name,
                            'code' => $lockedHead->code,
                            'applies_to' => $lockedHead->applies_to->value,
                            'category' => $lockedHead->category->value,
                            'is_optional' => $lockedHead->is_optional,
                            'is_refundable' => $lockedHead->is_refundable,
                            'sort_order' => $lockedHead->sort_order,
                            'is_active' => $lockedHead->is_active,
                        ],
                    ])
                    ->log('Fee head updated');

                return $lockedHead->refresh();
            }

            $feeHead = FeeHead::create([
                'name' => $trimmedName,
                'code' => $normalizedCode,
                'applies_to' => $appliesTo,
                'category' => $category,
                'is_optional' => $isOptional,
                'is_refundable' => $isRefundable,
                'sort_order' => $sortOrder,
                'is_active' => $isActive,
            ]);

            activity('fee_setup')
                ->causedBy($actor)
                ->performedOn($feeHead)
                ->event('fee_head_created')
                ->withProperties([
                    'name' => $feeHead->name,
                    'code' => $feeHead->code,
                    'applies_to' => $feeHead->applies_to->value,
                    'category' => $feeHead->category->value,
                    'is_optional' => $feeHead->is_optional,
                    'is_refundable' => $feeHead->is_refundable,
                    'sort_order' => $feeHead->sort_order,
                    'is_active' => $feeHead->is_active,
                ])
                ->log('Fee head created');

            return $feeHead->refresh();
        }, self::TRANSACTION_ATTEMPTS);
    }
}
