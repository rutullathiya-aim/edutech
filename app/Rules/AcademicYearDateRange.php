<?php

namespace App\Rules;

use App\Models\AcademicYear;
use App\Models\Scopes\SchoolScope;
use App\Tenant\CurrentSchool;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Contracts\Validation\DataAwareRule;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;
use Illuminate\Translation\PotentiallyTranslatedString;
use Throwable;

/**
 * Validate maximum academic year duration (18 months) and detect overlapping date ranges within a school.
 */
class AcademicYearDateRange implements DataAwareRule, ValidationRule
{
    /**
     * @var array<string, mixed>
     */
    protected array $data = [];

    public function __construct(
        private readonly ?string $academicYearId = null,
        private readonly ?string $schoolId = null,
        private readonly bool $checkOverlap = true,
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
     * Run the validation rule.
     *
     * @param  Closure(string, ?string=): PotentiallyTranslatedString  $fail
     */
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $rawStart = str_contains($attribute, '.')
            ? data_get($this->data, Str::beforeLast($attribute, '.').'.starts_on')
            : ($this->data['starts_on'] ?? null);

        if (! is_string($rawStart) || ! is_string($value)) {
            return;
        }

        $trimmedStart = trim($rawStart);
        $trimmedEnd = trim($value);

        if ($trimmedStart === '' || $trimmedEnd === '') {
            return;
        }

        try {
            $startDate = CarbonImmutable::createFromFormat('!Y-m-d', $trimmedStart);
            $endDate = CarbonImmutable::createFromFormat('!Y-m-d', $trimmedEnd);
        } catch (Throwable) {
            return;
        }

        if (
            ! $startDate instanceof CarbonImmutable
            || ! $endDate instanceof CarbonImmutable
            || $startDate->toDateString() !== $trimmedStart
            || $endDate->toDateString() !== $trimmedEnd
        ) {
            return;
        }

        $startDate = $startDate->startOfDay();
        $endDate = $endDate->startOfDay();

        if ($endDate->lessThanOrEqualTo($startDate)) {
            return;
        }

        if ($endDate->greaterThan($startDate->addMonthsNoOverflow(18))) {
            $fail(__('The academic year cannot be longer than 18 months.'));

            return;
        }

        if (! $this->checkOverlap) {
            return;
        }

        // Half-open bounds (< next day) keep the comparison index-friendly on MySQL.
        $overlaps = AcademicYear::query()
            ->withoutGlobalScope(SchoolScope::class)
            ->where('school_id', $this->schoolId ?? CurrentSchool::idOrFail())
            ->when(
                $this->academicYearId !== null,
                fn (Builder $query) => $query->where('id', '!=', $this->academicYearId),
            )
            ->where('starts_on', '<', $endDate->addDay()->toDateString())
            ->where('ends_on', '>=', $startDate->toDateString())
            ->exists();

        if ($overlaps) {
            $fail(__('The academic year dates overlap with an existing academic year.'));
        }
    }
}
