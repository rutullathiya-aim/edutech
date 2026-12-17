<?php

namespace App\Actions\Holidays\Concerns;

use App\Concerns\HolidayValidationRules;
use App\Enums\HolidayType;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * Normalization and validation for creating and updating single-day or multi-day school holidays.
 *
 * @phpstan-type HolidayInput array{
 *     academic_year_id?: mixed,
 *     starts_on?: mixed,
 *     ends_on?: mixed,
 *     name?: mixed,
 *     type?: mixed,
 *     expected_version?: mixed,
 * }
 * @phpstan-type NormalizedHolidayInput array{
 *     academic_year_id: mixed,
 *     starts_on: mixed,
 *     ends_on: mixed,
 *     name: mixed,
 *     type: mixed,
 * }
 */
trait ValidatesHolidayPayload
{
    use HolidayValidationRules;

    /**
     * Normalize and validate holiday fields inside the locked transaction.
     *
     * @param  HolidayInput  $input
     * @return array{academic_year_id: string, starts_on: string, ends_on: string, name: string, type: HolidayType}
     *
     * @throws ValidationException
     */
    protected function validateHolidayPayload(
        array $input,
        ?string $schoolId = null,
        bool $checkAcademicYear = true,
        ?string $defaultAcademicYearId = null,
        ?string $defaultStartsOn = null,
        ?string $defaultEndsOn = null,
        bool $useDefaultEndsOn = false,
        ?string $defaultName = null,
        string $defaultType = HolidayType::General->value,
    ): array {
        $payload = $this->normalizeHolidayInput(
            $input,
            defaultAcademicYearId: $defaultAcademicYearId,
            defaultStartsOn: $defaultStartsOn,
            defaultEndsOn: $defaultEndsOn,
            useDefaultEndsOn: $useDefaultEndsOn,
            defaultName: $defaultName,
            defaultType: $defaultType,
        );

        return $this->validateNormalizedHolidayPayload(
            $payload,
            schoolId: $schoolId,
            checkAcademicYear: $checkAcademicYear,
        );
    }

    /**
     * Validate a pre-normalized holiday payload inside the locked transaction.
     *
     * @param  NormalizedHolidayInput  $payload
     * @return array{academic_year_id: string, starts_on: string, ends_on: string, name: string, type: HolidayType}
     *
     * @throws ValidationException
     */
    protected function validateNormalizedHolidayPayload(
        array $payload,
        ?string $schoolId = null,
        bool $checkAcademicYear = true,
    ): array {
        $yearId = is_string($payload['academic_year_id']) ? $payload['academic_year_id'] : null;

        /** @var array{academic_year_id?: string, starts_on: string, ends_on: string, name: string, type: string} $validated */
        $validated = Validator::make(
            $payload,
            $this->holidayRules(
                schoolId: $schoolId,
                checkAcademicYear: $checkAcademicYear,
            ),
            $this->holidayValidationMessages(),
            $this->holidayValidationAttributes(),
        )->validate();

        /** @var string $resolvedYearId */
        $resolvedYearId = $validated['academic_year_id'] ?? $yearId ?? '';

        return [
            'academic_year_id' => $resolvedYearId,
            'starts_on' => $validated['starts_on'],
            'ends_on' => $validated['ends_on'],
            'name' => $validated['name'],
            'type' => HolidayType::from($validated['type']),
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
        ?string $defaultStartsOn = null,
        ?string $defaultEndsOn = null,
        bool $useDefaultEndsOn = false,
        ?string $defaultName = null,
        string $defaultType = HolidayType::General->value,
    ): array {
        $rawYearId = array_key_exists('academic_year_id', $input)
            ? $input['academic_year_id']
            : ($defaultAcademicYearId ?? '');
        $rawStartsOn = array_key_exists('starts_on', $input)
            ? $input['starts_on']
            : ($defaultStartsOn ?? '');
        $rawName = array_key_exists('name', $input)
            ? $input['name']
            : ($defaultName ?? '');
        $rawType = array_key_exists('type', $input)
            ? $input['type']
            : $defaultType;

        $normalizedStartsOn = is_string($rawStartsOn) ? trim($rawStartsOn) : $rawStartsOn;

        if (array_key_exists('ends_on', $input)) {
            $providedEndsOn = is_string($input['ends_on']) ? trim($input['ends_on']) : $input['ends_on'];
            $normalizedEndsOn = ($providedEndsOn === '' || $providedEndsOn === null)
                ? $normalizedStartsOn
                : $providedEndsOn;
        } else {
            $normalizedEndsOn = $useDefaultEndsOn
                ? ($defaultEndsOn ?? $normalizedStartsOn)
                : $normalizedStartsOn;
        }

        return [
            'academic_year_id' => is_string($rawYearId) ? trim($rawYearId) : $rawYearId,
            'starts_on' => $normalizedStartsOn,
            'ends_on' => $normalizedEndsOn,
            'name' => is_string($rawName) ? trim($rawName) : $rawName,
            'type' => is_string($rawType) ? trim($rawType) : $rawType,
        ];
    }
}
