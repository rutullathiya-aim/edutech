<?php

namespace Database\Factories;

use App\Enums\ExamMarkStatus;
use App\Models\Enrollment;
use App\Models\ExamMark;
use App\Models\ExamPaperComponent;
use App\Models\School;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ExamMark>
 */
class ExamMarkFactory extends Factory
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
            'exam_paper_component_id' => fn (array $attributes) => ExamPaperComponent::factory()->state([
                'school_id' => $attributes['school_id'],
            ]),
            'enrollment_id' => fn (array $attributes) => Enrollment::factory()->state([
                'school_id' => $attributes['school_id'],
            ]),
            'status' => ExamMarkStatus::Present,
            'marks' => '50.00',
        ];
    }

    /**
     * Record the given student's marks for the given component.
     */
    public function forComponentAndEnrollment(ExamPaperComponent $component, Enrollment $enrollment): static
    {
        return $this->state([
            'school_id' => $component->school_id,
            'exam_paper_component_id' => $component->id,
            'enrollment_id' => $enrollment->id,
        ]);
    }

    /**
     * Mark the student absent for the component.
     */
    public function absent(): static
    {
        return $this->state([
            'status' => ExamMarkStatus::Absent,
            'marks' => null,
        ]);
    }

    /**
     * Mark the student exempt from the component.
     */
    public function exempt(): static
    {
        return $this->state([
            'status' => ExamMarkStatus::Exempt,
            'marks' => null,
        ]);
    }
}
