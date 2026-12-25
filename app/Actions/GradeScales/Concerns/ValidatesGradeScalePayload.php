<?php

namespace App\Actions\GradeScales\Concerns;

use App\Models\GradeScale;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\Validation\Validator as ValidatorInstance;

/**
 * Normalization and validation of a grade scale's name and bands.
 *
 * @phpstan-type GradeScaleInput array{name?: mixed, bands?: mixed, expected_version?: mixed}
 * @phpstan-type ValidatedBand array{grade: string, min_percent: string}
 */
trait ValidatesGradeScalePayload
{
    /**
     * Normalize and validate a grade scale, returning its bands highest first with two-decimal percentages.
     *
     * Grades must be unique, each band's lowest percentage must be unique, and one band must start at 0% so that
     * every mark earns a grade.
     *
     * @param  GradeScaleInput  $input
     * @return array{name: string, bands: list<ValidatedBand>}
     *
     * @throws ValidationException
     */
    protected function validateGradeScalePayload(array $input, string $schoolId, ?string $ignoreScaleId = null): array
    {
        $rawName = $input['name'] ?? null;
        $rawBands = $input['bands'] ?? null;

        $payload = [
            'name' => is_string($rawName) ? trim($rawName) : $rawName,
            'bands' => is_array($rawBands) ? array_values(array_map($this->normalizeBand(...), $rawBands)) : $rawBands,
        ];

        $uniqueName = Rule::unique(GradeScale::class, 'name')->where(static fn ($query) => $query->where('school_id', $schoolId));

        if ($ignoreScaleId !== null) {
            $uniqueName->ignore($ignoreScaleId);
        }

        $validator = Validator::make($payload, [
            'name' => ['bail', 'required', 'string', 'max:40', $uniqueName],
            'bands' => ['bail', 'required', 'array', 'list', 'min:'.GradeScale::MIN_BANDS, 'max:'.GradeScale::MAX_BANDS],
            'bands.*' => ['array:grade,min_percent'],
            'bands.*.grade' => ['bail', 'required', 'string', 'max:5', 'regex:/^[\pL\pN+\-*]+$/u', 'distinct:ignore_case'],
            'bands.*.min_percent' => ['bail', 'required', 'numeric', 'decimal:0,2', 'min:0', 'max:100', 'distinct'],
        ], [
            'name.required' => __('Give the scale a name.'),
            'name.max' => __('The scale name may not exceed 40 characters.'),
            'name.unique' => __('Another grade scale already has this name.'),
            'bands.required' => __('Add the scale\'s grades.'),
            'bands.min' => __('A scale needs at least :min grades.'),
            'bands.max' => __('A scale can have at most :max grades.'),
            'bands.*.grade.required' => __('Enter a grade.'),
            'bands.*.grade.max' => __('A grade may not exceed 5 characters.'),
            'bands.*.grade.regex' => __('Use letters, numbers, +, - or * for a grade.'),
            'bands.*.grade.distinct' => __('Each grade can appear only once.'),
            'bands.*.min_percent.required' => __('Enter the lowest percentage for this grade.'),
            'bands.*.min_percent.numeric' => __('Enter a percentage between 0 and 100.'),
            'bands.*.min_percent.decimal' => __('Use at most two decimal places.'),
            'bands.*.min_percent.min' => __('Enter a percentage between 0 and 100.'),
            'bands.*.min_percent.max' => __('Enter a percentage between 0 and 100.'),
            'bands.*.min_percent.distinct' => __('Two grades cannot start at the same percentage.'),
        ]);

        $validator->after(static function (ValidatorInstance $validator) use ($payload): void {
            if ($validator->errors()->isNotEmpty() || ! is_array($payload['bands'])) {
                return;
            }

            foreach ($payload['bands'] as $band) {
                if (is_array($band) && is_numeric($band['min_percent'] ?? null) && (float) $band['min_percent'] === 0.0) {
                    return;
                }
            }

            $validator->errors()->add('bands', __('The lowest grade must start at 0% so that every mark gets a grade.'));
        });

        /** @var array{name: string, bands: list<array{grade: string, min_percent: int|float|string}>} $validated */
        $validated = $validator->validate();

        $bands = array_map(static fn (array $band): array => [
            'grade' => $band['grade'],
            'min_percent' => number_format((float) $band['min_percent'], 2, '.', ''),
        ], $validated['bands']);

        usort($bands, static fn (array $first, array $second): int => (float) $second['min_percent'] <=> (float) $first['min_percent']);

        return [
            'name' => $validated['name'],
            'bands' => $bands,
        ];
    }

    /**
     * Trim a band's text fields, leaving anything that is not a band for validation to reject.
     */
    private function normalizeBand(mixed $band): mixed
    {
        if (! is_array($band)) {
            return $band;
        }

        $grade = $band['grade'] ?? null;
        $minPercent = $band['min_percent'] ?? null;

        return [
            'grade' => is_string($grade) ? trim($grade) : $grade,
            'min_percent' => is_string($minPercent) ? trim($minPercent) : $minPercent,
        ];
    }
}
