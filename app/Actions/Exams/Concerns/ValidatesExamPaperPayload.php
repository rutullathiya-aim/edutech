<?php

namespace App\Actions\Exams\Concerns;

use App\Enums\SubjectKind;
use App\Enums\SubjectStatus;
use App\Models\AcademicYear;
use App\Models\ExamPaper;
use App\Models\ExamPaperComponent;
use App\Models\Scopes\SchoolScope;
use App\Models\Subject;
use App\Support\IndianDate;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\Validation\Validator as ValidatorInstance;

/**
 * Validation of an exam paper's subject, date, pass marks, and parts.
 *
 * @phpstan-type ExamPaperInput array{
 *     subject_id?: mixed,
 *     exam_date?: mixed,
 *     pass_marks?: mixed,
 *     components?: mixed,
 *     expected_version?: mixed,
 * }
 * @phpstan-type ValidatedComponent array{id: string|null, name: string, max_marks: int, pass_marks: int|null}
 */
trait ValidatesExamPaperPayload
{
    /**
     * Validate a paper's date, pass marks, and parts; a new paper's subject is checked by validateNewPaperSubject().
     *
     * @param  ExamPaperInput  $input
     * @return array{exam_date: CarbonImmutable|null, pass_marks: int|null, components: list<ValidatedComponent>}
     *
     * @throws ValidationException
     */
    protected function validatePaperDetails(array $input, AcademicYear $academicYear, ?ExamPaper $existingPaper): array
    {
        $rawDate = $input['exam_date'] ?? null;
        $rawPassMarks = $input['pass_marks'] ?? null;
        $rawComponents = $input['components'] ?? null;

        $payload = [
            'exam_date' => is_string($rawDate) && trim($rawDate) !== '' ? trim($rawDate) : null,
            'pass_marks' => is_string($rawPassMarks) && trim($rawPassMarks) === '' ? null : (is_string($rawPassMarks) ? trim($rawPassMarks) : $rawPassMarks),
            'components' => is_array($rawComponents) ? array_values(array_map($this->normalizeComponent(...), $rawComponents)) : $rawComponents,
        ];

        $existingComponentIds = $existingPaper instanceof ExamPaper
            ? $existingPaper->components->pluck('id')->all()
            : [];

        $startsOn = $academicYear->starts_on->toDateString();
        $endsOn = $academicYear->ends_on->toDateString();

        $validator = Validator::make($payload, [
            'exam_date' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:'.$startsOn, 'before_or_equal:'.$endsOn],
            'pass_marks' => ['nullable', 'integer', 'min:1', 'max:'.(ExamPaper::MAX_COMPONENTS * ExamPaperComponent::MAX_MARKS_LIMIT)],
            'components' => ['bail', 'required', 'array', 'list', 'min:1', 'max:'.ExamPaper::MAX_COMPONENTS],
            'components.*' => ['array:id,name,max_marks,pass_marks'],
            'components.*.id' => ['nullable', 'string', 'distinct', static function (string $attribute, mixed $value, Closure $fail) use ($existingComponentIds): void {
                if ($value !== null && ! in_array($value, $existingComponentIds, true)) {
                    $fail(__('This part no longer exists. Reopen the paper and try again.'));
                }
            }],
            'components.*.name' => ['bail', 'required', 'string', 'max:30', 'distinct:ignore_case'],
            'components.*.max_marks' => ['bail', 'required', 'integer', 'min:1', 'max:'.ExamPaperComponent::MAX_MARKS_LIMIT],
            'components.*.pass_marks' => ['bail', 'nullable', 'integer', 'min:1', 'max:'.ExamPaperComponent::MAX_MARKS_LIMIT],
        ], [
            'exam_date.date_format' => __('Enter a valid date.'),
            'exam_date.after_or_equal' => __('The date must be within the academic year (:start to :end).', ['start' => IndianDate::format($academicYear->starts_on), 'end' => IndianDate::format($academicYear->ends_on)]),
            'exam_date.before_or_equal' => __('The date must be within the academic year (:start to :end).', ['start' => IndianDate::format($academicYear->starts_on), 'end' => IndianDate::format($academicYear->ends_on)]),
            'pass_marks.integer' => __('Enter pass marks as a whole number.'),
            'pass_marks.min' => __('Pass marks must be at least 1.'),
            'pass_marks.max' => __('Pass marks cannot be more than the maximum marks.'),
            'components.required' => __('Add at least one part.'),
            'components.min' => __('Add at least one part.'),
            'components.max' => __('A paper can have at most :max parts.'),
            'components.*.name.required' => __('Name this part.'),
            'components.*.name.max' => __('A part name may not exceed 30 characters.'),
            'components.*.name.distinct' => __('Each part needs a different name.'),
            'components.*.max_marks.required' => __('Enter the maximum marks.'),
            'components.*.max_marks.integer' => __('Enter the maximum marks as a whole number.'),
            'components.*.max_marks.min' => __('Maximum marks must be at least 1.'),
            'components.*.max_marks.max' => __('Maximum marks cannot be more than :max.'),
            'components.*.pass_marks.integer' => __('Enter pass marks as a whole number.'),
            'components.*.pass_marks.min' => __('Pass marks must be at least 1.'),
            'components.*.pass_marks.max' => __('Pass marks cannot be more than the maximum marks.'),
        ]);

        $validator->after(static function (ValidatorInstance $validator) use ($payload): void {
            if ($validator->errors()->isNotEmpty() || ! is_array($payload['components'])) {
                return;
            }

            foreach ($payload['components'] as $position => $component) {
                $partPassMarks = is_array($component) ? ($component['pass_marks'] ?? null) : null;
                $partMaxMarks = is_array($component) ? ($component['max_marks'] ?? null) : null;

                if (is_numeric($partPassMarks) && is_numeric($partMaxMarks) && (int) $partPassMarks > (int) $partMaxMarks) {
                    $validator->errors()->add("components.{$position}.pass_marks", __('Pass marks cannot be more than this part\'s maximum (:max).', ['max' => (int) $partMaxMarks]));
                }
            }

            if ($payload['pass_marks'] === null) {
                return;
            }

            $totalMaxMarks = 0;

            foreach ($payload['components'] as $component) {
                $totalMaxMarks += is_array($component) && is_numeric($component['max_marks'] ?? null) ? (int) $component['max_marks'] : 0;
            }

            if (is_numeric($payload['pass_marks']) && (int) $payload['pass_marks'] > $totalMaxMarks) {
                $validator->errors()->add('pass_marks', __('Pass marks cannot be more than the maximum marks (:max).', ['max' => $totalMaxMarks]));
            }
        });

        /** @var array{exam_date: string|null, pass_marks: int|string|null, components: list<array{id: string|null, name: string, max_marks: int|string, pass_marks: int|string|null}>} $validated */
        $validated = $validator->validate();

        $components = [];

        foreach ($validated['components'] as $component) {
            $components[] = [
                'id' => $component['id'],
                'name' => $component['name'],
                'max_marks' => (int) $component['max_marks'],
                'pass_marks' => $component['pass_marks'] !== null ? (int) $component['pass_marks'] : null,
            ];
        }

        return [
            'exam_date' => $validated['exam_date'] !== null ? CarbonImmutable::createFromFormat('Y-m-d', $validated['exam_date'])?->startOfDay() : null,
            'pass_marks' => $validated['pass_marks'] !== null ? (int) $validated['pass_marks'] : null,
            'components' => $components,
        ];
    }

