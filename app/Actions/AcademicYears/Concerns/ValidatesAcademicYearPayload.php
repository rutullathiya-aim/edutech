<?php

namespace App\Actions\AcademicYears\Concerns;

use App\Concerns\AcademicYearValidationRules;
use App\Enums\AcademicYearStatus;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * Normalization and validation for creating and updating academic years.
 *
 * @phpstan-type AcademicYearInput array{
 *     name?: mixed,
 *     starts_on?: mixed,
 *     ends_on?: mixed,
 *     status?: mixed,
 *     close_confirmation?: mixed,
 *     expected_version?: mixed,
 * }
 */
trait ValidatesAcademicYearPayload
{
    use AcademicYearValidationRules;

    /**
     * Normalize and validate academic year fields inside the locked transaction.
     *
     * @param  AcademicYearInput  $input
     * @param  int<0, max>  $startYearTolerance
     * @return array{name: string, starts_on: string, ends_on: string, status: AcademicYearStatus}
     *
     * @throws ValidationException
     */
    protected function validateAcademicYearPayload(
        array $input,
        bool $allowClosed,
        ?string $ignoreAcademicYearId = null,
        int $startYearTolerance = 0,
        ?string $schoolId = null,
        bool $checkNameUniqueness = true,
        bool $checkDateOverlap = true,
    ): array {
        $payload = $this->normalizeAcademicYearInput($input);

        $rules = [
            ...$this->academicYearRules(
                $ignoreAcademicYearId,
                $startYearTolerance,
                $schoolId,
                $checkNameUniqueness,
                $checkDateOverlap,
            ),
            'status' => $this->academicYearStatusRules($allowClosed),
        ];

        /** @var array{name: string, starts_on: string, ends_on: string, status: string} $validated */
        $validated = Validator::make(
            $payload,
            $rules,
            $this->academicYearValidationMessages(),
            $this->academicYearValidationAttributes(),
        )->validate();

        return [
            'name' => $validated['name'],
            'starts_on' => $validated['starts_on'],
            'ends_on' => $validated['ends_on'],
            'status' => AcademicYearStatus::from($validated['status']),
        ];
    }

    /**
     * Trim scalar string inputs before validation so validation and storage see canonical values.
     *
     * @param  AcademicYearInput  $input
     * @return array{name: mixed, starts_on: mixed, ends_on: mixed, status: mixed}
     */
    protected function normalizeAcademicYearInput(array $input): array
    {
        $normalized = [];

        foreach (['name', 'starts_on', 'ends_on', 'status'] as $field) {
            $value = $input[$field] ?? null;
            $normalized[$field] = is_string($value) ? trim($value) : $value;
        }

        /** @var array{name: mixed, starts_on: mixed, ends_on: mixed, status: mixed} $normalized */
        return $normalized;
    }

    /**
     * Validate only the status field so status-only updates skip unique name and overlap checks.
     *
     * @param  AcademicYearInput  $input
     * @return array{status: AcademicYearStatus}
     *
     * @throws ValidationException
     */
    protected function validateAcademicYearStatusOnly(array $input, bool $allowClosed): array
    {
        $payload = $this->normalizeAcademicYearInput($input);

        $rules = [
            'status' => $this->academicYearStatusRules($allowClosed),
        ];

        /** @var array{status: string} $validated */
        $validated = Validator::make(
            $payload,
            $rules,
            $this->academicYearValidationMessages(),
            $this->academicYearValidationAttributes(),
        )->validate();

        return [
            'status' => AcademicYearStatus::from($validated['status']),
        ];
    }
}
