<?php

namespace App\Actions\Holidays\Concerns;

use App\Concerns\HolidayValidationRules;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * Normalization and validation for creating and updating school holidays.
 *
 * @phpstan-type HolidayInput array{
 *     academic_year_id?: mixed,
 *     date?: mixed,
 *     name?: mixed,
 *     expected_version?: mixed,
 * }
 * @phpstan-type NormalizedHolidayInput array{
 *     academic_year_id: mixed,
 *     date: mixed,
 *     name: mixed,
 * }
 */
trait ValidatesHolidayPayload
{
    use HolidayValidationRules;

    /**
     * Normalize and validate holiday fields inside the locked transaction.
     *
     * @param  HolidayInput  $input
     * @return array{academic_year_id: string, date: string, name: string}
     *
     * @throws ValidationException
     */
    protected function validateHolidayPayload(
        array $input,
        ?string $ignoreHolidayId = null,
        ?string $schoolId = null,
        bool $checkAcademicYear = true,
        bool $checkDateUniqueness = true,
        ?string $defaultAcademicYearId = null,
        ?string $defaultDate = null,
        ?string $defaultName = null,
    ): array {
        $payload = $this->normalizeHolidayInput($input, $defaultAcademicYearId, $defaultDate, $defaultName);

        return $this->validateNormalizedHolidayPayload(
            $payload,
            ignoreHolidayId: $ignoreHolidayId,
            schoolId: $schoolId,
            checkAcademicYear: $checkAcademicYear,
            checkDateUniqueness: $checkDateUniqueness,
        );
    }

    /**
     * Validate a pre-normalized holiday payload inside the locked transaction.
     *
     * @param  NormalizedHolidayInput  $payload
     * @return array{academic_year_id: string, date: string, name: string}
     *
     * @throws ValidationException
     */
    protected function validateNormalizedHolidayPayload(
        array $payload,
        ?string $ignoreHolidayId = null,
        ?string $schoolId = null,
        bool $checkAcademicYear = true,
        bool $checkDateUniqueness = true,
    ): array {
        $yearId = is_string($payload['academic_year_id']) ? $payload['academic_year_id'] : null;

        /** @var array{academic_year_id?: string, date: string, name: string} $validated */
        $validated = Validator::make(
            $payload,
            $this->holidayRules(
                holidayId: $ignoreHolidayId,
                schoolId: $schoolId,
                checkAcademicYear: $checkAcademicYear,
                checkDateUniqueness: $checkDateUniqueness,
            ),
            $this->holidayValidationMessages(),
            $this->holidayValidationAttributes(),
        )->validate();

        /** @var string $resolvedYearId */
        $resolvedYearId = $validated['academic_year_id'] ?? $yearId ?? '';

        return [
            'academic_year_id' => $resolvedYearId,
            'date' => $validated['date'],
            'name' => $validated['name'],
        ];
    }

    /**
     * Normalize raw holiday payload inputs before validation and persistence.
     *
     * @param  HolidayInput  $input
     * @return NormalizedHolidayInput
     */
    protected function normalizeHolidayInput(
        array $input,
        ?string $defaultAcademicYearId = null,
        ?string $defaultDate = null,
        ?string $defaultName = null,
    ): array {
        $rawYearId = array_key_exists('academic_year_id', $input)
            ? $input['academic_year_id']
            : ($defaultAcademicYearId ?? '');
        $rawDate = array_key_exists('date', $input)
            ? $input['date']
            : ($defaultDate ?? '');
        $rawName = array_key_exists('name', $input)
            ? $input['name']
            : ($defaultName ?? '');

        return [
            'academic_year_id' => is_string($rawYearId) ? trim($rawYearId) : $rawYearId,
            'date' => is_string($rawDate) ? trim($rawDate) : $rawDate,
            'name' => is_string($rawName) ? trim($rawName) : $rawName,
        ];
    }
}
