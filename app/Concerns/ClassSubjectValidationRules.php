<?php

namespace App\Concerns;

use App\Models\SchoolClass;
use App\Models\Subject;
use App\Tenant\CurrentSchool;
use Closure;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Exists;

trait ClassSubjectValidationRules
{
    /**
     * Get the validation rules used to sync one class's subject curriculum.
     *
     * @return array<string, array<int, Closure|Exists|string>>
     */
    protected function classSubjectSyncRules(): array
    {
        $schoolId = CurrentSchool::idOrFail();

        return [
            'class_id' => [
                'bail',
                'required',
                'string',
                Rule::exists(SchoolClass::class, 'id')
                    ->where(fn ($query) => $query->where('school_id', $schoolId)),
                static function (string $attribute, mixed $value, Closure $fail): void {
                    if (! is_string($value)) {
                        return;
                    }

                    if (SchoolClass::find($value)?->isInactive()) {
                        $fail(__('The selected class is inactive.'));
                    }
                },
            ],
            'items' => ['bail', 'array'],
            'items.*.subject_id' => [
                'bail',
                'required',
                'string',
                'distinct',
                Rule::exists(Subject::class, 'id')
                    ->where(fn ($query) => $query->where('school_id', $schoolId)),
                static function (string $attribute, mixed $value, Closure $fail): void {
                    if (! is_string($value)) {
                        return;
                    }

                    if (Subject::find($value)?->isArchived()) {
                        $fail(__('An archived subject cannot be assigned to a class.'));
                    }
                },
            ],
            'items.*.is_optional' => ['bail', 'required', 'boolean'],
            'items.*.sort_order' => ['bail', 'required', 'integer', 'min:0', 'max:200'],
        ];
    }
}
