<?php

namespace App\Actions\Students;

use App\Actions\Students\Concerns\InteractsWithStudentRecords;
use App\Exceptions\NoCurrentSchoolException;
use App\Models\School;
use App\Models\Student;
use App\Models\User;
use App\Tenant\CurrentSchool;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Throwable;

class UpdateStudentPhoto
{
    use InteractsWithStudentRecords;

    /**
     * Largest photo accepted, in kilobytes.
     */
    public const int MAX_KILOBYTES = 2048;

    /**
     * Replace the student's photo (for ID cards and registers) or remove it when no file is given; photos stay on the private disk.
     *
     * @throws NoCurrentSchoolException
     * @throws AuthorizationException
     * @throws ModelNotFoundException<School|Student>
     * @throws ValidationException
     */
    public function handle(User $actor, Student $student, ?UploadedFile $photo): Student
    {
        $school = CurrentSchool::getOrFail();

        $this->ensureStudentBelongsToSchool($student, $school->id);
        $this->authorizeForSchool($actor, $school->id, 'update', $student);

        $storedPath = null;

        if ($photo !== null) {
            Validator::make(
                ['photo' => $photo],
                ['photo' => ['bail', 'required', 'image', 'mimes:jpg,jpeg,png,webp', 'max:'.self::MAX_KILOBYTES]],
                ['photo.max' => __('The photo must not be larger than 2 MB.')],
            )->validate();

            $storedPath = $photo->store("schools/{$school->id}/students/{$student->id}", Student::PHOTO_DISK);

            if (! is_string($storedPath)) {
                throw ValidationException::withMessages([
                    'photo' => __('The photo could not be saved. Please try again.'),
                ]);
            }
        }

        try {
            /** @var array{0: Student, 1: string|null} $outcome */
            $outcome = $this->transactionWithBackoff(function () use ($actor, $student, $school, $storedPath): array {
                $lockedSchool = $this->lockSchool($school->id);
                $lockedStudent = $this->lockAndAuthorizeStudent($actor, $lockedSchool->id, $student);
                $previousPath = $lockedStudent->photo_path;

                if ($storedPath === null && $previousPath === null) {
                    return [$lockedStudent, null];
                }

                $lockedStudent->photo_path = $storedPath;
                $lockedStudent->save();

                activity('student')
                    ->causedBy($actor)
                    ->performedOn($lockedStudent)
                    ->event($storedPath !== null ? 'photo_updated' : 'photo_removed')
                    ->log($storedPath !== null ? 'Student photo updated' : 'Student photo removed');

                return [$lockedStudent, $previousPath];
            });
        } catch (Throwable $exception) {
            if ($storedPath !== null) {
                Storage::disk(Student::PHOTO_DISK)->delete($storedPath);
            }

            throw $exception;
        }

        [$updatedStudent, $previousPath] = $outcome;

        if ($previousPath !== null && $previousPath !== $storedPath) {
            Storage::disk(Student::PHOTO_DISK)->delete($previousPath);
        }

        return $updatedStudent;
    }
}
