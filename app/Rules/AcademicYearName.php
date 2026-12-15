<?php

namespace App\Rules;

use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Contracts\Validation\DataAwareRule;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Contracts\Validation\ValidatorAwareRule;
use Illuminate\Support\Str;
use Illuminate\Translation\PotentiallyTranslatedString;
use Illuminate\Validation\Validator;
use Throwable;

/**
 * Validate academic year name format bounds, sequential suffix, and alignment with the start date year.
 */
class AcademicYearName implements DataAwareRule, ValidationRule, ValidatorAwareRule
{
    private const int MIN_START_YEAR = 1900;

    private const int MAX_START_YEAR = 2100;

    /**
     * @var array<string, mixed>
     */
    protected array $data = [];

    protected ?Validator $validator = null;

    /**
     * @param  int<0, max>  $startYearTolerance  How many years the start date's year may differ from the name's start year.
     */
    public function __construct(
        private readonly int $startYearTolerance = 0,
    ) {}

    /**
     * Set the data under validation.
     *
     * @param  array<string, mixed>  $data
     */
    public function setData(array $data): static
    {
        $this->data = $data;

        return $this;
    }

    /**
     * Set the performing validator instance so tolerance errors attach to starts_on when name is locked.
     */
    public function setValidator(Validator $validator): static
    {
        $this->validator = $validator;

        return $this;
    }

    /**
     * Run the validation rule.
     *
     * @param  Closure(string, ?string=): PotentiallyTranslatedString  $fail
     */
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || preg_match('/^(\d{4})-(\d{2})\z/', $value, $matches) !== 1) {
            return;
        }

        $startYear = (int) $matches[1];

        if ($startYear < self::MIN_START_YEAR || $startYear > self::MAX_START_YEAR) {
            $fail(__('The academic year start year must be between :min and :max.', [
                'min' => self::MIN_START_YEAR,
                'max' => self::MAX_START_YEAR,
            ]));

            return;
        }

        $expectedEnd = str_pad((string) (($startYear + 1) % 100), 2, '0', STR_PAD_LEFT);

        if ($matches[2] !== $expectedEnd) {
            $fail(__('The academic year name must end in -:expected (for example, :example).', [
                'expected' => $expectedEnd,
                'example' => $matches[1].'-'.$expectedEnd,
            ]));

            return;
        }

        $rawStart = str_contains($attribute, '.')
            ? data_get($this->data, Str::beforeLast($attribute, '.').'.starts_on')
            : ($this->data['starts_on'] ?? null);

        if (! is_string($rawStart)) {
            return;
        }

        $trimmedStart = trim($rawStart);

        if ($trimmedStart === '') {
            return;
        }

        try {
            $startDate = CarbonImmutable::createFromFormat('!Y-m-d', $trimmedStart);
        } catch (Throwable) {
            return;
        }

        if (! $startDate instanceof CarbonImmutable || $startDate->toDateString() !== $trimmedStart) {
            return;
        }

        if (abs((int) $startDate->format('Y') - $startYear) <= $this->startYearTolerance) {
            return;
        }

        if ($this->startYearTolerance === 0) {
            $fail(__('The academic year name must begin with the start date year (:year).', [
                'year' => $startDate->format('Y'),
            ]));

            return;
        }

        $message = __('The start date year must be between :min and :max to match the academic year name.', [
            'min' => $startYear - $this->startYearTolerance,
            'max' => $startYear + $this->startYearTolerance,
        ]);

        // When tolerance > 0, the year name is locked by linked records so feedback belongs on starts_on.
        if (isset($this->validator)) {
            $startsOnAttribute = str_contains($attribute, '.')
                ? Str::beforeLast($attribute, '.').'.starts_on'
                : 'starts_on';

            $this->validator->errors()->add($startsOnAttribute, $message);

            return;
        }

        $fail($message);
    }
}
