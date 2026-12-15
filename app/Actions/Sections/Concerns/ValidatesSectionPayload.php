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
 *     class_teacher_user_id?: mixed,
 *     expected_version?: mixed,
 * }
 * @phpstan-type NormalizedSectionInput array{
 *     academic_year_id: mixed,
 *     class_id: mixed,
 *     name: mixed,
 *     capacity: mixed,
 *     room: mixed,
 *     class_teacher_user_id: mixed,
 * }
 */
trait ValidatesSectionPayload
{
    use SectionValidationRules;

    /**
     * Normalize and validate section fields inside the locked transaction.
     *
     * @param  SectionInput  $input
     * @return array{academic_year_id: string, class_id: string, name: string, capacity: int|null, room: string|null, class_teacher_user_id: string|null}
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
        bool $checkClassTeacher = false,
        ?string $defaultAcademicYearId = null,
        ?string $defaultClassId = null,
    ): array {
        $payload = $this->normalizeSectionInput($input, $defaultAcademicYearId, $defaultClassId);

        return $this->validateNormalizedSectionPayload(
            $payload,
            ignoreSectionId: $ignoreSectionId,
            schoolId: $schoolId,
            checkAcademicYear: $checkAcademicYear,
            checkClass: $checkClass,
            checkNameUniqueness: $checkNameUniqueness,
            checkClassTeacher: $checkClassTeacher,
        );
    }

    /**
     * Validate a pre-normalized section payload inside the locked transaction.
     *
     * @param  NormalizedSectionInput  $payload
     * @return array{academic_year_id: string, class_id: string, name: string, capacity: int|null, room: string|null, class_teacher_user_id: string|null}
     *
     * @throws ValidationException
     */
    protected function validateNormalizedSectionPayload(
        array $payload,
        ?string $ignoreSectionId = null,
        ?string $schoolId = null,
        bool $checkAcademicYear = true,
        bool $checkClass = true,
        bool $checkNameUniqueness = true,
        bool $checkClassTeacher = false,
    ): array {
        $yearId = is_string($payload['academic_year_id']) ? $payload['academic_year_id'] : null;
        $classId = is_string($payload['class_id']) ? $payload['class_id'] : null;

        /** @var array{academic_year_id?: string, class_id?: string, name: string, capacity: int|string|null, room: string|null, class_teacher_user_id?: string|null} $validated */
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
                $checkClassTeacher,
            ),
            $this->sectionValidationMessages(),
            $this->sectionValidationAttributes(),
        )->validate();

        /** @var string $resolvedYearId */
        $resolvedYearId = $validated['academic_year_id'] ?? $yearId ?? '';
        /** @var string $resolvedClassId */
        $resolvedClassId = $validated['class_id'] ?? $classId ?? '';
        /** @var string|null $resolvedClassTeacherUserId */
        $resolvedClassTeacherUserId = $checkClassTeacher
            ? ($validated['class_teacher_user_id'] ?? null)
            : (is_string($payload['class_teacher_user_id']) ? $payload['class_teacher_user_id'] : null);

        return [
            'academic_year_id' => $resolvedYearId,
            'class_id' => $resolvedClassId,
            'name' => $validated['name'],
            'capacity' => $validated['capacity'] !== null ? (int) $validated['capacity'] : null,
            'room' => $validated['room'],
            'class_teacher_user_id' => $resolvedClassTeacherUserId,
        ];
    }

    /**
     * Normalize raw section payload inputs before validation and persistence.
     *
     * @param  SectionInput  $input
     * @return NormalizedSectionInput
     */
    protected function normalizeSectionInput(
        array $input,
        ?string $defaultAcademicYearId = null,
        ?string $defaultClassId = null,
        ?string $defaultName = null,
        ?int $defaultCapacity = null,
        bool $useDefaultCapacity = false,
        ?string $defaultRoom = null,
        bool $useDefaultRoom = false,
        ?string $defaultClassTeacherUserId = null,
        bool $useDefaultClassTeacherUserId = false,
    ): array {
        $rawYearId = array_key_exists('academic_year_id', $input)
            ? $input['academic_year_id']
            : ($defaultAcademicYearId ?? '');
        $rawClassId = array_key_exists('class_id', $input)
            ? $input['class_id']
            : ($defaultClassId ?? '');
        $rawName = array_key_exists('name', $input)
            ? $input['name']
            : ($defaultName ?? '');
        $rawRoom = array_key_exists('room', $input)
            ? $input['room']
            : ($useDefaultRoom ? $defaultRoom : null);
        $rawCapacity = array_key_exists('capacity', $input)
            ? $input['capacity']
            : ($useDefaultCapacity ? $defaultCapacity : null);
        $rawClassTeacherUserId = array_key_exists('class_teacher_user_id', $input)
            ? $input['class_teacher_user_id']
            : ($useDefaultClassTeacherUserId ? $defaultClassTeacherUserId : null);

        return [
            'academic_year_id' => is_string($rawYearId) ? trim($rawYearId) : $rawYearId,
            'class_id' => is_string($rawClassId) ? trim($rawClassId) : $rawClassId,
            'name' => is_string($rawName) ? trim($rawName) : $rawName,
            'room' => is_string($rawRoom) ? (trim($rawRoom) !== '' ? trim($rawRoom) : null) : $rawRoom,
            'capacity' => $rawCapacity === '' || $rawCapacity === null
                ? null
                : (is_string($rawCapacity) ? trim($rawCapacity) : $rawCapacity),
            'class_teacher_user_id' => is_string($rawClassTeacherUserId)
                ? (trim($rawClassTeacherUserId) !== '' ? trim($rawClassTeacherUserId) : null)
                : $rawClassTeacherUserId,
        ];
    }
}
