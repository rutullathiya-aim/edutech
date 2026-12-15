<?php

namespace App\Actions\Subjects;

use App\Concerns\InteractsWithTenantActions;
use App\Models\ClassSubject;
use App\Models\SchoolClass;
use App\Models\Subject;
use App\Models\User;
use App\Tenant\CurrentSchool;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use InvalidArgumentException;
use LogicException;

class SyncClassSubjects
{
    use InteractsWithTenantActions;

    /**
     * Atomically sync one class's subject curriculum in place to preserve existing IDs and audit history.
     *
     * @param  list<array{subject_id: string, is_optional?: bool, sort_order: int}>  $items
     * @return Collection<int, ClassSubject>
     */
    public function handle(SchoolClass $schoolClass, array $items, ?User $actor = null): Collection
    {
        $schoolId = CurrentSchool::idOrFail();

        if ($actor instanceof User) {
            Gate::forUser($actor)->authorize('manageCurriculum', Subject::class);
        }

        if ($schoolClass->school_id !== $schoolId) {
            throw new LogicException('Cannot sync subjects for a class belonging to another school.');
        }

        return DB::transaction(function () use ($actor, $schoolId, $schoolClass, $items): Collection {
            $this->lockSchool($schoolId);

            if ($actor instanceof User) {
                $this->ensureActiveMember($actor, $schoolId);
                Gate::forUser($actor)->authorize('manageCurriculum', Subject::class);
            }

            $lockedClass = SchoolClass::query()
                ->where('school_id', $schoolId)
                ->whereKey($schoolClass->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($lockedClass->isInactive()) {
                throw new LogicException('Cannot manage curriculum for an inactive class.');
            }

            $subjectIds = array_column($items, 'subject_id');

            if (count($subjectIds) !== count(array_unique($subjectIds))) {
                throw new InvalidArgumentException('A subject cannot appear more than once for the same class.');
            }

            $sortedSubjectIds = $subjectIds;
            sort($sortedSubjectIds);

            $subjects = $sortedSubjectIds === []
                ? new Collection
                : Subject::query()
                    ->where('school_id', $schoolId)
                    ->whereIn('id', $sortedSubjectIds)
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get()
                    ->keyBy('id');

            foreach ($items as $item) {
                /** @var Subject|null $subject */
                $subject = $subjects->get($item['subject_id']);

                if (! $subject instanceof Subject) {
                    throw new LogicException('Subject does not belong to the current school or does not exist.');
                }

                if ($subject->isArchived()) {
                    throw new LogicException("Cannot assign archived subject '{$subject->name}'.");
                }

                if ($item['sort_order'] < 0) {
                    throw new InvalidArgumentException('Subject sort order cannot be negative.');
                }
            }

            $existingBySubject = ClassSubject::query()
                ->where('school_id', $schoolId)
                ->where('class_id', $lockedClass->id)
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('subject_id');

            $submittedSubjectLookup = array_flip($subjectIds);

            foreach ($existingBySubject as $subjectId => $existingRow) {
                if (! isset($submittedSubjectLookup[$subjectId])) {
                    $existingRow->delete();
                }
            }

            /** @var Collection<int, ClassSubject> $synced */
            $synced = new Collection;

            foreach ($items as $item) {
                $isOptional = (bool) ($item['is_optional'] ?? false);
                $existingRow = $existingBySubject->get($item['subject_id']);

                if ($existingRow instanceof ClassSubject) {
                    $existingRow->is_optional = $isOptional;
                    $existingRow->sort_order = $item['sort_order'];

                    if ($existingRow->isDirty()) {
                        $existingRow->save();
                    }

                    $synced->push($existingRow);

                    continue;
                }

                $synced->push(ClassSubject::create([
                    'class_id' => $lockedClass->id,
                    'subject_id' => $item['subject_id'],
                    'is_optional' => $isOptional,
                    'sort_order' => $item['sort_order'],
                ]));
            }

            return $synced->sortBy('sort_order')->values();
        }, self::TRANSACTION_ATTEMPTS);
    }
}
