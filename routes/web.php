<?php

use App\Enums\AcademicsTab;
use App\Http\Controllers\PrintFeeReceiptController;
use App\Http\Controllers\PrintFeeRefundController;
use App\Http\Controllers\PrintParentFeeReceiptController;
use App\Http\Controllers\PrintTuitionFeeCertificateController;
use App\Http\Controllers\ShowInvitationController;
use App\Http\Middleware\SetCurrentSchool;
use App\Livewire\Academics\Index as AcademicsIndex;
use App\Livewire\Attendance\DailyAttendance\Mark as AttendanceMark;
use App\Livewire\Attendance\Index as AttendanceIndex;
use App\Livewire\Dashboard;
use App\Livewire\Dashboards\Guardian as GuardianDashboard;
use App\Livewire\Exams\Index as ExamsIndex;
use App\Livewire\Exams\Marks as ExamsMarks;
use App\Livewire\Exams\Results as ExamsResults;
use App\Livewire\Exams\Show as ExamsShow;
use App\Livewire\Fees\Collect as FeesCollect;
use App\Livewire\Fees\OpeningBalances as FeesOpeningBalances;
use App\Livewire\Fees\Reports\Index as FeesReports;
use App\Livewire\Fees\Setup\Index as FeesSetup;
use App\Livewire\Invitations\Accept as AcceptInvitationPage;
use App\Livewire\Schools\Index as SchoolsIndex;
use App\Livewire\Schools\Register as SchoolsRegister;
use App\Livewire\Staff\Index as StaffIndex;
use App\Livewire\Staff\Show\Index as StaffShow;
use App\Livewire\Students\Create as StudentsCreate;
use App\Livewire\Students\Edit as StudentsEdit;
use App\Livewire\Students\Index as StudentsIndex;
use App\Livewire\Students\Show\Index as StudentsShow;
use App\Models\AttendanceSession;
use App\Models\Exam;
use App\Models\FeeCharge;
use App\Models\FeeHead;
use App\Models\FeeReceipt;
use App\Models\FeeRefund;
use App\Models\Membership;
use App\Models\Student;
use App\Models\User;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;
use Laravel\Fortify\Http\Controllers\PasswordResetLinkController;

