<?php

namespace App\Actions\Classes\Concerns;

use App\Concerns\ClassValidationRules;
use App\Enums\SchoolClassStatus;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * Normalization and validation for creating and updating school classes.
 *
 * @phpstan-type ClassInput array{
 *     name?: mixed,
 *     short_name?: mixed,
 *     sort_order?: mixed,
 *     status?: mixed,
 *     expected_version?: mixed,
 * }
 * @phpstan-type NormalizedClassInput array{
 *     name: mixed,
 *     short_name: mixed,
 *     sort_order: mixed,
 *     status: mixed,
 * }
 */
trait ValidatesClassPayload
{
    use ClassValidationRules;

    /**
     * Normalize and validate class fields inside the locked transaction.
     *
     * @param  ClassInput  $input
     * @return array{name: string, short_name: string|null, sort_order: int, status: SchoolClassStatus}
     *
     * @throws ValidationException
     */
    protected function validateClassPayload(
        array $input,
        bool $allowInactive,
        int $defaultSortOrder,
        ?string $ignoreClassId = null,
        string $defaultStatus = SchoolClassStatus::Active->value,
        ?string $schoolId = null,
        bool $checkNameUniqueness = true,
        ?string $defaultShortName = null,
        bool $fallbackBlankSortOrderToDefault = true,
        ?string $defaultName = null,
    ): array {
        $payload = $this->normalizeClassInput(
            $input,
            $defaultSortOrder,
            $defaultStatus,
            $defaultShortName,
            $fallbackBlankSortOrderToDefault,
            $defaultName,
        );

        return $this->validateNormalizedClassPayload(
            $payload,
            allowInactive: $allowInactive,
            ignoreClassId: $ignoreClassId,
            schoolId: $schoolId,
            checkNameUniqueness: $checkNameUniqueness,
        );
    }

    /**
     * Validate a pre-normalized class payload inside the locked transaction.
     *
     * @param  NormalizedClassInput  $payload
     * @return array{name: string, short_name: string|null, sort_order: int, status: SchoolClassStatus}
     *
     * @throws ValidationException
     */
    protected function validateNormalizedClassPayload(
        array $payload,
        bool $allowInactive,
        ?string $ignoreClassId = null,
        ?string $schoolId = null,
        bool $checkNameUniqueness = true,
    ): array {
        $rules = [
            ...$this->classRules($ignoreClassId, $schoolId, $checkNameUniqueness),
            'status' => $this->classStatusRules($allowInactive),
        ];

        /** @var array{name: string, short_name: string|null, sort_order: int|string, status: string} $validated */
        $validated = Validator::make(
            $payload,
            $rules,
            $this->classValidationMessages(),
            $this->classValidationAttributes(),
        )->validate();

        return [
            'name' => $validated['name'],
            'short_name' => $validated['short_name'],
            'sort_order' => (int) $validated['sort_order'],
            'status' => SchoolClassStatus::from($validated['status']),
        ];
    }

    /**
     * Trim scalar string inputs before validation so validation and storage see canonical values.
     *
     * @param  ClassInput  $input
     * @return NormalizedClassInput
     */
    protected function normalizeClassInput(
        array $input,
        int $defaultSortOrder,
        string $defaultStatus = SchoolClassStatus::Active->value,
        ?string $defaultShortName = null,
        bool $fallbackBlankSortOrderToDefault = true,
        ?string $defaultName = null,
    ): array {
        $normalized = [];

        foreach (['name', 'short_name', 'status'] as $field) {
            $value = $input[$field] ?? null;
            $normalized[$field] = is_string($value) ? trim($value) : $value;
        }

        if (! array_key_exists('name', $input) && $defaultName !== null) {
            $normalized['name'] = $defaultName;
        }

        if (! array_key_exists('short_name', $input)) {
            $normalized['short_name'] = $defaultShortName;
        } elseif ($normalized['short_name'] === '') {
            $normalized['short_name'] = null;
        }

        if (! array_key_exists('status', $input)) {
            $normalized['status'] = $defaultStatus;
        }

        $rawSortOrder = $input['sort_order'] ?? null;

        if ($this->hasExplicitSortOrder($input)) {
            $normalized['sort_order'] = is_string($rawSortOrder) ? trim($rawSortOrder) : $rawSortOrder;
        } elseif (! $fallbackBlankSortOrderToDefault && array_key_exists('sort_order', $input)) {
            $normalized['sort_order'] = is_string($rawSortOrder) ? trim($rawSortOrder) : $rawSortOrder;
        } else {
            $normalized['sort_order'] = $defaultSortOrder;
        }

        /** @var array{name: mixed, short_name: mixed, sort_order: mixed, status: mixed} $normalized */
        return $normalized;
    }

    /**
     * Validate only the status field so status-only updates skip name and sort-order uniqueness checks.
     *
     * @param  ClassInput  $input
     * @return array{status: SchoolClassStatus}
     *
     * @throws ValidationException
     */
    protected function validateClassStatusOnly(
        array $input,
        bool $allowInactive,
        string $defaultStatus = SchoolClassStatus::Active->value,
    ): array {
        $rawStatus = array_key_exists('status', $input) ? $input['status'] : $defaultStatus;

        return $this->validateNormalizedClassStatusOnly([
            'name' => null,
            'short_name' => null,
            'sort_order' => 0,
            'status' => is_string($rawStatus) ? trim($rawStatus) : $rawStatus,
        ], $allowInactive);
    }

    /**
     * Validate only the pre-normalized status field so status-only updates skip name and sort-order uniqueness checks.
     *
     * @param  NormalizedClassInput  $payload
     * @return array{status: SchoolClassStatus}
     *
     * @throws ValidationException
     */
    protected function validateNormalizedClassStatusOnly(
        array $payload,
        bool $allowInactive,
    ): array {
        $rules = [
            'status' => $this->classStatusRules($allowInactive),
        ];

        /** @var array{status: string} $validated */
        $validated = Validator::make(
            $payload,
            $rules,
            $this->classValidationMessages(),
            $this->classValidationAttributes(),
        )->validate();

        return [
            'status' => SchoolClassStatus::from($validated['status']),
        ];
    }

    /**
     * Determine whether the caller provided an explicit non-blank sort_order value.
     *
     * @param  ClassInput  $input
     */
    protected function hasExplicitSortOrder(array $input): bool
    {
        $rawSortOrder = $input['sort_order'] ?? null;

        if ($rawSortOrder === null) {
            return false;
        }

        return ! (is_string($rawSortOrder) && trim($rawSortOrder) === '');
    }
}
