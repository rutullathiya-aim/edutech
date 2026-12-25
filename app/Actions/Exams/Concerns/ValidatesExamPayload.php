<?php

namespace App\Actions\Exams\Concerns;

use App\Enums\ExamTerm;
use App\Enums\SchoolClassStatus;
use App\Models\Exam;
use App\Models\Scopes\SchoolScope;
use App\Models\Section;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Validation of an exam's name, term, and classes.
 *
 * @phpstan-type ExamInput array{
 *     academic_year_id?: mixed,
 *     name?: mixed,
 *     term?: mixed,
 *     class_ids?: mixed,
 *     copy_from_exam_id?: mixed,
 *     expected_version?: mixed,
 * }
 */
trait ValidatesExamPayload
{
    /**
     * The most classes one exam can cover.
     */
    public const int MAX_EXAM_CLASSES = 60;

    /**
     * Validate an exam's name and optional term.
     *
     * @param  ExamInput  $input
     * @return array{name: string, term: ExamTerm|null}
     *
     * @throws ValidationException
     */
    protected function validateExamDetails(array $input, string $schoolId, string $academicYearId, ?string $ignoreExamId = null): array
    {
        $rawName = $input['name'] ?? null;
        $rawTerm = $input['term'] ?? null;

        $payload = [
            'name' => is_string($rawName) ? Str::squish($rawName) : $rawName,
            'term' => is_string($rawTerm) && trim($rawTerm) !== '' ? trim($rawTerm) : null,
        ];

        $uniqueName = Rule::unique(Exam::class, 'name')->where(static fn ($query) => $query
            ->where('school_id', $schoolId)
            ->where('academic_year_id', $academicYearId));

        if ($ignoreExamId !== null) {
            $uniqueName->ignore($ignoreExamId);
        }

        /** @var array{name: string, term: string|null} $validated */
        $validated = Validator::make($payload, [
            'name' => ['bail', 'required', 'string', 'max:60', $uniqueName],
            'term' => ['nullable', 'string', Rule::enum(ExamTerm::class)],
        ], [
            'name.required' => __('Give the exam a name.'),
            'name.max' => __('The exam name may not exceed 60 characters.'),
            'name.unique' => __('Another exam in this academic year already has this name.'),
            'term.enum' => __('Select a term from the list.'),
        ])->validate();

        return [
            'name' => $validated['name'],
            'term' => $validated['term'] !== null ? ExamTerm::from($validated['term']) : null,
        ];
    }

    /**
     * Validate picked classes: each must be an active class with a section in the year, and not already in the exam.
     *
     * @param  list<string>  $existingClassIds
     * @return list<string>
     *
     * @throws ValidationException
     */
    protected function validateExamClassIds(mixed $classIds, string $schoolId, string $academicYearId, array $existingClassIds = []): array
    {
        if (! is_array($classIds) || $classIds === []) {
            throw ValidationException::withMessages([
                'class_ids' => __('Select at least one class.'),
            ]);
        }

        if (count($classIds) > self::MAX_EXAM_CLASSES) {
            throw ValidationException::withMessages([
                'class_ids' => __('Select at most :max classes.', ['max' => self::MAX_EXAM_CLASSES]),
            ]);
        }

        $pickedClassIds = [];

        foreach ($classIds as $classId) {
            if (! is_string($classId) || ! Str::isUlid($classId)) {
                throw ValidationException::withMessages([
                    'class_ids' => __('Select classes from the list.'),
                ]);
            }

            $pickedClassIds[$classId] = $classId;
        }

        $eligibleClassIds = $this->eligibleExamClassIds($schoolId, $academicYearId);

        foreach ($pickedClassIds as $classId) {
            if (! in_array($classId, $eligibleClassIds, true)) {
                throw ValidationException::withMessages([
                    'class_ids' => __('Select classes from the list.'),
                ]);
            }

            if (in_array($classId, $existingClassIds, true)) {
                throw ValidationException::withMessages([
                    'class_ids' => __('One of these classes is already in the exam.'),
                ]);
            }
        }

        return array_values($pickedClassIds);
    }

    /**
     * Get the classes an exam in the year can cover: active classes with at least one section in the year.
     *
     * @return list<string>
     */
    protected function eligibleExamClassIds(string $schoolId, string $academicYearId): array
    {
        $classIds = [];

        $sections = Section::query()
            ->withoutGlobalScope(SchoolScope::class)
            ->where('school_id', $schoolId)
            ->where('academic_year_id', $academicYearId)
            ->whereHas('schoolClass', static fn ($query) => $query
                ->withoutGlobalScope(SchoolScope::class)
                ->where('status', SchoolClassStatus::Active->value))
            ->distinct()
            ->get(['class_id']);

        foreach ($sections as $section) {
            $classIds[] = $section->class_id;
        }

        return $classIds;
    }
}
