<?php

namespace App\Actions\Subjects;

use App\Concerns\InteractsWithTenantActions;
use App\Enums\SubjectKind;
use App\Models\Subject;
use App\Models\User;
use App\Tenant\CurrentSchool;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class CreateStandardSubjects
{
    use InteractsWithTenantActions;

    /**
     * Standard Indian K-12 scholastic and co-scholastic subject definitions.
     *
     * @var list<array{name: string, kind: SubjectKind}>
     */
    private const array STANDARD_SUBJECTS = [
        ['name' => 'English', 'kind' => SubjectKind::Scholastic],
        ['name' => 'Hindi', 'kind' => SubjectKind::Scholastic],
        ['name' => 'Mathematics', 'kind' => SubjectKind::Scholastic],
        ['name' => 'Science', 'kind' => SubjectKind::Scholastic],
        ['name' => 'Social Science', 'kind' => SubjectKind::Scholastic],
        ['name' => 'EVS', 'kind' => SubjectKind::Scholastic],
        ['name' => 'Computer Science', 'kind' => SubjectKind::Scholastic],
        ['name' => 'Sanskrit', 'kind' => SubjectKind::Scholastic],
        ['name' => 'Physics', 'kind' => SubjectKind::Scholastic],
        ['name' => 'Chemistry', 'kind' => SubjectKind::Scholastic],
        ['name' => 'Biology', 'kind' => SubjectKind::Scholastic],
        ['name' => 'Accountancy', 'kind' => SubjectKind::Scholastic],
        ['name' => 'Business Studies', 'kind' => SubjectKind::Scholastic],
        ['name' => 'Economics', 'kind' => SubjectKind::Scholastic],
        ['name' => 'Art Education', 'kind' => SubjectKind::CoScholastic],
        ['name' => 'Health & Physical Education', 'kind' => SubjectKind::CoScholastic],
        ['name' => 'Work Education', 'kind' => SubjectKind::CoScholastic],
    ];

    /**
     * Create missing standard subjects for the current school within one transaction.
     *
     * @return Collection<int, Subject>
     */
    public function handle(?User $actor = null): Collection
    {
        $schoolId = CurrentSchool::idOrFail();

        if ($actor instanceof User) {
            Gate::forUser($actor)->authorize('create', Subject::class);
        }

        return DB::transaction(function () use ($actor, $schoolId): Collection {
            $this->lockSchool($schoolId, requireActive: $actor instanceof User);

            if ($actor instanceof User) {
                $this->ensureActiveMember($actor, $schoolId);
                Gate::forUser($actor)->authorize('create', Subject::class);
            }

            $existingNames = Subject::query()
                ->where('school_id', $schoolId)
                ->lockForUpdate()
                ->pluck('name')
                ->all();

            /** @var Collection<int, Subject> $created */
            $created = new Collection;

            foreach (self::STANDARD_SUBJECTS as $definition) {
                if (in_array($definition['name'], $existingNames, true)) {
                    continue;
                }

                $created->push(Subject::create([
                    'name' => $definition['name'],
                    'code' => null,
                    'kind' => $definition['kind'],
                ]));
            }

            return $created;
        }, self::TRANSACTION_ATTEMPTS);
    }
}
