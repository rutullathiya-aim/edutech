<?php

namespace Tests;

use App\Tenant\CurrentSchool;
use Database\Factories\AcademicYearFactory;
use Database\Factories\ExamFactory;
use Database\Factories\ExamPaperComponentFactory;
use Database\Factories\GradeScaleFactory;
use Database\Factories\SchoolClassFactory;
use Database\Factories\SectionFactory;
use Database\Factories\SubjectFactory;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Laravel\Fortify\Features;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        CurrentSchool::forget();
        setPermissionsTeamId(null);
        AcademicYearFactory::resetYearSequence();
        SchoolClassFactory::resetSequence();
        SectionFactory::resetSequence();
        SubjectFactory::resetSequence();
        ExamFactory::resetSequence();
        ExamPaperComponentFactory::resetSequence();
        GradeScaleFactory::resetSequence();
    }

    protected function tearDown(): void
    {
        CurrentSchool::forget();
        setPermissionsTeamId(null);

        parent::tearDown();
    }

    protected function skipUnlessFortifyHas(string $feature, ?string $message = null): void
    {
        if (! Features::enabled($feature)) {
            $this->markTestSkipped($message ?? "Fortify feature [{$feature}] is not enabled.");
        }
    }
}
