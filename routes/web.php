<?php

use App\Http\Controllers\HiController;
use Illuminate\Support\Facades\Route;

Route::post('/language', function (\Illuminate\Http\Request $request) {
    $data = $request->validate(['locale' => ['required', 'in:en,km,zh']]);
    $request->session()->put('locale', $data['locale']);

    return back();
})->name('language.update');

Route::get('/', function () {
    return redirect()->route(auth()->check() ? 'dashboard' : 'login');
});
Route::get('hi/{name}', [HiController::class, 'greet']);

use App\Http\Controllers\AuthController;
use App\Http\Controllers\CustomerController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\ClassGroupController;
use App\Http\Controllers\ClassroomController;
use App\Http\Controllers\SchoolModuleController;
use App\Http\Controllers\StudentController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\TimetableController;

// Route::get('/customers', [CustomerController::class, 'index'])->name('customers.index');
// Route::get('/customers/create', [CustomerController::class, 'create'])->name('customers.create');
// Route::post('/customers', [CustomerController::class, 'store'])->name('customers.store');
// Route::get('/customers/{id}', [CustomerController::class, 'show'])->name('customers.show');
// Route::get('/customers/{id}/edit/', [CustomerController::class, 'edit'])->name('customers.edit');
// Route::patch('/customers/{id}', [CustomerController::class, 'update'])->name('customers.update');
// Route::delete('/customers/{id}', [CustomerController::class,'destroy'])->name('customers.destroy');
Route::resource('/customers', CustomerController::class)->middleware(['auth', 'role:administrator']);

