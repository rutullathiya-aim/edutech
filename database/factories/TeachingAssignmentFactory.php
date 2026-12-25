<?php

namespace Database\Factories;

use App\Models\Membership;
use App\Models\School;
use App\Models\Section;
use App\Models\Subject;
use App\Models\TeachingAssignment;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<TeachingAssignment>
 */
class TeachingAssignmentFactory extends Factory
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
            'section_id' => fn (array $attributes) => Section::factory()->state([
                'school_id' => $attributes['school_id'],
            ]),
            'subject_id' => fn (array $attributes) => Subject::factory()->state([
                'school_id' => $attributes['school_id'],
            ]),
            'teacher_user_id' => fn (array $attributes): string => Membership::factory()->create([
                'school_id' => $attributes['school_id'],
            ])->user_id,
        ];
    }

    /**
     * Assign the subject in the given section to the given teacher, who must already be a member of the school.
     */
    public function forSectionAndTeacher(Section $section, User $teacher): static
    {
        return $this->state([
            'school_id' => $section->school_id,
            'section_id' => $section->id,
            'teacher_user_id' => $teacher->id,
        ]);
    }
}
