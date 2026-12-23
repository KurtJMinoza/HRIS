<?php

use App\Http\Controllers\Admin\AdminUserAccountController;
use App\Http\Controllers\Admin\ApprovalWorkflowSettingsController;
use App\Http\Controllers\Admin\AccountingVariableMappingController;
use App\Http\Controllers\Admin\AreaController;
use App\Http\Controllers\Admin\AttendanceCorrectionController;
use App\Http\Controllers\Admin\EmployeeActivityLogController;
use App\Http\Controllers\Admin\AttendanceMonitoringController;
use App\Http\Controllers\Admin\BenefitCatalogController;
use App\Http\Controllers\Admin\BranchController;
use App\Http\Controllers\Admin\CompanyController;
use App\Http\Controllers\Admin\DashboardController;
use App\Http\Controllers\Admin\DeductionScheduleController;
use App\Http\Controllers\Admin\DeductionTypeController;
use App\Http\Controllers\Admin\DepartmentController;
use App\Http\Controllers\Admin\DivisionController;
use App\Http\Controllers\Admin\EmailNotificationController;
use App\Http\Controllers\Admin\EmployeeBenefitController;
use App\Http\Controllers\Admin\EmployeeCompensationController;
use App\Http\Controllers\Admin\EmployeeController;
use App\Http\Controllers\Admin\EmployeeDeductionController;
use App\Http\Controllers\Admin\EmployeeGovernmentDeductionSettingController;
use App\Http\Controllers\Admin\EmployeeSkillController as AdminEmployeeSkillController;
use App\Http\Controllers\Admin\EmployeeStatusController;
use App\Http\Controllers\Admin\ExecomManagementController;
use App\Http\Controllers\Admin\ExecomPayrollController;
use App\Http\Controllers\Admin\ConsultantPayrollController;
use App\Http\Controllers\Admin\ExecomPayrollSettingsController;
use App\Http\Controllers\Admin\EmploymentPayrollSettingsController;
use App\Http\Controllers\Admin\GeofenceController;
use App\Http\Controllers\Admin\GovernmentContributionController;
use App\Http\Controllers\Admin\HolidayController;
use App\Http\Controllers\Admin\ImportEmployeeController;
use App\Http\Controllers\Admin\LeaveController;
use App\Http\Controllers\Admin\LoanRequestController;
use App\Http\Controllers\Admin\OrganizationLeadershipController;
use App\Http\Controllers\Admin\OvertimeController;
use App\Http\Controllers\Admin\OvertimeAutoApproveOverrideController;
use App\Http\Controllers\Admin\PayComponentController;
use App\Http\Controllers\Admin\PayCycleController;
use App\Http\Controllers\Admin\PayPolicyController;
use App\Http\Controllers\Admin\PayrollController;
use App\Http\Controllers\Admin\PayrollFinalizeController;
use App\Http\Controllers\Admin\PayrollPeriodUnlockController;
use App\Http\Controllers\Admin\PayslipController as AdminPayslipController;
use App\Http\Controllers\Admin\RbacController;
use App\Http\Controllers\Admin\RecruitmentController;
use App\Http\Controllers\Admin\RefundController;
use App\Http\Controllers\Admin\RegularizationApprovalController;
use App\Http\Controllers\Admin\ReportsController;
use App\Http\Controllers\Admin\ScheduleController;
use App\Http\Controllers\Admin\ScheduleRequestController;
use App\Http\Controllers\Admin\SectionUnitController;
use App\Http\Controllers\Admin\EvaluationController;
use App\Http\Controllers\Admin\ThirteenthMonthPaySettingsController;
use App\Http\Controllers\AttendanceController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\EmailLogoController;
use App\Http\Controllers\EmployeeCertificationController;
use App\Http\Controllers\EmployeeContributionController;
use App\Http\Controllers\EmployeeDashboardController;
use App\Http\Controllers\EmployeeDocumentController;
use App\Http\Controllers\EmployeeGovernmentIdDocumentController;
use App\Http\Controllers\EmployeeLeaveController;
use App\Http\Controllers\EmployeeLoanRequestController;
use App\Http\Controllers\EmployeeOvertimeController;
use App\Http\Controllers\EmployeePayslipController;
use App\Http\Controllers\EmployeeProfileController;
use App\Http\Controllers\EmployeeSkillController;
use App\Http\Controllers\MyScheduleController;
use App\Http\Controllers\NotificationController;
use App\Http\Controllers\PasswordResetController;
use App\Http\Controllers\BankPayrollExportController;
use App\Http\Controllers\PayrollReportController;
use App\Http\Controllers\PayslipDownloadController;
use App\Http\Controllers\PresenceFilingController;
use App\Http\Controllers\PublicMediaController;
use App\Http\Controllers\PublicSettingsController;
use App\Http\Controllers\EmployeeActivityTrackController;
use App\Http\Controllers\RegularizationController;
use App\Http\Controllers\SkillSuggestionController;
use Illuminate\Support\Facades\Route;

Route::post('/register', [AuthController::class, 'register']);
Route::post('/login', [AuthController::class, 'login']);
Route::post('/login/qr', [AuthController::class, 'loginWithQr']);
Route::post('/login/face', [AuthController::class, 'loginWithFace']);
Route::post('/password/forgot', [PasswordResetController::class, 'requestOtp']);
Route::post('/password/verify-otp', [PasswordResetController::class, 'verifyOtp']);
Route::post('/password/reset', [PasswordResetController::class, 'resetPassword']);
Route::post('/face/verify-only', [AttendanceController::class, 'verifyFaceOnly']);
Route::get('/media/public/{path}', [PublicMediaController::class, 'show'])->where('path', '.*');
Route::get('/email/logo.png', [EmailLogoController::class, 'show']);
Route::get('/public-settings', [PublicSettingsController::class, 'index']);
Route::get('/recruitment/exam/{token}', [RecruitmentController::class, 'publicExam']);
Route::post('/recruitment/exam/{token}', [RecruitmentController::class, 'submitPublicExam']);

// Unified scan: optional auth (kiosk = no token, employee = Bearer). Real-time flow: decode QR → validate → record → JSON.
Route::post('/attendance/scan', [AttendanceController::class, 'scan']);

// Kiosk: QR-only attendance (no login required) — kept for backward compatibility
Route::post('/attendance/kiosk', [AttendanceController::class, 'recordKiosk']);
Route::post('/attendance/kiosk/face', [AttendanceController::class, 'scanFace']);
Route::get('/attendance/kiosk/recent', [AttendanceController::class, 'recentKiosk']);

