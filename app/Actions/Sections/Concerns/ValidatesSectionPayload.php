<?php

namespace App\Actions\Sections\Concerns;

use App\Concerns\SectionValidationRules;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * Normalization and validation for creating and updating class sections.
 *
 * @phpstan-type SectionInput array{
 *     academic_year_id?: mixed,
 *     class_id?: mixed,
 *     name?: mixed,
 *     capacity?: mixed,
 *     room?: mixed,
 *     expected_version?: mixed,
 * }
 */
trait ValidatesSectionPayload
{
    use SectionValidationRules;

    /**
     * Normalize and validate section fields inside the locked transaction.
     *
     * @param  SectionInput  $input
     * @return array{academic_year_id: string, class_id: string, name: string, capacity: int|null, room: string|null}
     *
     * @throws ValidationException
     */
    protected function validateSectionPayload(
        array $input,
        ?string $ignoreSectionId = null,
        ?string $schoolId = null,
        bool $checkAcademicYear = true,
        bool $checkClass = true,
        bool $checkNameUniqueness = true,
        ?string $defaultAcademicYearId = null,
        ?string $defaultClassId = null,
    ): array {
        $payload = $this->normalizeSectionInput($input, $defaultAcademicYearId, $defaultClassId);

        $yearId = is_string($payload['academic_year_id']) ? $payload['academic_year_id'] : null;
        $classId = is_string($payload['class_id']) ? $payload['class_id'] : null;

        /** @var array{academic_year_id?: string, class_id?: string, name: string, capacity: int|string|null, room: string|null} $validated */
        $validated = Validator::make(
            $payload,
            $this->sectionRules(
                $yearId,
                $classId,
                $ignoreSectionId,
                $schoolId,
                $checkAcademicYear,
                $checkClass,
                $checkNameUniqueness,
            ),
            $this->sectionValidationMessages(),
            $this->sectionValidationAttributes(),
        )->validate();

        /** @var string $resolvedYearId */
        $resolvedYearId = $validated['academic_year_id'] ?? $yearId ?? '';
        /** @var string $resolvedClassId */
        $resolvedClassId = $validated['class_id'] ?? $classId ?? '';

        return [
            'academic_year_id' => $resolvedYearId,
            'class_id' => $resolvedClassId,
            'name' => $validated['name'],
            'capacity' => $validated['capacity'] !== null ? (int) $validated['capacity'] : null,
            'room' => $validated['room'],
        ];
    }

    /**
     * Normalize raw section payload inputs before validation and persistence.
     *
     * @param  SectionInput  $input
     * @return array{academic_year_id: mixed, class_id: mixed, name: mixed, capacity: mixed, room: mixed}
     */
    protected function normalizeSectionInput(
        array $input,
        ?string $defaultAcademicYearId = null,
        ?string $defaultClassId = null,
    ): array {
        $rawYearId = array_key_exists('academic_year_id', $input)
            ? $input['academic_year_id']
            : ($defaultAcademicYearId ?? '');
        $rawClassId = array_key_exists('class_id', $input)
            ? $input['class_id']
            : ($defaultClassId ?? '');
        $rawName = $input['name'] ?? '';
        $rawRoom = $input['room'] ?? null;
        $rawCapacity = $input['capacity'] ?? null;

        return [
            'academic_year_id' => is_string($rawYearId) ? trim($rawYearId) : $rawYearId,
            'class_id' => is_string($rawClassId) ? trim($rawClassId) : $rawClassId,
            'name' => is_string($rawName) ? trim($rawName) : $rawName,
            'room' => is_string($rawRoom) ? (trim($rawRoom) !== '' ? trim($rawRoom) : null) : $rawRoom,
            'capacity' => $rawCapacity === '' || $rawCapacity === null
                ? null
                : (is_string($rawCapacity) ? trim($rawCapacity) : $rawCapacity),
        ];
    }
}
