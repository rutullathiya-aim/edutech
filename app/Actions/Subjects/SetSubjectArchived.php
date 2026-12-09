<?php

namespace App\Actions\Subjects;

use App\Concerns\InteractsWithTenantActions;
use App\Models\Subject;
use App\Models\User;
use App\Tenant\CurrentSchool;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class SetSubjectArchived
{
    use InteractsWithTenantActions;

    /**
     * Archive or restore a subject in the current school atomically.
     */
    public function handle(User $actor, Subject $subject, bool $archive): Subject
    {
        $schoolId = CurrentSchool::idOrFail();

        if ($subject->school_id !== $schoolId) {
            throw (new ModelNotFoundException)->setModel(Subject::class, [$subject->id]);
        }

        $ability = $archive ? 'archive' : 'restore';
        Gate::forUser($actor)->authorize($ability, $subject);

        return DB::transaction(function () use ($actor, $schoolId, $subject, $archive, $ability): Subject {
            $this->lockSchool($schoolId);
            $this->ensureActiveMember($actor, $schoolId);

            $lockedSubject = Subject::query()
                ->where('school_id', $schoolId)
                ->whereKey($subject->id)
                ->lockForUpdate()
                ->firstOrFail();

            Gate::forUser($actor)->authorize($ability, $lockedSubject);

            if ($archive && ! $lockedSubject->isArchived()) {
                $lockedSubject->archived_at = now();
                $lockedSubject->save();
            } elseif (! $archive && $lockedSubject->isArchived()) {
                $lockedSubject->archived_at = null;
                $lockedSubject->save();
            }

            return $lockedSubject->refresh();
        }, self::TRANSACTION_ATTEMPTS);
    }
}
