<?php

namespace App\Actions\Subjects\Concerns;

use App\Concerns\SubjectValidationRules;
use App\Enums\SubjectKind;
use App\Enums\SubjectStatus;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * Normalization and validation for creating and updating school subjects.
 *
 * @phpstan-type SubjectInput array{
 *     name?: mixed,
 *     code?: mixed,
 *     kind?: mixed,
 *     status?: mixed,
 *     expected_version?: mixed,
 * }
 * @phpstan-type NormalizedSubjectInput array{
 *     name: mixed,
 *     code: mixed,
 *     kind: mixed,
 *     status: mixed,
 * }
 */
trait ValidatesSubjectPayload
{
    use SubjectValidationRules;

    /**
     * Normalize and validate subject fields inside the locked transaction.
     *
     * @param  SubjectInput  $input
     * @return array{name: string, code: string|null, kind: SubjectKind, status: SubjectStatus}
     *
     * @throws ValidationException
     */
    protected function validateSubjectPayload(
        array $input,
        bool $allowInactive,
        ?string $ignoreSubjectId = null,
        ?string $schoolId = null,
        bool $checkNameUniqueness = true,
        bool $checkCodeUniqueness = true,
        ?string $defaultName = null,
        ?string $defaultCode = null,
        string $defaultKind = SubjectKind::Scholastic->value,
        string $defaultStatus = SubjectStatus::Active->value,
    ): array {
        $payload = $this->normalizeSubjectInput(
            $input,
            defaultName: $defaultName,
            defaultCode: $defaultCode,
            defaultKind: $defaultKind,
            defaultStatus: $defaultStatus,
        );

        return $this->validateNormalizedSubjectPayload(
            $payload,
            allowInactive: $allowInactive,
            ignoreSubjectId: $ignoreSubjectId,
            schoolId: $schoolId,
            checkNameUniqueness: $checkNameUniqueness,
            checkCodeUniqueness: $checkCodeUniqueness,
        );
    }

    /**
     * Validate a pre-normalized subject payload inside the locked transaction.
     *
     * @param  NormalizedSubjectInput  $payload
     * @return array{name: string, code: string|null, kind: SubjectKind, status: SubjectStatus}
     *
     * @throws ValidationException
     */
    protected function validateNormalizedSubjectPayload(
        array $payload,
        bool $allowInactive,
        ?string $ignoreSubjectId = null,
        ?string $schoolId = null,
        bool $checkNameUniqueness = true,
        bool $checkCodeUniqueness = true,
    ): array {
        $rules = [
            ...$this->subjectRules($ignoreSubjectId, $schoolId, $checkNameUniqueness, $checkCodeUniqueness),
            'status' => $this->subjectStatusRules($allowInactive),
        ];

        /** @var array{name: string, code: string|null, kind: string, status: string} $validated */
        $validated = Validator::make(
            $payload,
            $rules,
            $this->subjectValidationMessages(),
            $this->subjectValidationAttributes(),
        )->validate();

        return [
            'name' => $validated['name'],
            'code' => $validated['code'],
            'kind' => SubjectKind::from($validated['kind']),
            'status' => SubjectStatus::from($validated['status']),
        ];
    }

    /**
     * Trim scalar string inputs before validation so validation and storage see canonical values.
     *
     * @param  SubjectInput  $input
     * @return NormalizedSubjectInput
     */
    protected function normalizeSubjectInput(
        array $input,
        ?string $defaultName = null,
        ?string $defaultCode = null,
        string $defaultKind = SubjectKind::Scholastic->value,
        string $defaultStatus = SubjectStatus::Active->value,
    ): array {
        $normalized = [];

        foreach (['name', 'code', 'kind', 'status'] as $field) {
            $value = $input[$field] ?? null;
            $normalized[$field] = is_string($value) ? trim($value) : $value;
        }

        if (! array_key_exists('name', $input) && $defaultName !== null) {
            $normalized['name'] = $defaultName;
        }

        if (! array_key_exists('code', $input)) {
            $normalized['code'] = $defaultCode;
        } elseif ($normalized['code'] === '') {
            $normalized['code'] = null;
        }

        if (! array_key_exists('kind', $input)) {
            $normalized['kind'] = $defaultKind;
        }

        if (! array_key_exists('status', $input)) {
            $normalized['status'] = $defaultStatus;
        }

        /** @var array{name: mixed, code: mixed, kind: mixed, status: mixed} $normalized */
        return $normalized;
    }

    /**
     * Validate only the pre-normalized status field so status-only updates skip name and code uniqueness checks.
     *
     * @param  NormalizedSubjectInput  $payload
     * @return array{status: SubjectStatus}
     *
     * @throws ValidationException
     */
    protected function validateNormalizedSubjectStatusOnly(
        array $payload,
        bool $allowInactive,
    ): array {
        /** @var array{status: string} $validated */
        $validated = Validator::make(
            $payload,
            ['status' => $this->subjectStatusRules($allowInactive)],
            $this->subjectValidationMessages(),
            $this->subjectValidationAttributes(),
        )->validate();

        return [
            'status' => SubjectStatus::from($validated['status']),
        ];
    }
}