Route::middleware('guest')->group(function () {
    Route::view('/login', 'school.auth.login')->name('login');
    Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:login');
});
Route::middleware(['auth', 'role:administrator,teacher,student,parent', \App\Http\Middleware\StudentWorkspace::class])->group(function () {
    Route::put('/school/profile/name', [\App\Http\Controllers\SchoolProfileController::class, 'updateName'])->middleware('role:administrator')->name('school-profile.name.update');
    Route::post('/school/profile/logo', [\App\Http\Controllers\SchoolProfileController::class, 'updateLogo'])->middleware('role:administrator')->name('school-profile.logo.update');
    Route::delete('/school/profile/logo', [\App\Http\Controllers\SchoolProfileController::class, 'removeLogo'])->middleware('role:administrator')->name('school-profile.logo.destroy');
    Route::get('/school/profile/logo', [\App\Http\Controllers\SchoolProfileController::class, 'logo'])->name('school-profile.logo');
    Route::get('/attendance-settings', [\App\Http\Controllers\AttendanceSessionSettingController::class, 'edit'])->middleware('role:administrator')->name('attendance-settings.edit');
    Route::put('/attendance-settings', [\App\Http\Controllers\AttendanceSessionSettingController::class, 'update'])->middleware('role:administrator')->name('attendance-settings.update');
    Route::post('/attendance-settings/days-off', [\App\Http\Controllers\AttendanceSessionSettingController::class, 'storeDayOff'])->middleware('role:administrator')->name('attendance-settings.days-off.store');
    Route::patch('/attendance-settings/days-off/{dayOff}/cancel', [\App\Http\Controllers\AttendanceSessionSettingController::class, 'cancelDayOff'])->middleware('role:administrator')->name('attendance-settings.days-off.cancel');
    Route::get('/school/days-off/announcements', [\App\Http\Controllers\AttendanceSessionSettingController::class, 'dayOffAnnouncements'])->name('school.days-off.announcements');
    Route::get('/school/tuition/announcements', \App\Http\Controllers\TuitionPaymentNoticeController::class)
        ->middleware('role:student,parent')->name('school.tuition.announcements');
    Route::get('/school/map', [\App\Http\Controllers\SchoolMapController::class, 'index'])->name('school.map');
    Route::post('/school/map/locations', [\App\Http\Controllers\SchoolMapController::class, 'store'])->middleware('role:administrator')->name('school.map.locations.store');
    Route::post('/school/map/set-location', [\App\Http\Controllers\SchoolMapController::class, 'setFromMap'])->middleware('role:administrator')->name('school.map.set-location');
    Route::post('/school/map/locations/{location}/activate', [\App\Http\Controllers\SchoolMapController::class, 'activate'])->middleware('role:administrator')->name('school.map.locations.activate');
    Route::patch('/school/map/locations/{location}/radius', [\App\Http\Controllers\SchoolMapController::class, 'updateRadius'])->middleware('role:administrator')->name('school.map.locations.radius');
    Route::delete('/school/map/locations/{location}', [\App\Http\Controllers\SchoolMapController::class, 'destroy'])->middleware('role:administrator')->name('school.map.locations.destroy');
    Route::get('/school/map/scan-state', [\App\Http\Controllers\SchoolMapController::class, 'scanState'])->middleware('role:teacher')->name('school.map.scan-state');
    Route::post('/school/map/scan', [\App\Http\Controllers\SchoolMapController::class, 'scan'])->middleware(['role:administrator,teacher', 'throttle:12,1'])->name('school.map.scan');
    Route::get('/school/timetables', [\App\Http\Controllers\UnifiedTimetableController::class, 'index'])->name('timetables.index');
    Route::get('/school/timetables/data', [\App\Http\Controllers\UnifiedTimetableController::class, 'data'])->name('timetables.data');
    Route::middleware('role:administrator')->prefix('school/timetables')->group(function () {
        Route::get('/class-records', [\App\Http\Controllers\UnifiedTimetableController::class, 'classRecords'])->name('timetables.class-records');
        Route::post('/class-records/copy-schedule', [\App\Http\Controllers\UnifiedTimetableController::class, 'copyClassSchedule'])->name('timetables.class-records.copy-schedule');
        Route::put('/class-records/fill', [\App\Http\Controllers\UnifiedTimetableController::class, 'fillStoppedSlots'])->name('timetables.class-records.fill');
        Route::put('/class-records/catalog', [\App\Http\Controllers\UnifiedTimetableController::class, 'placeCatalogSubject'])->name('timetables.class-records.catalog');
        Route::put('/class-records/swap', [\App\Http\Controllers\UnifiedTimetableController::class, 'swapSubjects'])->name('timetables.class-records.swap');
        Route::put('/class-records/bin', [\App\Http\Controllers\UnifiedTimetableController::class, 'binClassLesson'])->name('timetables.class-records.bin');
        Route::put('/class-records/allocate', [\App\Http\Controllers\UnifiedTimetableController::class, 'allocateSubject'])->name('timetables.class-records.allocate');
        Route::put('/class-records/remove-subject', [\App\Http\Controllers\UnifiedTimetableController::class, 'removeClassSubject'])->name('timetables.class-records.remove-subject');
        Route::post('/class-records/transfer', [\App\Http\Controllers\UnifiedTimetableController::class, 'transferClassHour'])->name('timetables.class-transfer');
        Route::get('/schedule-settings', [\App\Http\Controllers\UnifiedTimetableController::class, 'scheduleSettings'])->name('timetables.schedule-settings');
        Route::post('/schedule-settings/program-subject', [\App\Http\Controllers\UnifiedTimetableController::class, 'changeProgramSubject'])->name('timetables.schedule-settings.program-subject');
        Route::post('/schedule-settings/subjects', [\App\Http\Controllers\UnifiedTimetableController::class, 'addScheduleSubject'])->name('timetables.schedule-settings.subjects.store');
        Route::post('/schedule-settings/subjects/remove', [\App\Http\Controllers\UnifiedTimetableController::class, 'removeScheduleSubjects'])->name('timetables.schedule-settings.subjects.remove');
        Route::post('/schedule-settings/transfer-hour', [\App\Http\Controllers\UnifiedTimetableController::class, 'transferScheduleSubjectHour'])->name('timetables.schedule-settings.transfer-hour');
        Route::post('/schedule-settings/restore-hours', [\App\Http\Controllers\UnifiedTimetableController::class, 'restoreScheduleSubjectHours'])->name('timetables.schedule-settings.restore-hours');
        Route::post('/schedule-settings/save-hours', [\App\Http\Controllers\UnifiedTimetableController::class, 'saveScheduleSubjectHours'])->name('timetables.schedule-settings.save-hours');
        Route::post('/schedule-settings/follow', [\App\Http\Controllers\UnifiedTimetableController::class, 'followScheduleSubjectHours'])->name('timetables.schedule-settings.follow');
        Route::post('/schedule-settings/restore-follow', [\App\Http\Controllers\UnifiedTimetableController::class, 'restoreFollowScheduleSubjectHours'])->name('timetables.schedule-settings.restore-follow');
        Route::get('/teacher-sessions', [\App\Http\Controllers\UnifiedTimetableController::class, 'teacherSessions'])->name('timetables.teacher-sessions');
        Route::post('/teacher-sessions/subject/{subject}', [\App\Http\Controllers\UnifiedTimetableController::class, 'changeClassTeacher'])->name('timetables.teacher-sessions.change-class');
        Route::post('/teacher-sessions/lessons/{lesson}', [\App\Http\Controllers\UnifiedTimetableController::class, 'assignLessonTeacher'])->whereNumber('lesson')->name('timetables.teacher-sessions.assign-lesson');
        Route::post('/teacher-sessions/{teacher}', [\App\Http\Controllers\UnifiedTimetableController::class, 'saveTeacherProgram'])->name('timetables.teacher-sessions.store');
        Route::post('/reset', [\App\Http\Controllers\TimetableResetController::class, 'reset'])->middleware('throttle:5,1')->name('timetables.reset');
        Route::post('/reset-class', [\App\Http\Controllers\TimetableResetController::class, 'resetClass'])->middleware('throttle:5,1')->name('timetables.reset-class');
        Route::put('/reset-class/{batch}/draft', [\App\Http\Controllers\TimetableResetController::class, 'updateClassDraft'])->whereUuid('batch')->name('timetables.reset-class.draft');
        Route::put('/reset-class/{batch}/draft/transfer', [\App\Http\Controllers\TimetableResetController::class, 'transferDraftHour'])->whereUuid('batch')->name('timetables.reset-class.transfer');
        Route::get('/reset-class/{batch}/draft/{slot}/teachers', [\App\Http\Controllers\TimetableResetController::class, 'draftTeacherCandidates'])->whereUuid('batch')->name('timetables.reset-class.teachers');
        Route::get('/reset-class/{batch}/draft/{slot}/teachers/{teacher}/availability', [\App\Http\Controllers\TimetableResetController::class, 'draftTeacherAvailability'])->whereUuid('batch');
        Route::put('/reset-class/{batch}/draft/{slot}/teachers', [\App\Http\Controllers\TimetableResetController::class, 'assignDraftTeacher'])->whereUuid('batch');
        Route::post('/restore', [\App\Http\Controllers\TimetableResetController::class, 'restore'])->name('timetables.restore');
        Route::post('/renew', [\App\Http\Controllers\TimetableResetController::class, 'renew'])->name('timetables.renew');
        Route::put('/reset-password', [\App\Http\Controllers\TimetableResetController::class, 'updatePassword'])->middleware('throttle:5,1')->name('timetables.reset-password');
        Route::post('/curriculum/setup', [\App\Http\Controllers\UnifiedTimetableController::class, 'setupCurriculum'])->name('timetables.curriculum.setup');
        Route::get('/school-audit', [\App\Http\Controllers\UnifiedTimetableController::class, 'schoolAudit'])->name('timetables.school-audit');
        Route::get('/rooms/review', [\App\Http\Controllers\TimetableRoomController::class, 'review'])->name('timetables.rooms.review');
        Route::post('/rooms/preview', [\App\Http\Controllers\TimetableRoomController::class, 'preview'])->name('timetables.rooms.preview');
        Route::post('/rooms/confirm', [\App\Http\Controllers\TimetableRoomController::class, 'confirm'])->name('timetables.rooms.confirm');
        Route::get('/diagnostics', [\App\Http\Controllers\UnifiedTimetableController::class, 'diagnostics'])->name('timetables.diagnostics');
        Route::get('/lessons/create', [\App\Http\Controllers\UnifiedTimetableController::class, 'form'])->name('timetables.lessons.create');
        Route::get('/lessons/options', [\App\Http\Controllers\UnifiedTimetableController::class, 'options'])->name('timetables.lessons.options');
        Route::get('/teacher-slot-options', [\App\Http\Controllers\UnifiedTimetableController::class, 'teacherSlotOptions'])->name('timetables.teacher-slot-options');
        Route::get('/teacher-slot-options/{subject}/candidates', [\App\Http\Controllers\UnifiedTimetableController::class, 'replacementCandidates'])->name('timetables.teacher-slot-candidates');
        Route::put('/teacher-slot-options/{subject}/teacher', [\App\Http\Controllers\UnifiedTimetableController::class, 'replaceTeacherForSubject'])->name('timetables.teacher-slot-replace');
        Route::post('/lessons/auto-fill', [\App\Http\Controllers\UnifiedTimetableController::class, 'autoFill'])->name('timetables.lessons.auto-fill');
        Route::post('/lessons', [\App\Http\Controllers\UnifiedTimetableController::class, 'store'])->name('timetables.lessons.store');
        Route::get('/lessons/{lesson}/edit', [\App\Http\Controllers\UnifiedTimetableController::class, 'form'])->name('timetables.lessons.edit');
        Route::put('/lessons/{lesson}', [\App\Http\Controllers\UnifiedTimetableController::class, 'update'])->name('timetables.lessons.update');
        Route::post('/lessons/{lesson}/cancel', [\App\Http\Controllers\UnifiedTimetableController::class, 'cancel'])->name('timetables.lessons.cancel');
        Route::get('/lessons/{lesson}/conflicts', [\App\Http\Controllers\UnifiedTimetableController::class, 'conflicts'])->name('timetables.conflicts');
        Route::post('/generate/preview', [\App\Http\Controllers\UnifiedTimetableController::class, 'preview'])->name('timetables.generate.preview');
        Route::post('/generate/confirm', [\App\Http\Controllers\UnifiedTimetableController::class, 'confirm'])->name('timetables.generate.confirm');
    });
    Route::get('/fees/qr', [\App\Http\Controllers\FeePaymentController::class, 'qr'])->name('fees.qr');
    Route::post('/fees/qr', [\App\Http\Controllers\FeePaymentController::class, 'uploadQr'])->name('fees.qr.upload');
    Route::get('/fees/{fee}/pay', [\App\Http\Controllers\FeePaymentController::class, 'show'])->whereNumber('fee')->name('fees.pay');
    Route::post('/fees/{fee}/checkout', [\App\Http\Controllers\FeePaymentController::class, 'checkout'])->whereNumber('fee')->name('fees.checkout');
    Route::post('/fees/{fee}/confirm', [\App\Http\Controllers\FeePaymentController::class, 'confirm'])->whereNumber('fee')->name('fees.confirm');
    Route::get('/fees/{fee}/status', [\App\Http\Controllers\FeePaymentController::class, 'status'])->whereNumber('fee')->name('fees.status');
    Route::get('/students/{student}/enrollment-payment', [\App\Http\Controllers\EnrollmentPaymentController::class, 'show'])->name('students.enrollment-payment');
    Route::post('/students/{student}/enrollment-payment', [\App\Http\Controllers\EnrollmentPaymentController::class, 'store'])->name('students.enrollment-payment.store');
    Route::post('/logout', [AuthController::class, 'logout'])->name('logout');
    Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::put('/profile', [ProfileController::class, 'update'])->name('profile.update');
    Route::delete('/profile/photo', [ProfileController::class, 'removePhoto'])->name('profile.photo.destroy');
    Route::get('/profile/photo', [ProfileController::class, 'photo'])->name('profile.photo');
    Route::get('/attendance/people/{kind}/{status}', [DashboardController::class, 'attendancePeople'])->where('kind', 'students|teachers')->where('status', 'present|absent|late|excused')->name('attendance.people');
    Route::get('/attendance/student-history', [DashboardController::class, 'attendanceHistory'])->middleware('role:teacher')->name('attendance.student-history');
    Route::post('/classrooms/{classroom}/study-with', [ClassroomController::class, 'studyWith'])->middleware('role:administrator,teacher')->name('classrooms.study-with');
    Route::get('/classrooms/{classroom}/matching-class', [ClassroomController::class, 'matchingClass'])->middleware('role:administrator,teacher')->name('classrooms.matching-class');
    Route::get('/dashboard/data', [DashboardController::class, 'data'])->name('dashboard.data');
    Route::get('/dashboard/teaching-schedule', [DashboardController::class, 'teachingSchedule'])->middleware('role:teacher')->name('dashboard.teaching-schedule');
    Route::get('/dashboard', DashboardController::class)->name('dashboard');
    Route::get('/class-announcements/new/{schoolClass?}', [\App\Http\Controllers\ClassAnnouncementController::class, 'create'])->whereNumber('schoolClass')->middleware('role:teacher')->name('class-announcements.create');
    Route::post('/class-announcements/{schoolClass}', [\App\Http\Controllers\ClassAnnouncementController::class, 'store'])->whereNumber('schoolClass')->middleware('role:teacher')->name('class-announcements.store');
    Route::put('/dashboard/class-attendance/{schedule}/{student}', [DashboardController::class, 'saveTeachingAttendance'])->whereNumber('schedule')->middleware('role:teacher')->name('dashboard.class-attendance.update');
    Route::post('/dashboard/salary-advance-requests', [\App\Http\Controllers\SchoolExpenseController::class, 'requestAdvance'])->middleware('role:teacher')->name('dashboard.advance-requests.store');
    Route::get('/dashboard/salary-advance-requests', [\App\Http\Controllers\SchoolExpenseController::class, 'advanceRequestHistory'])->middleware('role:teacher')->name('dashboard.advance-requests.history');
    Route::post('/dashboard/salary-advance-requests/{advanceRequest}/cancel', [\App\Http\Controllers\SchoolExpenseController::class, 'cancelAdvanceRequest'])->middleware('role:teacher')->name('dashboard.advance-requests.cancel');
    Route::post('/dashboard/attendance/all-present', [DashboardController::class, 'markAllPresent'])->middleware('role:administrator')->name('dashboard.attendance.all-present');
    Route::post('/dashboard/attendance/random', [DashboardController::class, 'randomAttendance'])->middleware('role:administrator')->name('dashboard.attendance.random');
    Route::post('/dashboard/teacher-attendance/{action}', [\App\Http\Controllers\TeacherAttendanceController::class, 'bulk'])->where('action', 'all-present|random|scan-in|scan-out')->middleware('role:administrator')->name('dashboard.teacher-attendance.bulk');
    Route::get('/teacher-attendance/monthly', [\App\Http\Controllers\TeacherAttendanceController::class, 'monthly'])->name('teacher-attendance.monthly');
    Route::get('/teacher-attendance', [\App\Http\Controllers\TeacherAttendanceController::class, 'index'])->name('teacher-attendance.index');
    Route::get('/teacher-excuses', [\App\Http\Controllers\TeacherExcuseController::class, 'index'])->middleware('role:administrator,teacher')->name('teacher-excuses.index');
    Route::get('/teacher-excuses/count', [\App\Http\Controllers\TeacherExcuseController::class, 'count'])->middleware('role:administrator')->name('teacher-excuses.count');
    Route::get('/teacher-excuses/review-notification', [\App\Http\Controllers\TeacherExcuseController::class, 'reviewNotification'])->middleware('role:teacher')->name('teacher-excuses.notification');
    Route::post('/teacher-excuses/{excuse}/review-seen', [\App\Http\Controllers\TeacherExcuseController::class, 'markReviewSeen'])->middleware('role:teacher')->name('teacher-excuses.notification.seen');
    Route::post('/teacher-excuses', [\App\Http\Controllers\TeacherExcuseController::class, 'store'])->middleware('role:teacher')->name('teacher-excuses.store');
    Route::patch('/teacher-excuses/{excuse}', [\App\Http\Controllers\TeacherExcuseController::class, 'review'])->middleware('role:administrator')->name('teacher-excuses.review');
    Route::post('/teacher-attendance', [\App\Http\Controllers\TeacherAttendanceController::class, 'store'])->middleware('role:administrator')->name('teacher-attendance.store');
    Route::get('/reports', [DashboardController::class, 'reports'])->middleware('role:administrator,teacher')->name('reports');
    Route::middleware('role:administrator')->prefix('employee-salaries')->name('employee-salaries.')->group(function () {
        Route::get('/', [\App\Http\Controllers\EmployeeSalaryController::class, 'index'])->name('index');
        Route::get('/attendance', [\App\Http\Controllers\EmployeeSalaryController::class, 'attendance'])->name('attendance');
        Route::get('/teacher-reports', [\App\Http\Controllers\EmployeeSalaryController::class, 'teacherReports'])->name('teacher-reports');
        Route::put('/salary-rates', [\App\Http\Controllers\EmployeeSalaryController::class, 'updateSalaryRates'])->name('salary-rates.update');
        Route::put('/weekend-settings', [\App\Http\Controllers\EmployeeSalaryController::class, 'updateWeekendSalary'])->name('weekend-settings.update');
        Route::post('/{teacher}/attendance', [\App\Http\Controllers\EmployeeSalaryController::class, 'saveAttendance'])->whereNumber('teacher')->name('attendance.store');
        Route::get('/{teacher}', [\App\Http\Controllers\EmployeeSalaryController::class, 'show'])->whereNumber('teacher')->name('show');
        Route::put('/{teacher}', [\App\Http\Controllers\EmployeeSalaryController::class, 'update'])->whereNumber('teacher')->name('update');
        Route::put('/{teacher}/weekday-settings', [\App\Http\Controllers\EmployeeSalaryController::class, 'updateWeekdaySalary'])->whereNumber('teacher')->name('weekday-settings.update');
        Route::put('/leave-bonus-eligibility', [\App\Http\Controllers\EmployeeSalaryController::class, 'updateLeaveBonusEligibility'])->name('leave-bonus-eligibility.update');
        Route::post('/{teacher}/payments', [\App\Http\Controllers\EmployeeSalaryController::class, 'pay'])->whereNumber('teacher')->name('pay');
        Route::post('/{teacher}/payday', [\App\Http\Controllers\EmployeeSalaryController::class, 'pay'])->whereNumber('teacher')->name('payday');
    });
    Route::get('/reports/expenses', [\App\Http\Controllers\SchoolExpenseController::class, 'index'])->middleware('role:administrator')->name('reports.expenses.index');
    Route::get('/reports/expenses/create', [\App\Http\Controllers\SchoolExpenseController::class, 'create'])->middleware('role:administrator')->name('reports.expenses.create');
    Route::post('/reports/expenses', [\App\Http\Controllers\SchoolExpenseController::class, 'store'])->middleware('role:administrator')->name('reports.expenses.store');
    Route::get('/reports/expenses/advances/create', [\App\Http\Controllers\SchoolExpenseController::class, 'createAdvance'])->middleware('role:administrator')->name('reports.expenses.advances.create');
    Route::post('/reports/expenses/advances', [\App\Http\Controllers\SchoolExpenseController::class, 'storeAdvance'])->middleware('role:administrator')->name('reports.expenses.advances.store');
    Route::post('/reports/expenses/advance-requests/{advanceRequest}/confirm', [\App\Http\Controllers\SchoolExpenseController::class, 'confirmAdvanceRequest'])->middleware('role:administrator')->name('reports.expenses.advance-requests.confirm');
    Route::post('/reports/expenses/advance-requests/{advanceRequest}/approve', [\App\Http\Controllers\SchoolExpenseController::class, 'approveEarlySalary'])->middleware('role:administrator')->name('reports.expenses.advance-requests.approve');
    Route::post('/reports/expenses/advance-requests/{advanceRequest}/reject', [\App\Http\Controllers\SchoolExpenseController::class, 'rejectAdvanceRequest'])->middleware('role:administrator')->name('reports.expenses.advance-requests.reject');
    Route::get('/users/{user}/photo', [ProfileController::class, 'userPhoto'])->name('users.photo');
    Route::get('/students/{student}/photo', [ProfileController::class, 'studentPhoto'])->name('students.photo');
    Route::get('/classmates/{student}/photo', [ProfileController::class, 'classmatePhoto'])->middleware('role:student')->name('classmates.photo');
    Route::post('/students/{student}/attendance', [StudentController::class, 'saveAttendance'])->middleware('role:administrator')->name('students.attendance.store');
    Route::post('/students/family/excuses', [\App\Http\Controllers\StudentExcuseController::class, 'store'])->name('students.excuses.store');
    Route::get('/students/excuses/report', [\App\Http\Controllers\StudentExcuseController::class, 'index'])->middleware('role:administrator')->name('students.excuses.index');
    Route::get('/students/excuses/count', [\App\Http\Controllers\StudentExcuseController::class, 'count'])->middleware('role:administrator')->name('students.excuses.count');
    Route::post('/students/excuses/seen', [\App\Http\Controllers\StudentExcuseController::class, 'markSeen'])->middleware('role:administrator')->name('students.excuses.seen');
    Route::get('/undo/last', [\App\Http\Controllers\UndoController::class, 'latest'])->name('undo.latest');
    Route::post('/undo/last', [\App\Http\Controllers\UndoController::class, 'restore'])->name('undo.restore');
    Route::get('/promotions', [\App\Http\Controllers\PromotionController::class, 'index'])->middleware('role:administrator,teacher')->name('promotions.index');
    Route::get('/promotions/graduates', [\App\Http\Controllers\PromotionController::class, 'graduates'])->middleware('role:administrator')->name('promotions.graduates');
    Route::post('/promotions/holds', [\App\Http\Controllers\PromotionController::class, 'holds'])->middleware('role:teacher')->name('promotions.holds');
    Route::post('/promotions/pass', [\App\Http\Controllers\PromotionController::class, 'pass'])->middleware('role:administrator')->name('promotions.pass');
    Route::resource('/students', StudentController::class);
    Route::get('/students/family/{child}', [\App\Http\Controllers\FamilyDashboardController::class, 'show'])->whereNumber('child')->name('students.family.show');
    Route::get('/students/family/{child}/edit', [\App\Http\Controllers\FamilyDashboardController::class, 'edit'])->whereNumber('child')->name('students.family.edit');
    Route::patch('/students/family/{child}', [\App\Http\Controllers\FamilyDashboardController::class, 'update'])->whereNumber('child')->name('students.family.update');
    Route::post('/students/{student}/study-sessions', [StudentController::class, 'registerSession'])->name('students.study-sessions.store');
    Route::get('/teachers/{teacher}/schedule', [SchoolModuleController::class, 'teacherTimetable'])->name('teachers.schedule');
    Route::get('/classes/{schoolClass}/timetable', [TimetableController::class, 'show'])->name('classes.timetable');
    Route::get('/teachers/{teacher}/schedule/status', [SchoolModuleController::class, 'teacherLessonStatus'])->name('teachers.schedule.status');
    Route::post('/classes/{schoolClass}/timetable/confirm', [TimetableController::class, 'confirm'])->middleware('role:administrator')->name('classes.timetable.confirm');
    Route::post('/classes/{schoolClass}/timetable/settings', [TimetableController::class, 'settings'])->middleware('role:administrator')->name('classes.timetable.settings');
    Route::post('/lessons/{schedule}/cancel', [TimetableController::class, 'cancelLesson'])->middleware('role:administrator')->name('lessons.cancel');
    Route::post('/classes/{schoolClass}/timetable/generate', [TimetableController::class, 'generate'])->middleware('role:administrator')->name('classes.timetable.generate');
    Route::post('/classes/{schoolClass}/timetable/regenerate', [TimetableController::class, 'regenerate'])->middleware('role:administrator')->name('classes.timetable.regenerate');

    // The redesigned class-group directory owns only this exact URL. Keep the
    // legacy dynamic class CRUD routes below for existing SchoolClass records.
    Route::get('/school/classes', [ClassGroupController::class, 'index'])->name('class-groups.index');
    Route::get('/class-groups/create', [ClassGroupController::class, 'create'])->middleware('role:administrator')->name('class-groups.create');
    Route::get('/class-groups/{classGroup}', [ClassGroupController::class, 'show'])->name('class-groups.show');

    Route::get('/school/classrooms', [ClassroomController::class, 'index'])->name('classrooms.index');
    Route::get('/school/classrooms/my-homeroom', [ClassroomController::class, 'homeroom'])
        ->middleware('role:teacher')->name('classrooms.homeroom');
    Route::put('/school/classrooms/holiday-closure', [ClassroomController::class, 'updateHolidayClosure'])->middleware('role:administrator')->name('classrooms.holiday-closure');
    Route::get('/school/classrooms/data', [ClassroomController::class, 'data'])->name('classrooms.data');
    Route::get('/school/classrooms/create', [ClassroomController::class, 'create'])->middleware('role:administrator')->name('classrooms.create');
    Route::get('/school/classrooms/setup-options', [\App\Http\Controllers\ClassroomSetupController::class, 'options'])->middleware('role:administrator')->name('classrooms.setup-options');
    Route::get('/school/classrooms/{classroom}', [ClassroomController::class, 'show'])->name('classrooms.show');
    Route::post('/school/classrooms/{classroom}/attendance', [ClassroomController::class, 'saveAttendance'])->middleware('role:administrator,teacher')->name('classrooms.attendance.store');
    Route::get('/school/classrooms/{classroom}/lesson-status', [ClassroomController::class, 'lessonStatus'])->name('classrooms.lesson-status');

    Route::middleware('role:administrator')->group(function () {
        Route::get('/school/homeroom-teachers', [\App\Http\Controllers\HomeroomTeacherController::class, 'index'])->name('homeroom-teachers.index');
        Route::post('/school/homeroom-teachers/{classGroup}', [\App\Http\Controllers\HomeroomTeacherController::class, 'update'])->name('homeroom-teachers.update');
        Route::get('/school/homeroom-teachers/{classGroup}/swap/{teacher}', [\App\Http\Controllers\HomeroomTeacherController::class, 'classSwapOptions'])->name('homeroom-teachers.class-swap-options');
        Route::post('/school/homeroom-teachers/{classGroup}/swap/{teacher}', [\App\Http\Controllers\HomeroomTeacherController::class, 'classSwap'])->name('homeroom-teachers.class-swap');
        Route::post('/school/khmer-curriculum/publish', [\App\Http\Controllers\KhmerCurriculumController::class, 'publish'])->name('khmer-curriculum.publish');
        Route::get('/school/khmer-curriculum', [\App\Http\Controllers\KhmerCurriculumController::class, 'index'])->name('khmer-curriculum.index');
        Route::put('/school/khmer-curriculum/{profile}', [\App\Http\Controllers\KhmerCurriculumController::class, 'update'])->name('khmer-curriculum.update');
        Route::post('/school/khmer-curriculum/generate', [\App\Http\Controllers\KhmerCurriculumController::class, 'generate'])->name('khmer-curriculum.generate');
        Route::get('/school/programs/create', [\App\Http\Controllers\ProgramController::class, 'create'])->name('programs.create');
        Route::post('/school/evening-study-periods', [\App\Http\Controllers\EveningStudyPeriodController::class, 'store'])->name('evening-study-periods.store');
        Route::post('/school/programs', [\App\Http\Controllers\ProgramController::class, 'store'])->name('programs.store');
        Route::get('/school/programs/{program}/edit', [\App\Http\Controllers\ProgramController::class, 'edit'])->name('programs.edit');
        Route::put('/school/programs/{program}', [\App\Http\Controllers\ProgramController::class, 'update'])->name('programs.update');
        Route::delete('/school/programs/{program}', [\App\Http\Controllers\ProgramController::class, 'destroy'])->name('programs.destroy');
        Route::post('/class-groups', [ClassGroupController::class, 'store'])->name('class-groups.store');
        Route::get('/class-groups/{classGroup}/edit', [ClassGroupController::class, 'edit'])->name('class-groups.edit');
        Route::put('/class-groups/{classGroup}', [ClassGroupController::class, 'update'])->name('class-groups.update');
        Route::post('/class-groups/{classGroup}/swap-subject-teacher', [ClassGroupController::class, 'swapSubjectTeacher'])->name('class-groups.swap-subject-teacher');
        Route::post('/class-groups/{classGroup}/swap-teacher', [ClassGroupController::class, 'swapTeacher'])->name('class-groups.swap-teacher');
        Route::delete('/class-groups/{classGroup}', [ClassGroupController::class, 'destroy'])->name('class-groups.destroy');

        Route::post('/school/classrooms', [ClassroomController::class, 'store'])->name('classrooms.store');
        Route::post('/school/classrooms/auto-assign', [ClassroomController::class, 'autoAssign'])->name('classrooms.auto-assign');
        Route::get('/school/classrooms/{classroom}/edit', [ClassroomController::class, 'edit'])->name('classrooms.edit');
        Route::put('/school/classrooms/{classroom}', [ClassroomController::class, 'update'])->name('classrooms.update');
        Route::delete('/school/classrooms/{classroom}', [ClassroomController::class, 'destroy'])->name('classrooms.destroy');
        Route::delete('/school/classroom-setup/{classSession}', [ClassroomController::class, 'destroyPendingSession'])->name('classrooms.pending.destroy');

        Route::get('/classroom-bookings/create', [ClassroomController::class, 'bookingCreate'])->name('classroom-bookings.create');
        Route::post('/classroom-bookings', [ClassroomController::class, 'bookingStore'])->name('classroom-bookings.store');
        Route::get('/classroom-bookings/{classroomBooking}/edit', [ClassroomController::class, 'bookingEdit'])->name('classroom-bookings.edit');
        Route::put('/classroom-bookings/{classroomBooking}', [ClassroomController::class, 'bookingUpdate'])->name('classroom-bookings.update');
        Route::delete('/classroom-bookings/{classroomBooking}', [ClassroomController::class, 'bookingDestroy'])->name('classroom-bookings.destroy');
    });

    Route::prefix('teacher-management')->name('teacher-management.')->middleware('role:administrator')->group(function () {
        Route::post('/schedules/confirm', [\App\Http\Controllers\TeacherManagementController::class, 'confirmSchedule'])->name('schedules.confirm');
        Route::post('/{teacher}/schedules/preview', [\App\Http\Controllers\TeacherManagementController::class, 'previewSchedule'])->name('schedules.preview');
        Route::get('/reports', [\App\Http\Controllers\TeacherManagementController::class, 'reports'])->name('reports');
        Route::get('/export', [\App\Http\Controllers\TeacherManagementController::class, 'index'])->name('export');
        Route::post('/settings', [\App\Http\Controllers\TeacherManagementController::class, 'settings'])->name('settings');
        Route::post('/curriculum/{subject}', [\App\Http\Controllers\TeacherManagementController::class, 'curriculum'])->name('curriculum');
        Route::post('/samples/preview', [\App\Http\Controllers\TeacherManagementController::class, 'samplePreview'])->name('samples.preview');
        Route::post('/samples/confirm', [\App\Http\Controllers\TeacherManagementController::class, 'sampleConfirm'])->name('samples.confirm');
        Route::post('/breaks/preview', [\App\Http\Controllers\TeacherManagementController::class, 'previewBreaks'])->name('breaks.preview-all');
        Route::post('/breaks/confirm', [\App\Http\Controllers\TeacherManagementController::class, 'confirmBreaks'])->name('breaks.confirm');
        Route::post('/assignments/preview', [\App\Http\Controllers\TeacherManagementController::class, 'assignments'])->name('assignments.preview');
        Route::post('/assignments/confirm', [\App\Http\Controllers\TeacherManagementController::class, 'confirmAssignments'])->name('assignments.confirm');
        Route::get('/create', [\App\Http\Controllers\TeacherManagementController::class, 'form'])->name('create');
        Route::post('/', [\App\Http\Controllers\TeacherManagementController::class, 'save'])->name('store');
        Route::get('/{teacher}', [\App\Http\Controllers\TeacherManagementController::class, 'show'])->name('show');
        Route::post('/{teacher}/sessions/stop', [\App\Http\Controllers\TeacherManagementController::class, 'stopSession'])->name('sessions.stop');
        Route::delete('/{teacher}/sessions/stop', [\App\Http\Controllers\TeacherManagementController::class, 'cancelSessionStop'])->name('sessions.cancel');
        Route::get('/{teacher}/edit', [\App\Http\Controllers\TeacherManagementController::class, 'form'])->name('edit');
        Route::put('/{teacher}', [\App\Http\Controllers\TeacherManagementController::class, 'save'])->name('update');
        Route::post('/{teacher}/assign', [\App\Http\Controllers\TeacherManagementController::class, 'assign'])->name('assign');
        Route::get('/{teacher}/available-times', [\App\Http\Controllers\TeacherManagementController::class, 'availableTimes'])->name('available-times');
        Route::post('/{teacher}/breaks/preview', [\App\Http\Controllers\TeacherManagementController::class, 'previewBreaks'])->name('breaks.preview');
        Route::put('/{teacher}/breaks/{break}', [\App\Http\Controllers\TeacherManagementController::class, 'editBreak'])->name('breaks.edit');
    });
    Route::prefix('finance')->name('finance.')->group(function () {
        Route::get('/', [\App\Http\Controllers\SchoolFinanceController::class, 'index'])->name('index');
        Route::get('/export', [\App\Http\Controllers\SchoolFinanceController::class, 'export'])->name('export');
        Route::get('/invoices/{fee}', [\App\Http\Controllers\SchoolFinanceController::class, 'invoice'])->whereNumber('fee')->name('invoice');
        Route::get('/receipts/{payment}', [\App\Http\Controllers\SchoolFinanceController::class, 'receipt'])->whereNumber('payment')->name('receipt');
        Route::get('/programs/{program:name}/banner', [\App\Http\Controllers\TuitionBannerController::class, 'show'])->name('programs.banner');
        Route::middleware('role:parent,teacher')->group(function () {
            Route::get('/family-payment', [\App\Http\Controllers\StudentTuitionPaymentController::class, 'index'])->name('family-payment');
            Route::post('/family-payment/{student}/bakong', [\App\Http\Controllers\StudentTuitionPaymentController::class, 'bakong'])->whereNumber('student')->block(12, 12)->name('family-payment.bakong');
        });
        Route::middleware('role:administrator')->group(function () {
            Route::post('/parents/{parent}/next-payment', [\App\Http\Controllers\SchoolFinanceController::class, 'parentReminder'])->name('parents.next-payment');
            Route::get('/parents/{parent}/details', [\App\Http\Controllers\SchoolFinanceController::class, 'parentDetails'])->name('parents.details');
            Route::get('/pay', [\App\Http\Controllers\BulkTuitionPaymentController::class, 'preview'])->name('bulk.preview');
            Route::post('/pay', [\App\Http\Controllers\BulkTuitionPaymentController::class, 'pay'])->name('bulk.pay');
            Route::get('/payments/bulk/{run}', [\App\Http\Controllers\BulkTuitionPaymentController::class, 'show'])->name('bulk.show');
            Route::get('/tuition/edit', [\App\Http\Controllers\TuitionRateController::class, 'edit'])->name('tuition.edit');
            Route::post('/tuition', [\App\Http\Controllers\TuitionRateController::class, 'save'])->name('tuition.save');
            Route::post('/programs/{program:name}/banner', [\App\Http\Controllers\TuitionBannerController::class, 'update'])->name('programs.banner.update');
            Route::get('/archive', [\App\Http\Controllers\SchoolFinanceController::class, 'archive'])->name('archive');
            Route::get('/parents', [\App\Http\Controllers\SchoolFinanceController::class, 'parents'])->name('parents');
            Route::get('/student-payment', [\App\Http\Controllers\StudentTuitionPaymentController::class, 'index'])->name('student-payment');
            Route::get('/payment-countdown', [\App\Http\Controllers\SchoolFinanceController::class, 'paymentCountdown'])->name('payment-countdown');
            Route::post('/student-payment/{student}', [\App\Http\Controllers\StudentTuitionPaymentController::class, 'store'])->whereNumber('student')->name('student-payment.store');
            Route::post('/student-payment/{student}/bakong', [\App\Http\Controllers\StudentTuitionPaymentController::class, 'bakong'])->whereNumber('student')->block(12, 12)->name('student-payment.bakong');
            Route::get('/settings', [\App\Http\Controllers\SchoolFinanceController::class, 'settings'])->name('settings');
            Route::post('/settings', [\App\Http\Controllers\SchoolFinanceController::class, 'saveStructure'])->name('settings.save');
            Route::post('/settings/proposals', [\App\Http\Controllers\SchoolFinanceController::class, 'proposals'])->name('proposals');
            Route::post('/settings/{structure}/approve', [\App\Http\Controllers\SchoolFinanceController::class, 'approve'])->name('approve');
            Route::post('/settings/{structure}/deactivate', [\App\Http\Controllers\SchoolFinanceController::class, 'deactivate'])->name('deactivate');
            Route::get('/billing', [\App\Http\Controllers\SchoolFinanceController::class, 'billing'])->name('billing');
            Route::post('/billing', [\App\Http\Controllers\SchoolFinanceController::class, 'issue'])->name('issue');
            Route::post('/invoices/{fee}/payments', [\App\Http\Controllers\SchoolFinanceController::class, 'pay'])->name('pay');
            Route::post('/invoices/{fee}/reconcile', [\App\Http\Controllers\SchoolFinanceController::class, 'reconcile'])->name('reconcile');
            Route::post('/invoices/{fee}/adjustments', [\App\Http\Controllers\SchoolFinanceController::class, 'adjust'])->name('adjust');
        });
    });
    Route::post('/school/examinations/classes/{class}/sample-scores', [\App\Http\Controllers\TeacherScoresController::class, 'fillSamples'])
        ->middleware('role:administrator')->whereNumber('class')->name('scores.samples');
    Route::post('/school/examinations/classes/{class}/hold', [\App\Http\Controllers\TeacherScoresController::class, 'hold'])
        ->middleware('role:teacher')->whereNumber('class')->name('teacher.scores.hold');
    Route::post('/school/examinations/classes/{class}/homework', [\App\Http\Controllers\TeacherScoresController::class, 'homework'])
        ->middleware('role:administrator')->whereNumber('class')->name('scores.homework');
    Route::post('/school/examinations/classes/{class}/preview', [\App\Http\Controllers\TeacherScoresController::class, 'preview'])
        ->middleware('role:teacher,administrator')->whereNumber('class')->name('teacher.scores.preview');
    Route::post('/school/examinations/classes/{class}/scores', [\App\Http\Controllers\TeacherScoresController::class, 'store'])
        ->middleware('role:teacher,administrator')->whereNumber('class')->name('teacher.scores.store');
    Route::put('/school/examinations/attendance-rules', [\App\Http\Controllers\TeacherScoresController::class, 'attendanceRules'])
        ->middleware('role:administrator')->name('scores.attendance-rules');
    Route::put('/school/examinations/maximums', [\App\Http\Controllers\TeacherScoresController::class, 'settings'])
        ->middleware('role:administrator')->name('scores.settings');
    Route::get('/student/assignments/status', [\App\Http\Controllers\AssignmentController::class, 'status'])->name('assignments.status');
    Route::middleware('role:teacher,administrator')->group(function () {
        Route::get('/assignments/manage', [\App\Http\Controllers\AssignmentController::class, 'index'])->name('teacher.assignments');
        Route::get('/assignments/manage/create', [\App\Http\Controllers\AssignmentController::class, 'createRecord'])->middleware('role:administrator')->name('teacher.assignments.create');
    });
    Route::middleware('role:teacher,administrator')->group(function () {
        Route::get('/online-examinations/create', [\App\Http\Controllers\OnlineExaminationController::class, 'create'])->name('online-exams.create');
        Route::post('/online-examinations', [\App\Http\Controllers\OnlineExaminationController::class, 'store'])->name('online-exams.store');
        Route::get('/online-examinations/{id}/attempts', [\App\Http\Controllers\OnlineExaminationController::class, 'attempts'])->whereNumber('id')->name('online-exams.attempts');
        Route::post('/online-examinations/{id}/attempts/{attempt}/grade', [\App\Http\Controllers\OnlineExaminationController::class, 'grade'])->whereNumber(['id', 'attempt'])->name('online-exams.grade');
        Route::get('/online-examinations/{id}/source', [\App\Http\Controllers\OnlineExaminationController::class, 'source'])->whereNumber('id')->name('online-exams.source');
    });
    Route::get('/online-examinations/{id}/take', [\App\Http\Controllers\OnlineExaminationController::class, 'take'])->whereNumber('id')->middleware('role:student')->name('online-exams.take');
    Route::post('/online-examinations/{id}/submit', [\App\Http\Controllers\OnlineExaminationController::class, 'submit'])->whereNumber('id')->middleware('role:student')->name('online-exams.submit');
    Route::patch('/assignments/{id}/publication', [\App\Http\Controllers\AssignmentController::class, 'publication'])
        ->whereNumber('id')->name('assignments.publication');
    Route::get('/assignments/submissions/pending', [\App\Http\Controllers\AssignmentSubmissionController::class, 'pending'])->name('assignments.pending');
    Route::get('/assignments/submissions/live', [\App\Http\Controllers\AssignmentSubmissionController::class, 'live'])->name('assignments.live');
    Route::patch('/assignments/{id}/submissions/{submission}/score', [\App\Http\Controllers\AssignmentSubmissionController::class, 'score'])
        ->whereNumber(['id', 'submission'])->name('assignments.score');
    Route::post('/assignments/{id}/pdf', [\App\Http\Controllers\AssignmentSubmissionController::class, 'store'])
        ->whereNumber('id')->name('assignments.submit');
    Route::delete('/assignments/{id}/submission', [\App\Http\Controllers\AssignmentSubmissionController::class, 'destroy'])
        ->whereNumber('id')->name('assignments.unsubmit');
    Route::get('/assignments/{id}/pdf/{submission}', [\App\Http\Controllers\AssignmentSubmissionController::class, 'download'])
        ->whereNumber(['id', 'submission'])->name('assignments.download');
    Route::get('/student/assignments', [\App\Http\Controllers\AssignmentController::class, 'inbox'])->name('assignments.inbox');
    Route::post('/assignments/read', [\App\Http\Controllers\AssignmentController::class, 'read'])->name('assignments.read');
    Route::post('/assignments/{id}/join', [\App\Http\Controllers\AssignmentController::class, 'join'])->whereNumber('id')->name('assignments.join');
    Route::delete('/assignments/{id}/team', [\App\Http\Controllers\AssignmentController::class, 'leave'])->whereNumber('id')->name('assignments.leave');
    Route::get('/school/{module}', [SchoolModuleController::class, 'index'])->name('modules.index');
    Route::get('/school/{module}/create', [SchoolModuleController::class, 'create'])->name('modules.create');
    Route::post('/school/{module}', [SchoolModuleController::class, 'store'])->name('modules.store');
    Route::get('/school/{module}/{id}', [SchoolModuleController::class, 'show'])->whereNumber('id')->name('modules.show');
    Route::get('/school/{module}/{id}/edit', [SchoolModuleController::class, 'edit'])->name('modules.edit');
    Route::put('/school/{module}/{id}', [SchoolModuleController::class, 'update'])->name('modules.update');
    Route::delete('/school/{module}/{id}', [SchoolModuleController::class, 'destroy'])->name('modules.destroy');
});
