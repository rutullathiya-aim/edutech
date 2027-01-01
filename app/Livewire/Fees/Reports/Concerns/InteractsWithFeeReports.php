<?php

namespace App\Livewire\Fees\Reports\Concerns;

use App\Models\AcademicYear;
use App\Models\FeeReceipt;
use App\Models\School;
use App\Models\User;
use App\Tenant\CurrentSchool;
use Flux\Flux;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;

/**
 * Shared access check, filter readers, academic year list, and error handling for the fee report tabs.
 *
 * Filters are typed mixed because they come from the query string and wire:model; the readers below type them.
 *
 * @property-read School $school
 * @property-read EloquentCollection<int, AcademicYear> $academicYears
 */
trait InteractsWithFeeReports
{
    /**
     * Re-authorize viewing fee reports on every Livewire request, exports included.
     */
    public function boot(): void
    {
        $this->authorize('viewAny', FeeReceipt::class);
    }

    /**
     * Resolve the current tenant school.
     */
    #[Computed]
    public function school(): School
    {
        return CurrentSchool::getOrFail();
    }

    /**
     * List school academic years, current first, then newest.
     *
     * @return EloquentCollection<int, AcademicYear>
     */
    #[Computed]
    public function academicYears(): EloquentCollection
    {
        return AcademicYear::query()
            ->select(['id', 'school_id', 'name', 'is_current', 'starts_on'])
            ->orderByDesc('is_current')
            ->orderByDesc('starts_on')
            ->get();
    }

    /**
     * Get the ID of the current academic year, or the newest one, for year filters left blank or invalid.
     */
    protected function defaultYearId(): string
    {
        $defaultYear = $this->academicYears->firstWhere('is_current', true) ?? $this->academicYears->first();

        return $defaultYear instanceof AcademicYear ? $defaultYear->id : '';
    }

    /**
     * Resolve the signed-in user or abort.
     */
    protected function actor(): User
    {
        $actor = auth()->user();

        if (! $actor instanceof User) {
            abort(403);
        }

        return $actor;
    }

    /**
     * Read a text filter, treating anything that is not a string as empty.
     */
    protected function textFilter(mixed $value): string
    {
        return is_string($value) ? trim($value) : '';
    }

    /**
     * Read a ULID filter, or null when it is blank or malformed.
     */
    protected function ulidFilter(mixed $value): ?string
    {
        $text = $this->textFilter($value);

        return Str::isUlid($text) ? $text : null;
    }

    /**
     * Return the ULID when it names one of the school's academic years, else null.
     */
    protected function knownYearId(mixed $value): ?string
    {
        $yearId = $this->ulidFilter($value);

        return $yearId !== null && $this->academicYears->contains('id', $yearId) ? $yearId : null;
    }

    /**
     * Load the full academic year a filter names, or null when it is missing.
     */
    protected function findYear(mixed $value): ?AcademicYear
    {
        $yearId = $this->ulidFilter($value);

        return $yearId !== null ? AcademicYear::query()->find($yearId) : null;
    }

    /**
     * Map an action's validation errors to the first message per filter property.
     *
     * @param  array<string, string>  $fieldMap
     * @return array<string, string>
     */
    protected function firstErrors(ValidationException $exception, array $fieldMap, string $fallbackField): array
    {
        $errors = [];

        foreach ($exception->errors() as $key => $messages) {
            $field = $fieldMap[$key] ?? $fallbackField;
            $errors[$field] ??= (string) ($messages[0] ?? '');
        }

        return $errors;
    }

    /**
     * Report a failed export with a toast.
     */
    protected function exportFailed(ValidationException $exception, string $fallbackMessage): null
    {
        $firstMessage = collect($exception->errors())->flatten()->first();
        Flux::toast(variant: 'danger', text: is_string($firstMessage) ? $firstMessage : $fallbackMessage);

        return null;
    }
}
