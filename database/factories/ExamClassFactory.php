<?php

namespace Database\Factories;

use App\Models\Exam;
use App\Models\ExamClass;
use App\Models\GradeScale;
use App\Models\School;
use App\Models\SchoolClass;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ExamClass>
 */
class ExamClassFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'school_id' => School::factory(),
            'exam_id' => fn (array $attributes) => Exam::factory()->state([
                'school_id' => $attributes['school_id'],
            ]),
            'class_id' => fn (array $attributes) => SchoolClass::factory()->state([
                'school_id' => $attributes['school_id'],
            ]),
            'grade_scale_id' => fn (array $attributes) => GradeScale::factory()->withStandardBands()->state([
                'school_id' => $attributes['school_id'],
            ]),
        ];
    }

    /**
     * Add the given class to the given exam.
     */
    public function forExamAndClass(Exam $exam, SchoolClass $schoolClass): static
    {
        return $this->state([
            'school_id' => $exam->school_id,
            'exam_id' => $exam->id,
            'class_id' => $schoolClass->id,
        ]);
    }
}