Route::middleware('auth:sanctum')->group(function () {
    Route::post('/logout', [AuthController::class, 'logout']);
    Route::post('/activity/track', [EmployeeActivityTrackController::class, 'store']);
    Route::get('/user', [AuthController::class, 'user']);
    Route::get('/auth/coo-welcome-letter/status', [AuthController::class, 'cooWelcomeLetterStatus']);
    Route::post('/auth/coo-welcome-letter/dismiss', [AuthController::class, 'dismissCooWelcomeLetter']);
    Route::post('/auth/verify-qr', [AuthController::class, 'verifyQr']);

    Route::get('/notifications', [NotificationController::class, 'index']);
    Route::get('/notifications/unread-count', [NotificationController::class, 'unreadCount']);
    Route::get('/notifications/module-counts', [NotificationController::class, 'moduleCounts']);
    Route::post('/notifications/mark-all-read', [NotificationController::class, 'markAllRead']);
    Route::post('/notifications/{id}/read', [NotificationController::class, 'markRead']);
    Route::delete('/notifications/{id}', [NotificationController::class, 'destroy']);

    Route::patch('/profile', [\App\Http\Controllers\ProfileController::class, 'update']);
    Route::post('/profile/photo', [\App\Http\Controllers\ProfileController::class, 'uploadPhoto']);
    Route::delete('/profile/photo', [\App\Http\Controllers\ProfileController::class, 'removePhoto']);
    Route::get('/profile/qr', [\App\Http\Controllers\ProfileController::class, 'getMyQr']);
    Route::post('/profile/qr/regenerate', [\App\Http\Controllers\ProfileController::class, 'regenerateMyQr']);
    Route::get('/profile/face', [\App\Http\Controllers\ProfileController::class, 'getMyFace']);
    Route::post('/profile/face/register', [\App\Http\Controllers\ProfileController::class, 'registerMyFace']);
    Route::get('/profile/face/register/status/{trackId}', [\App\Http\Controllers\ProfileController::class, 'faceRegistrationStatus']);
    Route::delete('/profile/face', [\App\Http\Controllers\ProfileController::class, 'removeMyFace']);

    // Employee Dashboard split endpoints. Keep the shell, calendar, requests, and payslip widgets independent.
    Route::get('/employee-dashboard/summary', [EmployeeDashboardController::class, 'summary']);
    Route::get('/employee-dashboard/attendance-calendar', [EmployeeDashboardController::class, 'attendanceCalendar']);
    Route::get('/employee-dashboard/recent-requests', [EmployeeDashboardController::class, 'recentRequests']);
    Route::get('/employee-dashboard/payslip-summary', [EmployeeDashboardController::class, 'payslipSummary']);
    Route::get('/employee-dashboard/performance-kpi', [EmployeeDashboardController::class, 'performanceKpi']);

    // Employee Dashboard → Profile module (tabbed). Each tab has independent validation/saving.
    Route::get('/employee/profile', [EmployeeProfileController::class, 'show']);
    Route::get('/employee/profile/export/csv', [EmployeeProfileController::class, 'exportMyCsv'])->middleware('permission:profile.view');
    Route::patch('/employee/profile/personal', [EmployeeProfileController::class, 'updatePersonal']);
    Route::post('/employee/profile/signature', [EmployeeProfileController::class, 'saveSignature']);
    Route::delete('/employee/profile/signature', [EmployeeProfileController::class, 'clearSignature']);
    Route::patch('/employee/profile/government-ids', [EmployeeProfileController::class, 'updateGovernmentIds']);
    Route::patch('/employee/profile/bank-account', [EmployeeProfileController::class, 'updateBankAccount']);
    Route::delete('/employee/profile/bank-account', [EmployeeProfileController::class, 'deleteBankAccount']);
    Route::put('/employee/profile/emergency-contacts', [EmployeeProfileController::class, 'replaceEmergencyContacts']);
    Route::get('/employee/profile/skills', [EmployeeSkillController::class, 'index']);
    Route::post('/employee/profile/skills', [EmployeeSkillController::class, 'store']);
    Route::patch('/employee/profile/skills/{id}', [EmployeeSkillController::class, 'update']);
    Route::delete('/employee/profile/skills/{id}', [EmployeeSkillController::class, 'destroy']);
    Route::get('/employee/profile/certifications', [EmployeeCertificationController::class, 'index']);
    Route::post('/employee/profile/certifications', [EmployeeCertificationController::class, 'store']);
    Route::post('/employee/profile/certifications/{id}', [EmployeeCertificationController::class, 'update']);
    Route::delete('/employee/profile/certifications/{id}', [EmployeeCertificationController::class, 'destroy']);
    Route::get('/employee/profile/government-id-documents', [EmployeeGovernmentIdDocumentController::class, 'index']);
    Route::post('/employee/profile/government-id-documents', [EmployeeGovernmentIdDocumentController::class, 'store']);
    Route::post('/employee/profile/government-id-documents/{id}', [EmployeeGovernmentIdDocumentController::class, 'update']);
    Route::delete('/employee/profile/government-id-documents/{id}', [EmployeeGovernmentIdDocumentController::class, 'destroy']);
    Route::get('/employee/profile/documents', [EmployeeDocumentController::class, 'index']);
    Route::post('/employee/profile/documents', [EmployeeDocumentController::class, 'store']);
    Route::post('/employee/profile/documents/{id}', [EmployeeDocumentController::class, 'update']);
    Route::delete('/employee/profile/documents/{id}', [EmployeeDocumentController::class, 'destroy']);
    Route::get('/skills/suggestions', [SkillSuggestionController::class, 'index']);

    Route::post('/attendance', [AttendanceController::class, 'record']);
    Route::post('/attendance/face', [AttendanceController::class, 'scanAuthenticatedFace']);
    Route::post('/attendance/geofence/validate', [GeofenceController::class, 'validateAttendance']);
    Route::get('/attendance', [AttendanceController::class, 'index']);
    Route::get('/attendance/summary', [AttendanceController::class, 'summary']);
    Route::get('/employee/presence-filing/attendance-detail', [PresenceFilingController::class, 'attendanceDetail']);
    Route::get('/employee/presence-filing/options', [PresenceFilingController::class, 'filingOptions']);
    Route::post('/employee/presence-filing', [PresenceFilingController::class, 'store']);
    Route::get('/employee/presence-filing', [PresenceFilingController::class, 'mine']);
    Route::get('/employee/presence-filings', [PresenceFilingController::class, 'listMine']);
    Route::get('/employee/presence-filings/{id}', [PresenceFilingController::class, 'showMine'])->whereNumber('id');
    Route::delete('/employee/presence-filings/{id}', [PresenceFilingController::class, 'destroy']);
    Route::get('/leave/my', [EmployeeLeaveController::class, 'my']);
    /** Employee-scoped review payload (own request) — dashboard deep-links must not need hr.panel. */
    Route::get('/leave/my/{id}/review-lite', [EmployeeLeaveController::class, 'myReviewLite'])->whereNumber('id');
    Route::get('/leave/halfday-availability', [EmployeeLeaveController::class, 'halfdayAvailability']);
    Route::get('/leave/halfday-preview', [EmployeeLeaveController::class, 'halfdayPreview']);
    Route::get('/leave/undertime-preview', [EmployeeLeaveController::class, 'undertimePreview']);
    Route::get('/leave/paid-leave-preview', [EmployeeLeaveController::class, 'paidLeavePreview']);
    Route::get('/leave/validate-range', [EmployeeLeaveController::class, 'validateLeaveDateRange']);
    Route::get('/me/organization-assignments', [EmployeeLeaveController::class, 'organizationAssignments']);
    Route::post('/leave', [EmployeeLeaveController::class, 'apply']);
    Route::post('/leave/{id}/document', [EmployeeLeaveController::class, 'uploadDocument'])->whereNumber('id');
    Route::delete('/leave/{id}', [EmployeeLeaveController::class, 'destroy'])->whereNumber('id');
    Route::get('/overtime/request-context', [EmployeeOvertimeController::class, 'requestContext']);
    Route::get('/employee/overtime/form-context', [EmployeeOvertimeController::class, 'formContext']);
    Route::get('/employee/overtime/requests', [EmployeeOvertimeController::class, 'myRequestsTable']);
    Route::get('/employee/overtime/requests/{id}/details-lite', [EmployeeOvertimeController::class, 'myDetailsLite'])->whereNumber('id');
    Route::get('/overtime/my', [EmployeeOvertimeController::class, 'myIndex']);
    Route::get('/overtime/my/{id}', [EmployeeOvertimeController::class, 'myShow']);
    Route::patch('/overtime/my/{id}', [EmployeeOvertimeController::class, 'myUpdate']);
    Route::delete('/overtime/my/{id}', [EmployeeOvertimeController::class, 'myDestroy']);
    Route::post('/overtime/request', [EmployeeOvertimeController::class, 'store']);
    /** Anyone who can file a schedule change must also load their own request history (same data scope). */
    Route::middleware('permission:view-my-schedule|request-schedule')->get('/my-schedule', [MyScheduleController::class, 'index']);
    Route::middleware('permission:request-schedule')->get('/my-schedule/request-context', [MyScheduleController::class, 'requestContext']);
    Route::middleware('permission:request-schedule')->post('/my-schedule/requests', [MyScheduleController::class, 'store']);
    Route::middleware('permission:request-schedule')->delete('/my-schedule/requests/{id}', [MyScheduleController::class, 'destroy']);
    Route::get('/employee/contributions', [EmployeeContributionController::class, 'mine']);
    Route::middleware('permission:holidays.view|holiday.view')->get('/employee/holidays', [HolidayController::class, 'employeeIndex']);
    Route::middleware('permission:holidays.view|holiday.view')->get('/holidays', [HolidayController::class, 'employeeIndex']);
    Route::middleware('permission:holidays.create|holidays.manage|holiday.manage')->post('/holidays', [HolidayController::class, 'store']);
    Route::middleware('permission:holidays.update|holidays.manage|holiday.manage')->put('/holidays/{id}', [HolidayController::class, 'update']);
    Route::middleware('permission:holidays.update|holidays.manage|holiday.manage')->patch('/holidays/{id}', [HolidayController::class, 'update']);
    Route::middleware('permission:holidays.delete|holidays.manage|holiday.manage')->delete('/holidays/{id}', [HolidayController::class, 'destroy']);

    /** Payslips (self-service; own records only — {@see EmployeePayslipController}). */
    Route::middleware('permission:payslip.view')->group(function () {
        Route::get('/employee/payslips', [EmployeePayslipController::class, 'index']);
        Route::get('/employee/payslips/salary-history', [EmployeePayslipController::class, 'salaryHistory']);
        Route::get('/employee/payslips/{id}/data', [EmployeePayslipController::class, 'viewData'])->whereNumber('id');
        Route::get('/employee/payslips/{id}', [EmployeePayslipController::class, 'show'])->whereNumber('id');
    });
    Route::middleware('permission:payslip.download')->group(function () {
        Route::get('/payslips/{id}/download', [PayslipDownloadController::class, 'download'])->whereNumber('id');
        Route::get('/employee/payslips/{id}/pdf', [EmployeePayslipController::class, 'download'])->whereNumber('id');
        Route::get('/employee/payslips/{id}/print', [EmployeePayslipController::class, 'downloadPrint'])->whereNumber('id');
    });

    Route::get('/employee/loan-requests/context', [EmployeeLoanRequestController::class, 'deductionsContext']);
    Route::get('/employee/loan-requests/next-deduction-dates', [EmployeeLoanRequestController::class, 'nextDeductionDates']);
    Route::get('/employee/my-deductions', [EmployeeLoanRequestController::class, 'myDeductions']);
    Route::post('/employee/loan-requests', [EmployeeLoanRequestController::class, 'store']);
    Route::get('/employee/loan-requests/{id}', [EmployeeLoanRequestController::class, 'show']);

    Route::middleware('permission:payslip.view')->get('/employee/payroll-adjustments', [RefundController::class, 'myAdjustments']);

    /** Self-service detailed report (employees and any account with own-report access). */
    Route::get('/employee/reports/detailed', [ReportsController::class, 'detailed'])->name('employee.reports.detailed');

    /** Subject employee: read-only list of recommendations about self (no HR panel required). */
    Route::get('/regularization/my-status', [RegularizationController::class, 'myRegularizationAsSubject']);

    // Performance Evaluations — all roster employees; permission-gated, not HR-panel-only.
    Route::middleware('permission:evaluations.view|evaluations.create|evaluations.review|employees.view')->group(function () {
        Route::get('/admin/evaluations', [EvaluationController::class, 'index']);
        Route::get('/admin/evaluations/scope-meta', [EvaluationController::class, 'scopeMeta']);
        Route::get('/admin/evaluations/bootstrap', [EvaluationController::class, 'bootstrap']);
        Route::get('/admin/evaluations/forms', [EvaluationController::class, 'formsIndex']);
        Route::post('/admin/evaluations/forms', [EvaluationController::class, 'formsStore']);
        Route::get('/admin/evaluations/forms/{id}', [EvaluationController::class, 'formsShow']);
        Route::patch('/admin/evaluations/forms/{id}', [EvaluationController::class, 'formsUpdate']);
        Route::delete('/admin/evaluations/forms/{id}', [EvaluationController::class, 'formsDestroy']);
        Route::get('/admin/evaluations/companies', [EvaluationController::class, 'companies']);
        Route::get('/admin/evaluations/employees', [EvaluationController::class, 'employees']);
        Route::get('/admin/evaluations/assignments', [EvaluationController::class, 'assignmentsIndex']);
        Route::post('/admin/evaluations/assignments/evaluator-preview', [EvaluationController::class, 'evaluatorPreview']);
        Route::post('/admin/evaluations/assignments', [EvaluationController::class, 'assignmentsStore']);
        Route::get('/admin/evaluations/assignments/{id}', [EvaluationController::class, 'assignmentsShow']);
        Route::get('/admin/evaluations/my-pending', [EvaluationController::class, 'myPendingEvaluations']);
        Route::get('/admin/evaluations/dashboard/summary', [EvaluationController::class, 'dashboardSummary']);
        Route::get('/admin/evaluations/employee/{employeeId}/history', [EvaluationController::class, 'employeeHistory']);
        Route::post('/admin/evaluations', [EvaluationController::class, 'store']);
        Route::get('/admin/evaluations/{id}', [EvaluationController::class, 'show']);
        Route::patch('/admin/evaluations/{id}', [EvaluationController::class, 'update']);
        Route::delete('/admin/evaluations/{id}', [EvaluationController::class, 'destroy']);
        Route::post('/admin/evaluations/{id}/submit', [EvaluationController::class, 'submit']);
    });

    // Employee self-service evaluations — same controller, never behind hr.panel.
    Route::middleware('permission:evaluations.view|evaluations.create|evaluations.review')->prefix('employee/evaluations')->group(function () {
        Route::get('/bootstrap', [EvaluationController::class, 'bootstrap']);
        Route::get('/scope-meta', [EvaluationController::class, 'scopeMeta']);
        Route::get('/my-pending', [EvaluationController::class, 'myPendingEvaluations']);
        Route::get('/widget', [EvaluationController::class, 'employeeDashboardWidget']);
        Route::get('/dashboard/summary', [EvaluationController::class, 'dashboardSummary']);
        Route::get('/', [EvaluationController::class, 'index']);
        Route::get('/{id}', [EvaluationController::class, 'show'])->whereNumber('id');
        Route::patch('/{id}', [EvaluationController::class, 'update'])->whereNumber('id');
        Route::post('/{id}/submit', [EvaluationController::class, 'submit'])->whereNumber('id');
    });

    Route::middleware(['hr.panel'])->group(function () {
        // Regularization: org heads + admin HR recommend (not plain employees)
        Route::get('/regularization/eligible-employees', [RegularizationController::class, 'eligibleEmployees']);
        Route::post('/regularization/recommend', [RegularizationController::class, 'submitRecommendation']);
        Route::get('/regularization/my-recommendations', [RegularizationController::class, 'myRecommendations']);
        Route::get('/regularization/required-actions', [RegularizationController::class, 'requiredActions']);
        Route::patch('/regularization/required-actions/{userId}', [RegularizationController::class, 'updateRequiredActions']);

        Route::middleware('permission:dashboard.view')->group(function () {
            Route::get('/admin/dashboard', [DashboardController::class, 'index']);
            Route::get('/admin/dashboard/summary', [DashboardController::class, 'summary']);
            Route::get('/admin/dashboard/attendance-today', [DashboardController::class, 'attendanceToday']);
            Route::get('/admin/dashboard/attendance-summary', [DashboardController::class, 'attendanceSummary']);
            Route::get('/admin/dashboard/attendance-today-lite', [DashboardController::class, 'attendanceTodayLite']);
            Route::get('/admin/dashboard/attendance-corrections-pending', [DashboardController::class, 'pendingAttendanceCorrections']);
            Route::get('/admin/dashboard/requests', [DashboardController::class, 'dashboardRequests']);
            Route::get('/admin/dashboard/payroll', [DashboardController::class, 'payroll']);
            Route::get('/admin/dashboard/charts', [DashboardController::class, 'charts']);
            Route::get('/admin/dashboard/recent-activity', [DashboardController::class, 'recentActivity']);
            Route::get('/admin/dashboard/pending-requests', [DashboardController::class, 'dashboardPendingRequests']);
            Route::get('/admin/dashboard/payroll-summary', [DashboardController::class, 'payrollSummary']);
            Route::get('/dashboard/request-summary', [DashboardController::class, 'requestSummary']);
            Route::get('/dashboard/pending-requests', [DashboardController::class, 'pendingRequests']);
            Route::get('/admin/dashboard/birthdays', [DashboardController::class, 'birthdaysByMonth']);
            Route::get('/admin/dashboard/half-day-list', [DashboardController::class, 'halfDayList']);
            Route::get('/admin/dashboard/company-attendance', [DashboardController::class, 'companyAttendance']);
            Route::get('/admin/dashboard/company-efficiency', [DashboardController::class, 'companyEfficiency']);
            Route::get('/admin/dashboard/company-efficiency/{companyId}/attendance', [DashboardController::class, 'companyEfficiencyAttendance'])->whereNumber('companyId');
            Route::get('/admin/dashboard/company-efficiency-details/{companyId}', [DashboardController::class, 'companyEfficiencyDetails']);
        });

        Route::middleware('permission:attendance.view')->group(function () {
            Route::get('/admin/attendance', [AttendanceMonitoringController::class, 'index']);
            Route::get('/admin/attendance/export', [AttendanceMonitoringController::class, 'export']);
        });
        Route::middleware('permission:audit_logs.view|attendance.view')->group(function () {
            Route::get('/admin/employee-logs', [EmployeeActivityLogController::class, 'index']);
            Route::get('/admin/employee-logs/export', [EmployeeActivityLogController::class, 'export']);
            Route::get('/admin/employee-logs/{ref}', [EmployeeActivityLogController::class, 'show'])
                ->where('ref', '[a-z]+:[0-9]+');
        });
        Route::middleware('permission:geofence.view')->group(function () {
            Route::get('/admin/geofencing', [GeofenceController::class, 'index']);
            Route::get('/admin/branches/{id}/geofences', [GeofenceController::class, 'branch'])->whereNumber('id');
            Route::post('/admin/geofencing/search-location', [GeofenceController::class, 'searchLocation']);
            Route::post('/admin/geofencing/osm/search', [GeofenceController::class, 'osmPoiSearch']);
            Route::post('/admin/geofencing/osm/nearby', [GeofenceController::class, 'osmPoiNearby']);
            Route::get('/geofencing/branches', [GeofenceController::class, 'index']);
            Route::get('/geofencing/branches/{id}/geofences', [GeofenceController::class, 'branch'])->whereNumber('id');
            Route::post('/geofencing/search-location', [GeofenceController::class, 'searchLocation']);
            Route::post('/geofencing/osm/search', [GeofenceController::class, 'osmPoiSearch']);
            Route::post('/geofencing/osm/nearby', [GeofenceController::class, 'osmPoiNearby']);
        });
        Route::middleware('permission:geofence.live_monitoring.view')->group(function () {
            Route::get('/geofencing/live-monitor/events', [GeofenceController::class, 'liveMonitorEvents']);
            Route::get('/geofencing/live-monitor/summary', [GeofenceController::class, 'liveMonitorSummary']);
            Route::get('/geofencing/live-monitor/event/{eventId}', [GeofenceController::class, 'liveMonitorEvent'])->whereNumber('eventId');
            Route::get('/geofencing/live-monitor/event/{eventId}/face', [GeofenceController::class, 'liveMonitorEventFace'])->whereNumber('eventId');
            Route::get('/geofencing/live-monitor/boundaries', [GeofenceController::class, 'liveMonitorBoundaries']);
        });
        Route::middleware('permission:geofence.create')->post('/admin/branches/{id}/geofences', [GeofenceController::class, 'store'])->whereNumber('id');
        Route::middleware('permission:geofence.create')->post('/geofencing/geofences', [GeofenceController::class, 'storeFromPayload']);
        Route::middleware('permission:geofence.update|geofence.enable_disable')->patch('/admin/branches/{id}/geofence-settings', [GeofenceController::class, 'updateBranchSettings'])->whereNumber('id');
        Route::middleware('permission:geofence.update|geofence.enable_disable')->put('/admin/geofencing/module-settings', [GeofenceController::class, 'updateModuleSettings']);
        Route::middleware('permission:geofence.update|geofence.enable_disable')->put('/admin/geofencing/employee-exemptions', [GeofenceController::class, 'updateEmployeeExemptions']);
        Route::middleware('permission:geofence.update|geofence.enable_disable')->patch('/admin/employees/{employeeId}/geofence-enforcement', [GeofenceController::class, 'updateEmployeeGeofenceEnforcement'])->whereNumber('employeeId');
        Route::middleware('permission:geofence.update|geofence.enable_disable')->patch('/admin/branches/{branchId}/geofences/{geofenceId}', [GeofenceController::class, 'update'])->whereNumber('branchId')->whereNumber('geofenceId');
        Route::middleware('permission:geofence.update|geofence.enable_disable')->put('/geofencing/geofences/{geofenceId}', [GeofenceController::class, 'updateFlat'])->whereNumber('geofenceId');
        Route::middleware('permission:geofence.delete')->delete('/admin/branches/{branchId}/geofences/{geofenceId}', [GeofenceController::class, 'destroy'])->whereNumber('branchId')->whereNumber('geofenceId');
        Route::middleware('permission:geofence.delete')->delete('/geofencing/geofences/{geofenceId}', [GeofenceController::class, 'destroyFlat'])->whereNumber('geofenceId');
        Route::middleware('permission:attendance.corrections.create')->post('/admin/attendance/corrections', [AttendanceCorrectionController::class, 'store']);
        Route::middleware('permission:attendance.corrections.delete')->delete('/admin/attendance/corrections/{id}', [AttendanceCorrectionController::class, 'destroy']);

        Route::middleware('permission:attendance.manual.view|attendance.manual.create|attendance.manual.edit')->group(function () {
            Route::get('/admin/attendance/manual', [\App\Http\Controllers\Admin\ManualAttendanceController::class, 'index']);
            Route::get('/admin/attendance/manual/{id}', [\App\Http\Controllers\Admin\ManualAttendanceController::class, 'show'])->whereNumber('id');
            Route::get('/admin/attendance/manual/{id}/history', [\App\Http\Controllers\Admin\ManualAttendanceController::class, 'history'])->whereNumber('id');
        });
        Route::middleware('permission:attendance.manual.create')->group(function () {
            Route::post('/admin/attendance/manual/preview', [\App\Http\Controllers\Admin\ManualAttendanceController::class, 'preview']);
            Route::post('/admin/attendance/manual', [\App\Http\Controllers\Admin\ManualAttendanceController::class, 'store']);
        });
        Route::middleware('permission:attendance.manual.edit')->group(function () {
            Route::patch('/admin/attendance/manual/{id}', [\App\Http\Controllers\Admin\ManualAttendanceController::class, 'update'])->whereNumber('id');
            Route::post('/admin/attendance/manual/{id}/segments', [\App\Http\Controllers\Admin\ManualAttendanceController::class, 'addSegments'])->whereNumber('id');
        });
        Route::middleware('permission:attendance.manual.reverse')->post('/admin/attendance/manual/{id}/reverse', [\App\Http\Controllers\Admin\ManualAttendanceController::class, 'reverse'])->whereNumber('id');
        Route::middleware('permission:attendance.manual.bulk_create')->post('/admin/attendance/manual/bulk', [\App\Http\Controllers\Admin\ManualAttendanceController::class, 'bulk']);

        Route::middleware('permission:attendance.corrections.approve')->group(function () {
            Route::get('/admin/presence-filings/options', [PresenceFilingController::class, 'filingOptions']);
            Route::get('/admin/presence-filings', [PresenceFilingController::class, 'adminIndex']);
            Route::get('/attendance-corrections', [PresenceFilingController::class, 'adminIndex']);
            Route::get('/admin/presence-filings/counts', [PresenceFilingController::class, 'counts']);
            Route::get('/attendance-corrections/counts', [PresenceFilingController::class, 'counts']);
            Route::get('/admin/presence-filings/attendance-detail', [PresenceFilingController::class, 'adminAttendanceDetail']);
            Route::get('/admin/presence-filings/{id}/review', [PresenceFilingController::class, 'adminReview'])->whereNumber('id');
            Route::get('/admin/presence-filings/{id}/review-lite', [PresenceFilingController::class, 'adminReviewLite'])->whereNumber('id');
            Route::get('/admin/presence-filings/{id}', [PresenceFilingController::class, 'adminShow'])->whereNumber('id');
            Route::get('/attendance-corrections/{id}/review', [PresenceFilingController::class, 'adminReview'])->whereNumber('id');
            Route::get('/attendance-corrections/{id}/review-lite', [PresenceFilingController::class, 'adminReviewLite'])->whereNumber('id');
            Route::get('/attendance-corrections/{id}', [PresenceFilingController::class, 'adminShow'])->whereNumber('id');
            Route::post('/admin/presence-filings', [PresenceFilingController::class, 'adminStore']);
            Route::post('/admin/presence-filings/bulk-approve-preview', [PresenceFilingController::class, 'bulkApprovePreview']);
            Route::post('/attendance-corrections/bulk-preview', [PresenceFilingController::class, 'bulkApprovePreview']);
            Route::post('/admin/presence-filings/bulk-approve', [PresenceFilingController::class, 'bulkApprove']);
            Route::post('/attendance-corrections/bulk-approve', [PresenceFilingController::class, 'bulkApprove']);
            Route::post('/attendance-corrections/bulk-reject', [PresenceFilingController::class, 'bulkReject']);
            Route::post('/attendance-corrections/bulk-approve-filtered', [PresenceFilingController::class, 'bulkApproveFiltered']);
            Route::post('/attendance-corrections/bulk-reject-filtered', [PresenceFilingController::class, 'bulkRejectFiltered']);
            Route::get('/attendance-corrections/bulk-progress/{bulkToken}', [PresenceFilingController::class, 'bulkProgress']);
            Route::post('/admin/presence-filings/{id}/approve', [PresenceFilingController::class, 'approve']);
            Route::post('/admin/presence-filings/{id}/reject', [PresenceFilingController::class, 'reject']);
            Route::post('/attendance-corrections/{id}/approve', [PresenceFilingController::class, 'approve'])->whereNumber('id');
            Route::post('/attendance-corrections/{id}/reject', [PresenceFilingController::class, 'reject'])->whereNumber('id');
            Route::post('/admin/presence-filings/{id}/note', [PresenceFilingController::class, 'addHrNote']);
            Route::delete('/admin/presence-filings/{id}', [PresenceFilingController::class, 'destroy']);
        });

        Route::middleware('permission:holidays.view|holiday.view')->get('/admin/holidays', [HolidayController::class, 'index']);
        Route::middleware('permission:holidays.create|holidays.manage|holiday.manage')->post('/admin/holidays', [HolidayController::class, 'store']);
        Route::middleware('permission:holidays.create|holidays.manage|holiday.manage')->post('/admin/holidays/swap', [HolidayController::class, 'storeSwap']);
        Route::middleware('permission:holidays.create|holidays.manage|holiday.manage')->post('/admin/holidays/seeded/swap', [HolidayController::class, 'swapSeeded']);
        Route::middleware('permission:holidays.update|holidays.manage|holiday.manage')->post('/admin/holidays/{id}/swap', [HolidayController::class, 'swap']);
        Route::middleware('permission:holidays.update|holidays.manage|holiday.manage')->patch('/admin/holidays/{id}/swap', [HolidayController::class, 'updateSwap']);
        Route::middleware('permission:holidays.update|holidays.manage|holiday.manage')->patch('/admin/holidays/{id}', [HolidayController::class, 'update']);
        Route::middleware('permission:holidays.delete|holidays.manage|holiday.manage')->post('/admin/holidays/seeded/delete', [HolidayController::class, 'destroySeeded']);
        Route::middleware('permission:holidays.delete|holidays.manage|holiday.manage')->delete('/admin/holidays/{id}', [HolidayController::class, 'destroy'])->whereNumber('id');
        Route::middleware('permission:holidays.update|holidays.manage|holiday.manage')->post('/admin/holidays/{id}/deactivate', [HolidayController::class, 'deactivate']);

        Route::middleware('permission:can_access_reports_module|can_view_own_reports|can_view_subordinate_reports|can_view_all_reports|reports.view')->group(function () {
            Route::get('/admin/reports/detailed', [ReportsController::class, 'detailed']);
            Route::post('/admin/reports/detailed/export', [ReportsController::class, 'queueDetailedExport']);
            Route::get('/admin/reports/detailed/export/{id}/status', [ReportsController::class, 'detailedExportStatus']);
            Route::get('/admin/reports/leave-credits', [ReportsController::class, 'leaveCredits']);
            Route::get('/admin/reports/leave-credits/settings', [ReportsController::class, 'leaveCreditSettings']);
            Route::get('/admin/reports/leave-credits/{id}/history', [ReportsController::class, 'leaveCreditHistory'])->whereNumber('id');
        });
        Route::patch('/admin/reports/leave-credits/settings', [ReportsController::class, 'updateLeaveCreditSettings'])
            ->middleware('permission:settings.manage|employees.edit');

        Route::middleware('permission:recruitment.view')->group(function () {
            Route::get('/admin/recruitment/meta', [RecruitmentController::class, 'meta']);
            Route::get('/admin/recruitment/applicants', [RecruitmentController::class, 'index']);
            Route::get('/admin/recruitment/applicants/{id}', [RecruitmentController::class, 'show'])->whereNumber('id');
            Route::get('/admin/recruitment/applicants/{applicantId}/documents/{documentId}/download', [RecruitmentController::class, 'downloadDocument'])
                ->whereNumber('applicantId')
                ->whereNumber('documentId');
            Route::get('/admin/recruitment/exam-templates', [RecruitmentController::class, 'examTemplates']);
            Route::get('/admin/recruitment/exam-assignments', [RecruitmentController::class, 'examAssignments']);
        });
        Route::middleware('permission:recruitment.create')->post('/admin/recruitment/applicants', [RecruitmentController::class, 'store']);
        Route::middleware('permission:recruitment.edit')->patch('/admin/recruitment/applicants/{id}', [RecruitmentController::class, 'update'])->whereNumber('id');
        Route::middleware('permission:recruitment.delete')->delete('/admin/recruitment/applicants/{id}', [RecruitmentController::class, 'destroy'])->whereNumber('id');
        Route::middleware('permission:recruitment.documents')->group(function () {
            Route::post('/admin/recruitment/applicants/{applicantId}/documents', [RecruitmentController::class, 'storeDocument'])->whereNumber('applicantId');
            Route::post('/admin/recruitment/applicants/{applicantId}/documents/{documentId}', [RecruitmentController::class, 'updateDocument'])
                ->whereNumber('applicantId')
                ->whereNumber('documentId');
        });
        Route::middleware('permission:recruitment.interviews')->group(function () {
            Route::post('/admin/recruitment/applicants/{applicantId}/interviews', [RecruitmentController::class, 'storeInterview'])->whereNumber('applicantId');
            Route::patch('/admin/recruitment/applicants/{applicantId}/interviews/{interviewId}', [RecruitmentController::class, 'updateInterview'])
                ->whereNumber('applicantId')
                ->whereNumber('interviewId');
            Route::post('/admin/recruitment/applicants/{applicantId}/stage-action', [RecruitmentController::class, 'stageAction'])->whereNumber('applicantId');
        });
        Route::middleware('permission:recruitment.exams')->group(function () {
            Route::post('/admin/recruitment/exam-templates', [RecruitmentController::class, 'storeExamTemplate']);
            Route::patch('/admin/recruitment/exam-templates/{templateId}', [RecruitmentController::class, 'updateExamTemplate'])->whereNumber('templateId');
            Route::delete('/admin/recruitment/exam-templates/{templateId}', [RecruitmentController::class, 'destroyExamTemplate'])->whereNumber('templateId');
            Route::post('/admin/recruitment/applicants/{applicantId}/exam-assignments', [RecruitmentController::class, 'assignExam'])->whereNumber('applicantId');
            Route::patch('/admin/recruitment/exam-assignments/{assignmentId}/answers/{answerId}', [RecruitmentController::class, 'updateExamAnswerScore'])
                ->whereNumber('assignmentId')
                ->whereNumber('answerId');
        });
        Route::middleware('permission:recruitment.hiring|recruitment.convert')->post('/admin/recruitment/applicants/{applicantId}/hiring-action', [RecruitmentController::class, 'hiringAction'])
            ->whereNumber('applicantId');

        Route::middleware('permission:manage-schedules|schedule.view')->get('/admin/schedules', [ScheduleController::class, 'index']);
        Route::middleware('permission:manage-schedules|schedule.view')->get('/admin/schedules/activity', [ScheduleController::class, 'activity']);
        Route::middleware('permission:manage-schedules|schedule.manage')->post('/admin/schedules', [ScheduleController::class, 'store']);
        Route::middleware('permission:manage-schedules|schedule.assign')->post('/admin/schedules/adjustments/preview', [ScheduleController::class, 'adjustmentPreview']);
        Route::middleware('permission:manage-schedules|schedule.assign')->post('/admin/schedules/adjustments', [ScheduleController::class, 'applyAdjustment']);
        Route::middleware('permission:manage-schedules|schedule.manage')->patch('/admin/schedules/{id}', [ScheduleController::class, 'update']);
        Route::middleware('permission:manage-schedules|schedule.manage')->delete('/admin/schedules/{id}', [ScheduleController::class, 'destroy']);
        Route::middleware('permission:manage-schedules|schedule.assign')->post('/admin/schedules/{id}/assign', [ScheduleController::class, 'assign']);
        Route::middleware('permission:manage-schedules|schedule.view')->post('/admin/schedules/{id}/preview', [ScheduleController::class, 'preview']);
        Route::middleware('permission:approve-schedule|manage-schedules')->get('/admin/schedule-requests', [ScheduleRequestController::class, 'index']);
        Route::middleware('permission:approve-schedule|manage-schedules')->get('/admin/schedule-requests/{id}', [ScheduleRequestController::class, 'show']);
        Route::middleware('permission:approve-schedule|manage-schedules')->post('/admin/schedule-requests/{id}/approve', [ScheduleRequestController::class, 'approve']);
        Route::middleware('permission:approve-schedule|manage-schedules')->post('/admin/schedule-requests/{id}/reject', [ScheduleRequestController::class, 'reject']);
        Route::middleware('permission:approve-schedule|manage-schedules')->delete('/admin/schedule-requests/{id}', [ScheduleRequestController::class, 'destroy']);

        Route::middleware('permission:org.company.view|org.branch.view|org.division.view|org.department.view|org.section_unit.view|area.view|employees.view')->group(function () {
            Route::get('/employees/search-for-head-assignment', [EmployeeController::class, 'searchForHeadAssignment']);
            Route::get('/admin/employees/search-for-head-assignment', [EmployeeController::class, 'searchForHeadAssignment']);
        });

        Route::middleware('permission:employees.view')->group(function () {
            Route::get('/admin/employees', [EmployeeController::class, 'index']);
            Route::get('/admin/employees/export/csv', [EmployeeController::class, 'exportAllCsv'])->middleware('permission:employees.export');
            Route::get('/admin/employees/check-employee-code', [EmployeeController::class, 'checkEmployeeCode']);
            Route::get('/admin/employees/{id}/qr', [EmployeeController::class, 'getQr']);
            Route::get('/admin/employees/{id}/face', [EmployeeController::class, 'getFace']);
            Route::get('/admin/employees/{userId}/skills', [AdminEmployeeSkillController::class, 'index']);
            Route::get('/admin/employees/{userId}/certifications', [\App\Http\Controllers\Admin\EmployeeCertificationController::class, 'index']);
            Route::get('/admin/employees/{userId}/government-id-documents', [\App\Http\Controllers\Admin\EmployeeGovernmentIdDocumentController::class, 'index']);
            Route::get('/admin/employees/{userId}/documents', [\App\Http\Controllers\Admin\EmployeeDocumentController::class, 'index']);
            Route::get('/admin/employees/{id}/profile', [EmployeeProfileController::class, 'showForViewer']);
            Route::get('/admin/employees/{id}/organization-assignments', [EmployeeController::class, 'organizationAssignments']);
            Route::get('/admin/employees/{id}/schedule-rate-preview', [EmployeeController::class, 'scheduleRatePreview']);
        });
        Route::middleware('permission:employees.create')->group(function () {
            Route::post('/admin/employees', [EmployeeController::class, 'store']);
            Route::post('/admin/employees/import/preview', [ImportEmployeeController::class, 'preview']);
            Route::post('/admin/employees/import', [ImportEmployeeController::class, 'import']);
        });
        Route::middleware('permission:employees.edit')->group(function () {
            Route::post('/admin/employees/{id}/qr/regenerate', [EmployeeController::class, 'regenerateQr']);
            Route::delete('/admin/employees/{id}/qr', [EmployeeController::class, 'clearQr']);
            Route::post('/admin/employees/{id}/signature', [EmployeeController::class, 'saveSignature']);
            Route::delete('/admin/employees/{id}/signature', [EmployeeController::class, 'clearSignature']);
            Route::post('/admin/employees/{id}/face/register', [EmployeeController::class, 'registerFace']);
            Route::get('/admin/employees/{id}/face/register/status/{trackId}', [EmployeeController::class, 'faceRegistrationStatus']);
            Route::patch('/admin/employees/{id}/face', [EmployeeController::class, 'updateFace']);
            Route::patch('/admin/employees/{id}/toggle-active', [EmployeeController::class, 'toggleActive']);
            Route::post('/admin/employees/{userId}/skills', [AdminEmployeeSkillController::class, 'store']);
            Route::patch('/admin/employees/{userId}/skills/{id}', [AdminEmployeeSkillController::class, 'update']);
            Route::delete('/admin/employees/{userId}/skills/{id}', [AdminEmployeeSkillController::class, 'destroy']);
            Route::post('/admin/employees/{userId}/certifications', [\App\Http\Controllers\Admin\EmployeeCertificationController::class, 'store']);
            Route::post('/admin/employees/{userId}/certifications/{id}', [\App\Http\Controllers\Admin\EmployeeCertificationController::class, 'update']);
            Route::delete('/admin/employees/{userId}/certifications/{id}', [\App\Http\Controllers\Admin\EmployeeCertificationController::class, 'destroy']);
            Route::post('/admin/employees/{userId}/certifications/{id}/verify', [\App\Http\Controllers\Admin\EmployeeCertificationController::class, 'verify']);
            Route::post('/admin/employees/{userId}/government-id-documents', [\App\Http\Controllers\Admin\EmployeeGovernmentIdDocumentController::class, 'store']);
            Route::post('/admin/employees/{userId}/government-id-documents/{id}', [\App\Http\Controllers\Admin\EmployeeGovernmentIdDocumentController::class, 'update']);
            Route::delete('/admin/employees/{userId}/government-id-documents/{id}', [\App\Http\Controllers\Admin\EmployeeGovernmentIdDocumentController::class, 'destroy']);
            Route::post('/admin/employees/{userId}/government-id-documents/{id}/verify', [\App\Http\Controllers\Admin\EmployeeGovernmentIdDocumentController::class, 'verify']);
            Route::patch('/admin/employees/{userId}/government-ids', [\App\Http\Controllers\Admin\EmployeeGovernmentIdDocumentController::class, 'upsertNumbers']);
            Route::patch('/admin/employees/{userId}/bank-account', [\App\Http\Controllers\Admin\EmployeeGovernmentIdDocumentController::class, 'upsertBankAccount']);
            Route::delete('/admin/employees/{userId}/bank-account', [\App\Http\Controllers\Admin\EmployeeGovernmentIdDocumentController::class, 'deleteBankAccount']);
            Route::post('/admin/employees/{userId}/documents', [\App\Http\Controllers\Admin\EmployeeDocumentController::class, 'store']);
            Route::post('/admin/employees/{userId}/documents/{id}', [\App\Http\Controllers\Admin\EmployeeDocumentController::class, 'update']);
            Route::delete('/admin/employees/{userId}/documents/{id}', [\App\Http\Controllers\Admin\EmployeeDocumentController::class, 'destroy']);
            Route::post('/admin/employees/{userId}/documents/{id}/review', [\App\Http\Controllers\Admin\EmployeeDocumentController::class, 'review']);
            Route::post('/admin/employees/{id}/leave-credits/adjust', [EmployeeController::class, 'adjustLeaveCredits']);
        });

        // Profile PATCH: HR often has `employees.edit` without `profile.edit`; allow either.
        Route::middleware('permission:employees.edit|profile.edit')->patch('/admin/employees/{id}', [EmployeeController::class, 'update']);
        Route::middleware('permission:employees.edit|profile.picture.edit')->post('/admin/employees/{id}/photo', [EmployeeController::class, 'uploadPhoto']);
        Route::middleware('permission:employees.edit|profile.picture.edit')->delete('/admin/employees/{id}/photo', [EmployeeController::class, 'removePhoto']);

        Route::middleware('permission:manage-schedules|schedule.assign|employees.edit')->patch('/admin/employees/{id}/schedule', [EmployeeController::class, 'updateSchedule']);
        Route::middleware('permission:employees.delete')->delete('/admin/employees/{id}', [EmployeeController::class, 'destroy']);
        Route::middleware('permission:employees.delete')->post('/admin/employees/import/rollback', [ImportEmployeeController::class, 'rollback']);
        Route::middleware('permission:employees.transfer')->post('/admin/employees/{id}/transfer', [EmployeeController::class, 'transfer']);
        Route::middleware('permission:employees.password_reset')->get('/admin/employees/{id}/password', [EmployeeController::class, 'showPassword']);
        Route::middleware('permission:employees.password_reset')->post('/admin/employees/{id}/reset-password', [EmployeeController::class, 'resetPassword']);

        Route::middleware('permission:org.department.view')->get('/admin/departments', [DepartmentController::class, 'index']);
        Route::middleware('permission:org.department.manage')->post('/admin/departments', [DepartmentController::class, 'store']);
        Route::middleware('permission:org.department.view')->get('/admin/departments/{id}/employees', [DepartmentController::class, 'employees']);
        Route::middleware('permission:org.department.manage')->patch('/admin/departments/{id}', [DepartmentController::class, 'update']);
        Route::middleware('permission:org.department.manage')->delete('/admin/departments/{id}', [DepartmentController::class, 'destroy']);
        Route::middleware('permission:org.department.manage')->post('/admin/departments/{id}/assign-employees', [DepartmentController::class, 'assignEmployees']);
        Route::middleware('permission:org.department.manage')->post('/admin/departments/{id}/unassign-employees', [DepartmentController::class, 'unassignEmployees']);

        Route::middleware('permission:org.division.view')->get('/admin/divisions', [DivisionController::class, 'index']);
        Route::middleware('permission:org.division.manage')->post('/admin/divisions', [DivisionController::class, 'store']);
        Route::middleware('permission:org.division.view')->get('/admin/divisions/{id}/employees', [DivisionController::class, 'employees']);
        Route::middleware('permission:org.division.manage')->patch('/admin/divisions/{id}', [DivisionController::class, 'update']);
        Route::middleware('permission:org.division.manage')->delete('/admin/divisions/{id}', [DivisionController::class, 'destroy']);
        Route::middleware('permission:org.division.manage')->post('/admin/divisions/{id}/assign-employees', [DivisionController::class, 'assignEmployees']);
        Route::middleware('permission:org.division.manage')->post('/admin/divisions/{id}/unassign-employees', [DivisionController::class, 'unassignEmployees']);

        Route::middleware('permission:org.section_unit.view')->get('/admin/sections-or-units', [SectionUnitController::class, 'index']);
        Route::middleware('permission:org.section_unit.manage')->post('/admin/sections-or-units', [SectionUnitController::class, 'store']);
        Route::middleware('permission:org.section_unit.view')->get('/admin/sections-or-units/{id}/employees', [SectionUnitController::class, 'employees']);
        Route::middleware('permission:org.section_unit.manage')->patch('/admin/sections-or-units/{id}', [SectionUnitController::class, 'update']);
        Route::middleware('permission:org.section_unit.manage')->delete('/admin/sections-or-units/{id}', [SectionUnitController::class, 'destroy']);
        Route::middleware('permission:org.section_unit.manage')->post('/admin/sections-or-units/{id}/assign-employees', [SectionUnitController::class, 'assignEmployees']);
        Route::middleware('permission:org.section_unit.manage')->post('/admin/sections-or-units/{id}/unassign-employees', [SectionUnitController::class, 'unassignEmployees']);

        Route::middleware('permission:org.company.view')->get('/admin/companies', [CompanyController::class, 'index']);
        Route::middleware('permission:org.company.manage')->post('/admin/companies', [CompanyController::class, 'store']);
        Route::middleware('permission:org.company.view')->get('/admin/companies/{id}/branches', [CompanyController::class, 'branches']);
        Route::middleware('permission:org.company.view')->patch('/admin/companies/{id}/profile', [CompanyController::class, 'updateProfile']);
        Route::middleware('permission:org.company.manage')->patch('/admin/companies/{id}', [CompanyController::class, 'update']);
        Route::middleware('permission:org.company.manage')->delete('/admin/companies/{id}', [CompanyController::class, 'destroy']);

        Route::middleware('permission:area.view')->get('/admin/areas', [AreaController::class, 'index']);
        Route::middleware('permission:area.manage|area.create')->post('/admin/areas', [AreaController::class, 'store']);
        Route::middleware('permission:area.view')->get('/admin/companies/{companyId}/areas', [AreaController::class, 'companyAreas']);
        Route::middleware('permission:area.view')->get('/admin/areas/{id}/branches', [AreaController::class, 'branches']);
        Route::middleware('permission:area.view|area.view_employees')->get('/admin/areas/{id}/employees', [AreaController::class, 'employees']);
        Route::middleware('permission:area.manage|area.update')->patch('/admin/areas/{id}', [AreaController::class, 'update']);
        Route::middleware('permission:area.manage|area.delete')->delete('/admin/areas/{id}', [AreaController::class, 'destroy']);
        Route::middleware('permission:area.manage|area.update')->post('/admin/areas/{id}/assign-branches', [AreaController::class, 'assignBranches']);

        Route::middleware('permission:org.branch.view')->get('/admin/branches', [BranchController::class, 'index']);
        Route::middleware('permission:org.branch.manage')->post('/admin/branches', [BranchController::class, 'store']);
        Route::middleware('permission:org.branch.view')->get('/admin/branches/{id}/departments', [BranchController::class, 'departments']);
        Route::middleware('permission:org.branch.manage')->patch('/admin/branches/{id}', [BranchController::class, 'update']);
        Route::middleware('permission:org.branch.manage')->delete('/admin/branches/{id}', [BranchController::class, 'destroy']);

        Route::middleware('permission:org.company.view|org.branch.view|org.division.view|org.department.view|org.section_unit.view|area.view')->group(function () {
            Route::get('/admin/organization-leadership/{legacyType}/{legacyId}', [OrganizationLeadershipController::class, 'show']);
            Route::get('/admin/employees/{id}/approval-route-preview', [OrganizationLeadershipController::class, 'approvalRoutePreview']);
        });
        Route::middleware('permission:org.company.manage|org.branch.manage|org.division.manage|org.department.manage|org.section_unit.manage|area.manage|area.assign_head')->group(function () {
            Route::put('/admin/organization-leadership/{legacyType}/{legacyId}', [OrganizationLeadershipController::class, 'update']);
        });

        Route::middleware('permission:benefits.catalog')->group(function () {
            Route::get('/admin/benefit-catalogs', [BenefitCatalogController::class, 'index']);
            Route::post('/admin/benefit-catalogs', [BenefitCatalogController::class, 'store']);
            Route::patch('/admin/benefit-catalogs/{id}', [BenefitCatalogController::class, 'update']);
            Route::delete('/admin/benefit-catalogs/{id}', [BenefitCatalogController::class, 'destroy']);
        });
        Route::middleware('permission:benefits.assign')->group(function () {
            Route::get('/admin/employees/{userId}/benefits', [EmployeeBenefitController::class, 'index']);
            Route::post('/admin/employees/{userId}/benefits', [EmployeeBenefitController::class, 'store']);
            Route::patch('/admin/employees/{userId}/benefits/{id}', [EmployeeBenefitController::class, 'update']);
            Route::delete('/admin/employees/{userId}/benefits/{id}', [EmployeeBenefitController::class, 'destroy']);
        });

        Route::middleware('permission:leave.view')->get('/admin/leave', [LeaveController::class, 'index']);
        Route::middleware('permission:leave.view')->get('/admin/leave/counts', [LeaveController::class, 'counts']);
        Route::middleware('permission:leave.view')->get('/admin/leave/{id}/review', [LeaveController::class, 'review'])->whereNumber('id');
        Route::middleware('permission:leave.view')->get('/admin/leave/{id}/review-lite', [LeaveController::class, 'reviewLite'])->whereNumber('id');
        Route::middleware('permission:leave.view')->get('/admin/leave/{id}', [LeaveController::class, 'show'])->whereNumber('id');
        Route::middleware('permission:leave.view')->get('/leave-requests', [LeaveController::class, 'index']);
        Route::middleware('permission:leave.view')->get('/leave-requests/counts', [LeaveController::class, 'counts']);
        Route::middleware('permission:leave.view')->get('/leave-requests/{id}/review-lite', [LeaveController::class, 'reviewLite'])->whereNumber('id');
        Route::middleware('permission:leave.view')->get('/leave-requests/{id}/review', [LeaveController::class, 'review'])->whereNumber('id');
        Route::middleware('permission:leave.view')->get('/leave-requests/{id}', [LeaveController::class, 'show'])->whereNumber('id');
        Route::middleware('permission:leave.approve')->get('/admin/leave/validate-range', [LeaveController::class, 'validateLeaveDateRange']);
        Route::middleware('permission:leave.approve')->post('/admin/leave', [LeaveController::class, 'store']);
        Route::middleware('permission:leave.approve')->group(function () {
            Route::post('/admin/leave/bulk-approve-preview', [LeaveController::class, 'bulkApprovePreview']);
            Route::post('/leave-requests/bulk-preview', [LeaveController::class, 'bulkApprovePreview']);
            Route::post('/admin/leave/bulk-approve', [LeaveController::class, 'bulkApprove']);
            Route::post('/leave-requests/bulk-approve', [LeaveController::class, 'bulkApprove']);
            Route::post('/leave-requests/bulk-reject', [LeaveController::class, 'bulkReject']);
            Route::post('/leave-requests/bulk-approve-filtered', [LeaveController::class, 'bulkApproveFiltered']);
            Route::post('/leave-requests/bulk-reject-filtered', [LeaveController::class, 'bulkRejectFiltered']);
            Route::get('/leave-requests/bulk-progress/{bulkToken}', [LeaveController::class, 'bulkProgress']);
            Route::post('/admin/leave/{id}/approve', [LeaveController::class, 'approve']);
            Route::post('/admin/leave/{id}/reject', [LeaveController::class, 'reject']);
            Route::post('/leave-requests/{id}/approve', [LeaveController::class, 'approve'])->whereNumber('id');
            Route::post('/leave-requests/{id}/reject', [LeaveController::class, 'reject'])->whereNumber('id');
            Route::post('/admin/leave/{id}/document', [LeaveController::class, 'uploadDocument']);
        });
        Route::middleware('permission:leave.view')->delete('/admin/leave/{id}', [LeaveController::class, 'destroy']);
        Route::middleware('permission:leave.notes')->patch('/admin/leave/{id}/notes', [LeaveController::class, 'updateNotes']);

        Route::middleware('permission:overtime.view')->group(function () {
            Route::get('/admin/overtime', [OvertimeController::class, 'index']);
            Route::get('/admin/overtime/counts', [OvertimeController::class, 'counts']);
            Route::get('/admin/overtime/{id}/review', [OvertimeController::class, 'review'])->whereNumber('id');
            Route::get('/admin/overtime/{id}/review-lite', [OvertimeController::class, 'reviewLite'])->whereNumber('id');
            Route::get('/admin/overtime/{id}', [OvertimeController::class, 'show']);
            Route::get('/overtime-requests', [OvertimeController::class, 'index']);
            Route::get('/overtime-requests/counts', [OvertimeController::class, 'counts']);
            Route::get('/overtime-requests/{id}/review-lite', [OvertimeController::class, 'reviewLite'])->whereNumber('id');
            Route::get('/overtime-requests/{id}/review', [OvertimeController::class, 'review'])->whereNumber('id');
            Route::get('/overtime-requests/{id}', [OvertimeController::class, 'show'])->whereNumber('id');
        });
        Route::middleware('permission:overtime.export')->get('/admin/overtime/export', [OvertimeController::class, 'export']);
        Route::middleware('permission:overtime.approve')->post('/admin/overtime/bulk-approve-preview', [OvertimeController::class, 'bulkApprovePreview']);
        Route::middleware('permission:overtime.approve')->post('/overtime-requests/bulk-preview', [OvertimeController::class, 'bulkApprovePreview']);
        Route::middleware('permission:overtime.approve')->post('/admin/overtime/bulk-approve', [OvertimeController::class, 'bulkApprove']);
        Route::middleware('permission:overtime.approve')->post('/overtime-requests/bulk-approve', [OvertimeController::class, 'bulkApprove']);
        Route::middleware('permission:overtime.approve')->post('/overtime-requests/bulk-reject', [OvertimeController::class, 'bulkReject']);
        Route::middleware('permission:overtime.approve')->post('/overtime-requests/bulk-approve-filtered', [OvertimeController::class, 'bulkApproveFiltered']);
        Route::middleware('permission:overtime.approve')->post('/overtime-requests/bulk-reject-filtered', [OvertimeController::class, 'bulkRejectFiltered']);
        Route::middleware('permission:overtime.approve')->get('/overtime-requests/bulk-progress/{bulkToken}', [OvertimeController::class, 'bulkProgress']);
        Route::middleware('permission:overtime.approve')->post('/overtime-requests/{id}/approve', [OvertimeController::class, 'approve'])->whereNumber('id');
        Route::middleware('permission:overtime.approve')->post('/overtime-requests/{id}/reject', [OvertimeController::class, 'reject'])->whereNumber('id');
        Route::middleware('permission:overtime.approve')->patch('/admin/overtime/{id}/status', [OvertimeController::class, 'updateStatus']);
        Route::middleware('permission:overtime.edit_hours')->patch('/admin/overtime/{id}/hours', [OvertimeController::class, 'updateHours']);
        Route::middleware('permission:overtime.view')->delete('/admin/overtime/{id}', [OvertimeController::class, 'destroy']);

        Route::middleware('permission:overtime.override.manage')->group(function () {
            Route::get('/admin/overtime-auto-approve', [OvertimeAutoApproveOverrideController::class, 'index']);
            Route::put('/admin/overtime-auto-approve', [OvertimeAutoApproveOverrideController::class, 'sync']);
            Route::patch('/admin/overtime-auto-approve/{userId}', [OvertimeAutoApproveOverrideController::class, 'update'])->whereNumber('userId');
            Route::patch('/admin/overtime-auto-approve/{userId}/status', [OvertimeAutoApproveOverrideController::class, 'updateStatus'])->whereNumber('userId');
            Route::delete('/admin/overtime-auto-approve/{userId}', [OvertimeAutoApproveOverrideController::class, 'destroy'])->whereNumber('userId');
        });

        Route::middleware('permission:payroll.view')->group(function () {
            Route::get('/admin/payroll/classify', [PayrollController::class, 'classify']);
            Route::get('/admin/payroll/preview', [PayrollController::class, 'preview']);
            Route::get('/admin/payroll/periods', [PayrollController::class, 'periods']);
            Route::get('/admin/payroll/periods/{id}', [PayrollController::class, 'showPeriod']);
            Route::get('/admin/payroll/daily-logs', [PayrollController::class, 'dailyLogs']);
            Route::get('/admin/payroll/policy-reference', [PayrollController::class, 'policyReference']);
        });
        Route::middleware('permission:payroll.compute')->post('/admin/payroll/compute', [PayrollController::class, 'compute']);
        /** Finalize payroll batch and send payslips. */
        Route::middleware('permission:payslip.finalize')->group(function () {
            Route::post('/admin/payroll/finalize/preview', [PayrollFinalizeController::class, 'preview']);
            Route::post('/admin/payroll/finalize/execute', [PayrollFinalizeController::class, 'execute']);
            Route::post('/admin/payroll/finalize/employee', [PayrollFinalizeController::class, 'finalizeEmployee']);
            Route::post('/admin/payroll/finalize/deliver-payslips', [PayrollFinalizeController::class, 'deliverPayslips']);
            Route::post('/admin/payroll-batches/{batchId}/bulk-send-payslips', [PayrollFinalizeController::class, 'bulkSendPayslips'])->whereNumber('batchId');
            Route::get('/admin/payroll/finalize/status/{batchRunId}', [PayrollFinalizeController::class, 'executeStatus']);
            Route::delete('/admin/payroll/finalize/batch/{batchRunId}', [PayrollFinalizeController::class, 'deleteBatch']);
        });
        /** Demote finalized payslips + unlock payroll_period rows (admin only; confirm required). */
        Route::post('/admin/payroll/unlock-period', [PayrollPeriodUnlockController::class, 'unlockPayWindow']);

        Route::middleware('permission:payslip.view')->group(function () {
            Route::get('/admin/payslips', [AdminPayslipController::class, 'index']);
            Route::get('/admin/payslips/recent-by-company', [AdminPayslipController::class, 'recentByCompany']);
            Route::get('/admin/payslips/preview-scope', [AdminPayslipController::class, 'previewScope']);
            Route::get('/admin/payslips/company-default-dates', [AdminPayslipController::class, 'companyDefaultDates']);
            Route::post('/admin/payslips/preview-sample', [AdminPayslipController::class, 'previewSample']);
            Route::post('/admin/payslips/preview-sample-data', [AdminPayslipController::class, 'previewSampleData']);
            Route::post('/admin/payslips/preview-employee', [AdminPayslipController::class, 'previewEmployee']);
            Route::post('/admin/payslips/preview-employee-data', [AdminPayslipController::class, 'previewEmployeeData']);
            Route::post('/admin/payslips/view-preview-data', [AdminPayslipController::class, 'viewPreviewData']);
            Route::get('/payroll/{payrollPeriodId}/employees/{employeeId}/draft-payslip', [AdminPayslipController::class, 'draftPayslip'])
                ->whereNumber('payrollPeriodId')
                ->whereNumber('employeeId');
            Route::get('/admin/payslips/{id}/data', [AdminPayslipController::class, 'showData'])->whereNumber('id');
            Route::get('/admin/payslips/{id}/view', [AdminPayslipController::class, 'viewData'])->whereNumber('id');
        });
        Route::middleware('permission:payslip.generate')->group(function () {
            Route::post('/admin/payslips/generate', [AdminPayslipController::class, 'generate']);
            Route::delete('/admin/payslips/batch/{id}', [AdminPayslipController::class, 'destroyDraftBatch'])->whereNumber('id');
        });
        Route::middleware('permission:thirteenth_month.view')
            ->get('/admin/thirteenth-month', [ThirteenthMonthPaySettingsController::class, 'show']);
        Route::middleware('permission:thirteenth_month.manage')
            ->put('/admin/thirteenth-month', [ThirteenthMonthPaySettingsController::class, 'update']);
        Route::middleware('permission:execom.view')->group(function () {
            Route::get('/admin/execom/employees', [ExecomManagementController::class, 'index']);
            Route::get('/admin/execom/employees/{id}/history', [ExecomManagementController::class, 'history'])->whereNumber('id');
            Route::get('/admin/execom/payroll-settings', [ExecomPayrollSettingsController::class, 'show']);
            Route::get('/admin/execom/payroll/batches', [ExecomPayrollController::class, 'recentBatches']);
            Route::get('/admin/execom/payroll/batches/{id}/status', [ExecomPayrollController::class, 'batchStatus'])->whereNumber('id');
            Route::get('/admin/execom/payroll/batches/{id}/payslips', [ExecomPayrollController::class, 'batchPayslips'])->whereNumber('id');
            Route::get('/admin/execom/payroll/draft', [ExecomPayrollController::class, 'viewDraft']);
            Route::get('/admin/execom/payroll/finalized', [ExecomPayrollController::class, 'viewFinalized']);
        });
        Route::middleware('permission:execom.manage')->group(function () {
            Route::post('/admin/execom/employees', [ExecomManagementController::class, 'store']);
            Route::patch('/admin/execom/employees/{id}', [ExecomManagementController::class, 'update'])->whereNumber('id');
            Route::delete('/admin/execom/employees/{id}', [ExecomManagementController::class, 'destroy'])->whereNumber('id');
            Route::put('/admin/execom/payroll-settings', [ExecomPayrollSettingsController::class, 'update']);
        });
        Route::middleware('permission:execom.payroll.generate')->group(function () {
            Route::post('/admin/execom/payroll/generate', [ExecomPayrollController::class, 'generateDraft']);
            Route::post('/admin/execom/payroll/batches/{id}/recompute', [ExecomPayrollController::class, 'recomputeDraft'])->whereNumber('id');
        });
        Route::middleware('permission:execom.payroll.finalize')->group(function () {
            Route::post('/admin/execom/payroll/batches/{id}/finalize', [ExecomPayrollController::class, 'finalize'])->whereNumber('id');
        });
        Route::middleware('permission:execom.reports')->group(function () {
            Route::get('/admin/execom/payroll/batches/{id}/report/pdf', [ExecomPayrollController::class, 'downloadReport'])->whereNumber('id');
            Route::get('/admin/execom/payroll/batches/{id}/deductions-report/pdf', [ExecomPayrollController::class, 'downloadDeductionsReport'])->whereNumber('id');
        });
        Route::middleware('permission:consultant.view|payslip.generate|consultant.payroll.generate')->group(function () {
            Route::get('/admin/consultant/payroll/batches', [ConsultantPayrollController::class, 'recentBatches']);
            Route::get('/admin/consultant/payroll/batches/{id}/status', [ConsultantPayrollController::class, 'batchStatus'])->whereNumber('id');
            Route::get('/admin/consultant/payroll/batches/{id}/payslips', [ConsultantPayrollController::class, 'batchPayslips'])->whereNumber('id');
            Route::get('/admin/consultant/payroll/draft', [ConsultantPayrollController::class, 'viewDraft']);
            Route::get('/admin/consultant/payroll/finalized', [ConsultantPayrollController::class, 'viewFinalized']);
        });
        Route::middleware('permission:consultant.payroll.generate|payslip.generate')->group(function () {
            Route::post('/admin/consultant/payroll/generate', [ConsultantPayrollController::class, 'generateDraft']);
            Route::post('/admin/consultant/payroll/batches/{id}/recompute', [ConsultantPayrollController::class, 'recomputeDraft'])->whereNumber('id');
        });
        Route::middleware('permission:consultant.payroll.finalize|payslip.finalize')->group(function () {
            Route::post('/admin/consultant/payroll/batches/{id}/finalize', [ConsultantPayrollController::class, 'finalize'])->whereNumber('id');
        });
        Route::middleware('permission:consultant.reports|payslip.download|payslip.finalize')->group(function () {
            Route::get('/admin/consultant/payroll/batches/{id}/report/pdf', [ConsultantPayrollController::class, 'downloadReport'])->whereNumber('id');
            Route::get('/admin/consultant/payroll/batches/{id}/deductions-report/pdf', [ConsultantPayrollController::class, 'downloadDeductionsReport'])->whereNumber('id');
            Route::get('/admin/consultant/payroll/batches/{id}/report/xlsx', [ConsultantPayrollController::class, 'downloadReportExcel'])->whereNumber('id');
            Route::get('/admin/consultant/payroll/batches/{id}/deductions-report/xlsx', [ConsultantPayrollController::class, 'downloadDeductionsReportExcel'])->whereNumber('id');
            Route::get('/admin/consultant/payroll/batches/{id}/accounting-entry/xlsx', [ConsultantPayrollController::class, 'downloadAccountingEntryExcel'])->whereNumber('id');
        });
        Route::middleware('permission:payslip.download')->group(function () {
            Route::get('/admin/payslips/{id}/pdf', [AdminPayslipController::class, 'download'])->whereNumber('id');
            Route::post('/admin/payslips/zip', [AdminPayslipController::class, 'downloadZip']);
            Route::post('/admin/payroll-batches/{batchId}/bulk-download-pdf', [AdminPayslipController::class, 'bulkDownloadBatchPdf'])->whereNumber('batchId');
            Route::get('/admin/payslip-bulk-downloads/{id}/status', [AdminPayslipController::class, 'bulkDownloadStatus'])->whereNumber('id');
            Route::get('/admin/payslip-bulk-downloads/{id}/download', [AdminPayslipController::class, 'downloadBulkZip'])->whereNumber('id');
        });
        Route::middleware('permission:payslip.download|payslip.finalize')->group(function () {
            Route::get('/payroll-runs/{id}/company/{companyId}/payroll-report/pdf', [PayrollReportController::class, 'downloadForRunCompany'])
                ->whereNumber('id')
                ->whereNumber('companyId');
            Route::get('/payroll-runs/{id}/company/{companyId}/payroll-deductions-report/pdf', [PayrollReportController::class, 'downloadDeductionsForRunCompany'])
                ->whereNumber('id')
                ->whereNumber('companyId');
            Route::get('/payroll-runs/{id}/company/{companyId}/payroll-report/xlsx', [PayrollReportController::class, 'downloadExcelForRunCompany'])
                ->whereNumber('id')
                ->whereNumber('companyId');
            Route::get('/payroll-runs/{id}/company/{companyId}/payroll-deductions-report/xlsx', [PayrollReportController::class, 'downloadDeductionsExcelForRunCompany'])
                ->whereNumber('id')
                ->whereNumber('companyId');
            Route::get('/payroll-runs/{id}/company/{companyId}/accounting-entry/xlsx', [PayrollReportController::class, 'downloadAccountingEntryExcelForRunCompany'])
                ->whereNumber('id')
                ->whereNumber('companyId');
            Route::get('/payroll-runs/{id}/company/{companyId}/refunds/basic-pay/xlsx', [PayrollReportController::class, 'downloadBasicPayRefundListExcel'])
                ->whereNumber('id')
                ->whereNumber('companyId');
            Route::get('/payroll-runs/{id}/company/{companyId}/refunds/non-basic-pay/xlsx', [PayrollReportController::class, 'downloadNonBasicPayRefundListExcel'])
                ->whereNumber('id')
                ->whereNumber('companyId');
            Route::get('/bank-payroll-export/cutoffs', [BankPayrollExportController::class, 'cutoffs']);
            Route::get('/bank-payroll-export/{bank}/preview', [BankPayrollExportController::class, 'previewByCutoff'])
                ->where('bank', '[A-Za-z0-9]+');
            Route::get('/bank-payroll-export/{bank}/xls', [BankPayrollExportController::class, 'downloadXlsByCutoff'])
                ->where('bank', '[A-Za-z0-9]+');
            Route::get('/bank-payroll-export/{bank}/csv', [BankPayrollExportController::class, 'downloadCsvByCutoff'])
                ->where('bank', '[A-Za-z0-9]+');
            Route::get('/bank-payroll-export/{bank}/pdf', [BankPayrollExportController::class, 'downloadPdfByCutoff'])
                ->where('bank', '[A-Za-z0-9]+');
            Route::get('/payroll-runs/{id}/bank-payroll-export/{bank}/preview', [BankPayrollExportController::class, 'preview'])
                ->whereNumber('id')
                ->where('bank', '[A-Za-z0-9]+');
            Route::get('/payroll-runs/{id}/bank-payroll-export/{bank}/xls', [BankPayrollExportController::class, 'downloadXls'])
                ->whereNumber('id')
                ->where('bank', '[A-Za-z0-9]+');
            Route::get('/payroll-runs/{id}/bank-payroll-export/{bank}/csv', [BankPayrollExportController::class, 'downloadCsv'])
                ->whereNumber('id')
                ->where('bank', '[A-Za-z0-9]+');
            Route::get('/payroll-runs/{id}/bank-payroll-export/{bank}/pdf', [BankPayrollExportController::class, 'downloadPdf'])
                ->whereNumber('id')
                ->where('bank', '[A-Za-z0-9]+');
            Route::get('/reports/payroll-report', [PayrollReportController::class, 'downloadFromReports']);
            Route::get('/reports/payroll-report/xlsx', [PayrollReportController::class, 'downloadExcelFromReports']);
            Route::get('/reports/payroll-deductions-report', [PayrollReportController::class, 'downloadDeductionsFromReports']);
            Route::get('/reports/payroll-deductions-report/xlsx', [PayrollReportController::class, 'downloadDeductionsExcelFromReports']);
            Route::get('/reports/deduction-alphalist/cutoffs', [PayrollReportController::class, 'deductionAlphalistCutoffs']);
            Route::get('/reports/deduction-alphalist', [PayrollReportController::class, 'deductionAlphalist']);
            Route::get('/reports/deduction-alphalist/xlsx', [PayrollReportController::class, 'downloadDeductionAlphalistExcel']);
        });
        Route::middleware('permission:payroll_accounting.view')->group(function () {
            Route::get('/admin/payroll-accounting/components', [AccountingVariableMappingController::class, 'index']);
            Route::get('/admin/payroll-accounting/variables', [AccountingVariableMappingController::class, 'variables']);
            Route::get('/admin/payroll-accounting/components/{id}/history', [AccountingVariableMappingController::class, 'history'])->whereNumber('id');
            Route::get('/admin/payroll-accounting/finalized-runs', [AccountingVariableMappingController::class, 'finalizedRuns']);
            Route::get('/admin/payroll-accounting/compare/{runId}/{companyId}', [AccountingVariableMappingController::class, 'compare'])->whereNumber('runId')->whereNumber('companyId');
        });
        Route::middleware('permission:payroll_accounting.manage')->group(function () {
            Route::post('/admin/payroll-accounting/components', [AccountingVariableMappingController::class, 'store']);
            Route::put('/admin/payroll-accounting/components/{id}/mapping', [AccountingVariableMappingController::class, 'saveMapping'])->whereNumber('id');
            Route::patch('/admin/payroll-accounting/components/{id}/entry-type', [AccountingVariableMappingController::class, 'updateEntryType'])->whereNumber('id');
            Route::delete('/admin/payroll-accounting/components/{id}/mapping', [AccountingVariableMappingController::class, 'clearMapping'])->whereNumber('id');
            Route::delete('/admin/payroll-accounting/components/{id}', [AccountingVariableMappingController::class, 'destroy'])->whereNumber('id');
        });
        Route::middleware('permission:approval.workflow.manage')->group(function () {
            Route::get('/admin/approval-workflow-settings', [ApprovalWorkflowSettingsController::class, 'index']);
            Route::put('/admin/approval-workflow-settings', [ApprovalWorkflowSettingsController::class, 'update']);
        });
        Route::middleware('permission:payroll.policies')->group(function () {
            Route::get('/admin/payroll/employment-payroll-settings', [EmploymentPayrollSettingsController::class, 'show']);
            Route::put('/admin/payroll/employment-payroll-settings', [EmploymentPayrollSettingsController::class, 'update']);
            Route::get('/admin/payroll/policies', [PayPolicyController::class, 'index']);
            Route::get('/admin/payroll/policies/companies', [PayPolicyController::class, 'companies']);
            Route::get('/admin/payroll/policies/condition-keys', [PayPolicyController::class, 'conditionKeys']);
            Route::get('/admin/payroll/policies/employment-types', [PayPolicyController::class, 'employmentTypes']);
            Route::get('/admin/payroll/policies/preview', [PayPolicyController::class, 'preview']);
            Route::get('/admin/payroll/policies/{id}', [PayPolicyController::class, 'show'])->whereNumber('id');
            Route::post('/admin/payroll/policies', [PayPolicyController::class, 'store']);
            Route::put('/admin/payroll/policies/{id}', [PayPolicyController::class, 'update'])->whereNumber('id');
            Route::post('/admin/payroll/policies/{id}/duplicate', [PayPolicyController::class, 'duplicate'])->whereNumber('id');
            Route::delete('/admin/payroll/policies/{id}', [PayPolicyController::class, 'destroy'])->whereNumber('id');
        });
        Route::middleware('permission:government_deductions.view|government_deductions.rates.view|government_deductions.audit|payroll.view')->group(function () {
            Route::get('/admin/payroll/statutory-rates', [GovernmentContributionController::class, 'rates']);
            Route::get('/admin/payroll/statutory-rates/history', [GovernmentContributionController::class, 'rateHistory']);
            Route::get('/admin/payroll/statutory/dashboard-summary', [GovernmentContributionController::class, 'dashboardSummary']);
            Route::get('/admin/payroll/remittances', [GovernmentContributionController::class, 'remittances']);
            Route::post('/admin/payroll/statutory/calculate', [GovernmentContributionController::class, 'calculate']);
            Route::post('/admin/payroll/withholding-tax/preview', [GovernmentContributionController::class, 'previewWithholdingTax']);
            Route::post('/admin/payroll/withholding-tax/classify-earnings', [GovernmentContributionController::class, 'classifyEarnings']);
            Route::post('/admin/payroll/withholding-tax/year-end-adjustment', [GovernmentContributionController::class, 'yearEndAdjustment']);
            Route::post('/admin/payroll/withholding-tax/retroactive-preview', [GovernmentContributionController::class, 'retroactiveTaxPreview']);
            Route::get('/admin/payroll/tax-tables', [GovernmentContributionController::class, 'taxTables']);
            Route::get('/admin/employees/{userId}/statutory-contributions', [GovernmentContributionController::class, 'history']);
            Route::get('/admin/employees/{userId}/tax-profile', [GovernmentContributionController::class, 'showEmployeeTaxProfile']);
            Route::get('/admin/payroll/government-deduction-exemptions', [EmployeeGovernmentDeductionSettingController::class, 'index']);
            Route::get('/admin/employees/{userId}/government-deduction-exemption', [EmployeeGovernmentDeductionSettingController::class, 'show']);
            Route::post('/admin/payroll/government-deductions/generate', [GovernmentContributionController::class, 'generateEmployeeDeductions']);
            Route::get('/admin/payroll/remittances/{id}', [GovernmentContributionController::class, 'showRemittance']);
        });
        Route::middleware('permission:government_deductions.manage|government_deductions.remittances.manage')->group(function () {
            Route::put('/admin/payroll/statutory-rates/{code}', [GovernmentContributionController::class, 'upsertRate']);
            Route::post('/admin/payroll/remittances/generate', [GovernmentContributionController::class, 'generateRemittance']);
            Route::post('/admin/payroll/government-deductions/save', [GovernmentContributionController::class, 'saveEmployeeDeductions']);
            Route::put('/admin/employees/{userId}/tax-profile', [GovernmentContributionController::class, 'upsertEmployeeTaxProfile']);
            Route::put('/admin/employees/{userId}/government-deduction-exemption', [EmployeeGovernmentDeductionSettingController::class, 'update']);
            Route::post('/admin/payroll/government-deduction-exemptions/bulk', [EmployeeGovernmentDeductionSettingController::class, 'bulkUpdate']);
        });
        Route::middleware('permission:compensation.view|compensation.employee_compensation.view')->group(function () {
            Route::get('/admin/pay-components', [PayComponentController::class, 'index']);
            Route::get('/admin/employee-compensation', [EmployeeCompensationController::class, 'index']);
            Route::get('/admin/pay-cycles', [PayCycleController::class, 'index']);
            Route::post('/admin/pay-cycles/preview', [PayCycleController::class, 'preview']);
            Route::get('/admin/deduction-schedule-settings', [DeductionScheduleController::class, 'index']);
            Route::get('/admin/deduction-schedule-settings/next-deduction-dates', [DeductionScheduleController::class, 'nextDeductionDates']);
        });
        Route::middleware('permission:compensation.pay_components.manage|compensation.pay_cycles.manage')->group(function () {
            Route::post('/admin/pay-components', [PayComponentController::class, 'store']);
            Route::patch('/admin/pay-components/{id}', [PayComponentController::class, 'update']);
            Route::delete('/admin/pay-components/{id}', [PayComponentController::class, 'destroy']);
            Route::post('/admin/pay-cycles', [PayCycleController::class, 'store']);
            Route::patch('/admin/pay-cycles/{id}', [PayCycleController::class, 'update']);
            Route::delete('/admin/pay-cycles/{id}', [PayCycleController::class, 'destroy']);
            Route::patch('/admin/deduction-schedule-settings', [DeductionScheduleController::class, 'update']);
            Route::post('/admin/deduction-schedule-settings/batch', [DeductionScheduleController::class, 'batchUpdate']);
        });
        Route::middleware('permission:compensation.employee_compensation.assign')->group(function () {
            Route::post('/admin/employee-compensation/assign', [EmployeeCompensationController::class, 'assign']);
            Route::patch('/admin/employees/{userId}/compensation/{id}', [EmployeeCompensationController::class, 'update']);
            Route::delete('/admin/employees/{userId}/compensation/legacy-basic-salary', [EmployeeCompensationController::class, 'clearLegacyBasicSalary']);
            Route::delete('/admin/employees/{userId}/compensation/{id}', [EmployeeCompensationController::class, 'destroy']);
        });

        Route::middleware('permission:loans.types.manage')->group(function () {
            Route::get('/admin/deduction-types', [DeductionTypeController::class, 'index']);
            Route::post('/admin/deduction-types', [DeductionTypeController::class, 'store']);
            Route::patch('/admin/deduction-types/{id}', [DeductionTypeController::class, 'update']);
        });
        Route::middleware('permission:loans.assign')->group(function () {
            Route::get('/admin/employees/{userId}/pay-deductions', [EmployeeDeductionController::class, 'index']);
            Route::post('/admin/employees/{userId}/pay-deductions', [EmployeeDeductionController::class, 'store']);
            Route::patch('/admin/employees/{userId}/pay-deductions/{id}', [EmployeeDeductionController::class, 'update']);
            Route::post('/admin/employees/{userId}/pay-deductions/{id}/early-payoff', [EmployeeDeductionController::class, 'earlyPayoff']);
            Route::patch('/admin/employees/{userId}/pay-deductions/{id}/balance', [EmployeeDeductionController::class, 'adjustBalance']);
            Route::get('/admin/employees/{userId}/pay-deductions/{id}/audit-logs', [EmployeeDeductionController::class, 'auditLogs']);
        });
        Route::middleware('permission:loans.view')->group(function () {
            Route::get('/admin/employee-deductions/active', [EmployeeDeductionController::class, 'activeInScope']);
            Route::get('/admin/loan-requests', [LoanRequestController::class, 'index']);
            Route::get('/admin/loan-requests/{id}', [LoanRequestController::class, 'show']);
        });
        Route::middleware('permission:loans.approve')->group(function () {
            Route::post('/admin/loan-requests/{id}/approve', [LoanRequestController::class, 'approve']);
            Route::post('/admin/loan-requests/{id}/reject', [LoanRequestController::class, 'reject']);
        });

        Route::middleware('permission:refunds.view')->group(function () {
            Route::get('/admin/refunds', [RefundController::class, 'index']);
            Route::get('/admin/refunds/counts', [RefundController::class, 'counts']);
            Route::get('/admin/refunds/export/companies', [RefundController::class, 'nonBasicRefundExportCompanies']);
            Route::get('/admin/refunds/export/non-basic', [RefundController::class, 'exportNonBasicRefunds']);
            Route::get('/admin/refunds/correction-context', [RefundController::class, 'correctionContext']);
            Route::get('/admin/refunds/{id}', [RefundController::class, 'show'])->whereNumber('id');
        });
        Route::middleware('permission:refunds.create')->group(function () {
            Route::post('/admin/refunds/preview', [RefundController::class, 'preview']);
            Route::post('/admin/refunds', [RefundController::class, 'store']);
            Route::patch('/admin/refunds/{id}', [RefundController::class, 'update'])->whereNumber('id');
        });
        Route::middleware('permission:refunds.approve|refunds.process')->group(function () {
            Route::post('/admin/refunds/{id}/{action}', [RefundController::class, 'transition'])
                ->whereNumber('id')
                ->where('action', 'submit|start-review|approve|reject|cancel|void');
        });

        Route::middleware('permission:rbac.manage')->get('/admin/rbac/matrix', [RbacController::class, 'matrix']);
        Route::middleware('permission:rbac.audit')->get('/admin/rbac/audit', [RbacController::class, 'auditLog']);
        Route::middleware('permission:rbac.manage')->post('/admin/rbac/roles/{roleKey}/reset-defaults', [RbacController::class, 'resetRoleToDefaults']);
        Route::middleware('permission:rbac.manage')->put('/admin/rbac/roles/{roleKey}', [RbacController::class, 'syncRole']);

        Route::middleware('permission:users.view')->group(function () {
            Route::get('/admin/user-accounts', [AdminUserAccountController::class, 'index']);
            Route::get('/admin/user-accounts/{id}', [AdminUserAccountController::class, 'show']);
            Route::get('/admin/user-accounts/{id}/activity', [AdminUserAccountController::class, 'activity']);
        });
        Route::middleware('permission:users.manage')->group(function () {
            Route::post('/admin/user-accounts/bulk', [AdminUserAccountController::class, 'bulkUpdate']);
            Route::post('/admin/user-accounts', [AdminUserAccountController::class, 'store']);
            Route::patch('/admin/user-accounts/{id}', [AdminUserAccountController::class, 'update']);
            Route::post('/admin/user-accounts/{id}/reset-password', [AdminUserAccountController::class, 'resetPassword']);
        });

        Route::middleware('permission:email_notifications.view|email_notifications.manage|settings.manage')->group(function () {
            Route::get('/admin/email-notifications/settings', [EmailNotificationController::class, 'index']);
            Route::get('/admin/email-notifications/templates', [EmailNotificationController::class, 'templates']);
            Route::get('/admin/email-notifications/logs', [EmailNotificationController::class, 'logs']);
        });
        Route::middleware('permission:email_notifications.manage|settings.manage')->group(function () {
            Route::patch('/admin/email-notifications/settings/{id}', [EmailNotificationController::class, 'updateSetting']);
            Route::get('/admin/email-notifications/templates/{id}/preview', [EmailNotificationController::class, 'previewTemplate']);
            Route::patch('/admin/email-notifications/templates/{id}', [EmailNotificationController::class, 'updateTemplate']);
            Route::post('/admin/email-notifications/logs/{id}/retry', [EmailNotificationController::class, 'retryLog']);
            Route::post('/admin/email-notifications/test', [EmailNotificationController::class, 'testEmail']);
            Route::post('/admin/email-notifications/clear-cache', [EmailNotificationController::class, 'clearCache']);
        });

        // Employee status management and regularization approval (HR)
        Route::middleware('permission:employees.view')->group(function () {
            Route::get('/admin/employee-status/settings', [EmployeeStatusController::class, 'settings']);
            Route::get('/admin/employee-status/{userId}', [EmployeeStatusController::class, 'show']);
            Route::get('/admin/regularization/upcoming', [EmployeeStatusController::class, 'upcomingRegularizations']);
            Route::get('/admin/regularization/recommendations', [RegularizationApprovalController::class, 'index']);
        });
        Route::middleware('permission:employees.edit')->group(function () {
            Route::patch('/admin/employee-status/{userId}', [EmployeeStatusController::class, 'update']);
            Route::patch('/admin/employee-status/settings', [EmployeeStatusController::class, 'updateSettings']);
            Route::post('/admin/regularization/recommend', [RegularizationController::class, 'submitRecommendation']);
            Route::post('/admin/regularization/recommendations/{id}/approve', [RegularizationApprovalController::class, 'approve']);
            Route::post('/admin/regularization/recommendations/{id}/reject', [RegularizationApprovalController::class, 'reject']);
        });
    });
});
