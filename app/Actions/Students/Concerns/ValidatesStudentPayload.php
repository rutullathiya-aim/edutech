<?php

namespace App\Actions\Students\Concerns;

use App\Concerns\StudentValidationRules;
use App\Support\MobileNumber;
use BackedEnum;
use Illuminate\Support\Str;

/**
 * Normalization helpers for student, guardian, and enrollment payloads.
 *
 * @phpstan-type StudentInput array<string, mixed>
 * @phpstan-type GuardianInput array<string, mixed>
 * @phpstan-type EnrollmentPlacementInput array<string, mixed>
 */
trait ValidatesStudentPayload
{
    use StudentValidationRules;

    /**
     * Normalize student profile payload before validation and persistence.
     *
     * @param  StudentInput  $input
     * @return array<string, mixed>
     */
    protected function normalizeStudentInput(array $input): array
    {
        $normalized = [];

        foreach ($input as $key => $value) {
            if ($value instanceof BackedEnum) {
                $normalized[$key] = $value->value;

                continue;
            }

            if (is_string($value)) {
                $trimmed = trim($value);
                $normalized[$key] = $trimmed !== '' ? $trimmed : null;

                continue;
            }

            $normalized[$key] = $value;
        }

        if (! array_key_exists('nationality', $normalized) || $normalized['nationality'] === null) {
            $normalized['nationality'] = 'Indian';
        }

        return $normalized;
    }

    /**
     * Normalize a single guardian link payload before validation.
     *
     * @param  GuardianInput  $input
     * @return array{
     *     guardian_id: string|null,
     *     name: string|null,
     *     mobile: string|null,
     *     email: string|null,
     *     occupation: string|null,
     *     relationship: string|null,
     *     is_primary: bool,
     * }
     */
    protected function normalizeGuardianInput(array $input): array
    {
        $guardianId = $input['guardian_id'] ?? null;
        $relationship = $input['relationship'] ?? null;
        $rawMobile = $input['mobile'] ?? null;
        $rawEmail = $input['email'] ?? null;
        $rawOccupation = $input['occupation'] ?? null;
        $rawName = $input['name'] ?? null;

        return [
            'guardian_id' => is_string($guardianId) && trim($guardianId) !== '' ? trim($guardianId) : null,
            'name' => is_string($rawName) && trim($rawName) !== '' ? trim($rawName) : null,
            'mobile' => is_string($rawMobile) ? MobileNumber::normalize($rawMobile) : null,
            'email' => is_string($rawEmail) && trim($rawEmail) !== '' ? Str::lower(trim($rawEmail)) : null,
            'occupation' => is_string($rawOccupation) && trim($rawOccupation) !== '' ? trim($rawOccupation) : null,
            'relationship' => $relationship instanceof BackedEnum
                ? (string) $relationship->value
                : (is_string($relationship) && trim($relationship) !== '' ? trim($relationship) : null),
            'is_primary' => filter_var($input['is_primary'] ?? false, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? false,
        ];
    }

    /**
     * Normalize enrollment placement fields for validation, leaving a missing enrollment date null for the caller to default.
     *
     * @param  EnrollmentPlacementInput  $enrollmentData
     * @return array{
     *     academic_year_id: string|null,
     *     section_id: string|null,
     *     class_id: string|null,
     *     roll_number: mixed,
     *     enrolled_on: mixed,
     * }
     */
    protected function normalizeEnrollmentInput(array $enrollmentData): array
    {
        $academicYearId = $enrollmentData['academic_year_id'] ?? null;
        $sectionId = $enrollmentData['section_id'] ?? null;
        $classId = $enrollmentData['class_id'] ?? null;
        $rollNumber = $enrollmentData['roll_number'] ?? null;
        $enrolledOn = $enrollmentData['enrolled_on'] ?? null;
        $isNewAdmission = $enrollmentData['is_new_admission'] ?? null;

        if (is_string($rollNumber)) {
            $trimmedRoll = trim($rollNumber);
            $rollNumber = $trimmedRoll !== '' ? (ctype_digit($trimmedRoll) ? (int) $trimmedRoll : $trimmedRoll) : null;
        }

        return [
            'academic_year_id' => is_string($academicYearId) && trim($academicYearId) !== '' ? trim($academicYearId) : null,
            'section_id' => is_string($sectionId) && trim($sectionId) !== '' ? trim($sectionId) : null,
            'class_id' => is_string($classId) && trim($classId) !== '' ? trim($classId) : null,
            'roll_number' => $rollNumber,
            'enrolled_on' => $enrolledOn,
            'is_new_admission' => $isNewAdmission,
        ];
    }
}
