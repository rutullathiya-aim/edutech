<?php

namespace Database\Factories;

use App\Models\Exam;
use App\Models\ExamClass;
use App\Models\ExamPaper;
use App\Models\ExamPaperComponent;
use App\Models\School;
use App\Models\Scopes\SchoolScope;
use App\Models\Subject;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ExamPaper>
 */
class ExamPaperFactory extends Factory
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
            'exam_class_id' => fn (array $attributes) => ExamClass::factory()->state([
                'school_id' => $attributes['school_id'],
            ]),
            'exam_id' => fn (array $attributes): ?string => ExamClass::withoutGlobalScope(SchoolScope::class)
                ->whereKey($attributes['exam_class_id'])
                ->value('exam_id'),
            'academic_year_id' => fn (array $attributes): ?string => Exam::withoutGlobalScope(SchoolScope::class)
                ->whereKey($attributes['exam_id'])
                ->value('academic_year_id'),
            'subject_id' => fn (array $attributes) => Subject::factory()->state([
                'school_id' => $attributes['school_id'],
            ]),
            'exam_date' => null,
            'pass_marks' => null,
        ];
    }

    /**
     * Set the paper for the given exam class.
     */
    public function forExamClass(ExamClass $examClass): static
    {
        return $this->state([
            'school_id' => $examClass->school_id,
            'exam_class_id' => $examClass->id,
        ]);
    }

    /**
     * Give the paper one unsplit part carrying all of its marks.
     */
    public function withTotal(int $maxMarks = 100): static
    {
        return $this->withComponents([
            ['name' => ExamPaper::DEFAULT_COMPONENT_NAME, 'max_marks' => $maxMarks],
        ]);
    }

    /**
     * Split the paper's marks into the given parts once it is created, each with optional pass marks of its own.
     *
     * @param  list<array{name: string, max_marks: int, pass_marks?: int|null}>  $components
     */
    public function withComponents(array $components): static
    {
        return $this->afterCreating(function (ExamPaper $paper) use ($components): void {
            foreach ($components as $position => $component) {
                $paperComponent = new ExamPaperComponent([
                    'exam_paper_id' => $paper->id,
                    'name' => $component['name'],
                    'max_marks' => $component['max_marks'],
                    'pass_marks' => $component['pass_marks'] ?? null,
                    'sort_order' => $position + 1,
                ]);
                $paperComponent->school_id = $paper->school_id;
                $paperComponent->save();
            }
        });
    }
}