    /**
     * Validate a new paper's subject: an active scholastic subject of the school.
     *
     * @throws ValidationException
     */
    protected function validateNewPaperSubject(mixed $subjectId, string $schoolId): Subject
    {
        $subject = is_string($subjectId) && Str::isUlid($subjectId)
            ? Subject::query()
                ->withoutGlobalScope(SchoolScope::class)
                ->where('school_id', $schoolId)
                ->whereKey($subjectId)
                ->first()
            : null;

        if (! $subject instanceof Subject) {
            throw ValidationException::withMessages([
                'subject_id' => __('Select a subject from the list.'),
            ]);
        }

        if ($subject->status !== SubjectStatus::Active || $subject->kind !== SubjectKind::Scholastic) {
            throw ValidationException::withMessages([
                'subject_id' => __('Only active scholastic subjects can have exam papers.'),
            ]);
        }

        return $subject;
    }

    /**
     * Trim a part's fields, leaving anything that is not a part for validation to reject.
     */
    private function normalizeComponent(mixed $component): mixed
    {
        if (! is_array($component)) {
            return $component;
        }

        $id = $component['id'] ?? null;
        $name = $component['name'] ?? null;
        $maxMarks = $component['max_marks'] ?? null;
        $passMarks = $component['pass_marks'] ?? null;

        return [
            'id' => is_string($id) && trim($id) !== '' ? trim($id) : null,
            'name' => is_string($name) ? Str::squish($name) : $name,
            'max_marks' => is_string($maxMarks) ? trim($maxMarks) : $maxMarks,
            'pass_marks' => is_string($passMarks) ? (trim($passMarks) !== '' ? trim($passMarks) : null) : $passMarks,
        ];
    }
}