Route::domain(config('app.app_domain'))->group(function (): void {
    Route::get('/', fn (): RedirectResponse => Auth::check()
        ? to_route('schools.index')
        : to_route('login'))
        ->name('app.home');

    Route::livewire('register-school', SchoolsRegister::class)
        ->middleware('guest')
        ->name('schools.register');

    // Fortify's reset-link route with a rate limit added; it replaces Fortify's own copy.
    Route::post('forgot-password', [PasswordResetLinkController::class, 'store'])
        ->middleware(['guest:'.config('fortify.guard'), 'throttle:password-reset'])
        ->name('password.email');

    Route::livewire('invitations/accept', AcceptInvitationPage::class)
        ->name('invitations.accept');

    Route::get('invitations/{token}', ShowInvitationController::class)
        ->middleware('throttle:invitation-token')
        ->name('invitations.show');

    Route::middleware(['auth'])->group(function () {
        Route::get('contact/verify', function (Request $request): View|RedirectResponse {
            $user = $request->user();

            if ($user instanceof User && $user->hasVerifiedContact()) {
                return to_route('schools.index');
            }

            if ($user instanceof User && $user->email !== null) {
                return to_route('verification.notice');
            }

            return view('auth.verify-contact');
        })->name('contact.verification.notice');
    });

    Route::middleware(['auth', 'verified.contact'])->group(function () {
        Route::get('dashboard', fn (): RedirectResponse => to_route('schools.index'));

        Route::livewire('schools', SchoolsIndex::class)->name('schools.index');
    });

    Route::prefix('{school}')
        ->whereUlid('school')
        ->middleware(['auth', 'verified.contact', SetCurrentSchool::class])
        ->group(function () {
            Route::livewire('dashboard', Dashboard::class)->name('dashboard');
            Route::livewire('family', GuardianDashboard::class)->name('parent.portal');
            Route::get('family/receipts/{receipt}/print', PrintParentFeeReceiptController::class)
                ->whereUlid('receipt')
                ->name('parent.receipts.print');

            Route::livewire('attendance', AttendanceIndex::class)
                ->can('viewAny', AttendanceSession::class)
                ->name('attendance.index');

            Route::livewire('attendance/{section}/{date}', AttendanceMark::class)
                ->whereUlid('section')
                ->where('date', '\d{4}-\d{2}-\d{2}')
                ->can('viewAny', AttendanceSession::class)
                ->name('attendance.mark');

            Route::livewire('exams', ExamsIndex::class)
                ->can('viewAny', Exam::class)
                ->name('exams.index');

            Route::livewire('exams/{exam}', ExamsShow::class)
                ->whereUlid('exam')
                ->can('viewSetup', Exam::class)
                ->name('exams.show');

            Route::livewire('exams/{exam}/marks/{section}/{paper}', ExamsMarks::class)
                ->whereUlid(['exam', 'section', 'paper'])
                ->can('viewAny', Exam::class)
                ->name('exams.marks');

            Route::livewire('exams/{exam}/results/{section}', ExamsResults::class)
                ->whereUlid(['exam', 'section'])
                ->can('viewAny', Exam::class)
                ->name('exams.results');

            Route::livewire('fees/collect', FeesCollect::class)
                ->can('create', FeeReceipt::class)
                ->name('fees.collect');

            Route::get('fees/receipts/{receipt}/print', [PrintFeeReceiptController::class, 'show'])
                ->whereUlid('receipt')
                ->can('viewAny', FeeReceipt::class)
                ->name('fees.receipts.print');

            Route::post('fees/receipts/{receipt}/print', [PrintFeeReceiptController::class, 'recordPrint'])
                ->whereUlid('receipt')
                ->can('viewAny', FeeReceipt::class)
                ->name('fees.receipts.record-print');

            Route::get('fees/refunds/{refund}/print', [PrintFeeRefundController::class, 'show'])
                ->whereUlid('refund')
                ->can('viewAny', FeeRefund::class)
                ->name('fees.refunds.print');

            Route::get('fees/students/{student}/tuition-certificate/{financialYear}', [PrintTuitionFeeCertificateController::class, 'show'])
                ->whereUlid('student')
                ->whereNumber('financialYear')
                ->can('viewAny', FeeReceipt::class)
                ->name('fees.tuition-certificate');

            Route::livewire('fees/opening-balances', FeesOpeningBalances::class)
                ->can('create', FeeCharge::class)
                ->name('fees.opening-balances');

            Route::livewire('fees/setup', FeesSetup::class)
                ->can('create', FeeHead::class)
                ->name('fees.setup');

            Route::livewire('fees/reports', FeesReports::class)
                ->can('viewAny', FeeReceipt::class)
                ->name('fees.reports');

            Route::livewire('academics', AcademicsIndex::class)
                ->can(AcademicsTab::ABILITY)
                ->name('academics.index');

            Route::livewire('staff', StaffIndex::class)
                ->can('viewAny', Membership::class)
                ->name('staff.index');

            Route::livewire('staff/{membership}', StaffShow::class)
                ->whereUlid('membership')
                ->can('viewAny', Membership::class)
                ->name('staff.show');

            Route::livewire('students', StudentsIndex::class)
                ->can('viewAny', Student::class)
                ->name('students.index');

            Route::livewire('students/create', StudentsCreate::class)
                ->can('create', Student::class)
                ->name('students.create');

            Route::livewire('students/{student}', StudentsShow::class)
                ->whereUlid('student')
                ->can('viewAny', Student::class)
                ->name('students.show');

            Route::livewire('students/{student}/edit', StudentsEdit::class)
                ->whereUlid('student')
                ->can('viewAny', Student::class)
                ->name('students.edit');
        });

    require __DIR__.'/settings.php';
});
