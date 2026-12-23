import { Suspense, lazy } from 'react'
import { lazyWithChunkReload } from '@/lib/lazyWithChunkReload'
import { Navigate, Route } from 'react-router-dom'
import { EmployeeListRedirect, LegacyTeamPayslipsRedirect, ToEmployeesRedirect } from '@/routes/hrPanelRouteRedirects'
import { DataTableRouteFallback, MyScheduleRouteFallback, ProfileRouteFallback } from '@/components/skeletons/RoutePageFallbacks.jsx'
import { ErrorBoundary } from '@/components/ErrorBoundary'

const AdminEmployees = lazy(() => import('@/pages/AdminEmployees'))
const AdminEmployeeProfile = lazy(() => import('@/pages/AdminEmployeeProfile'))
const AdminRegularization = lazy(() => import('@/pages/AdminRegularization'))
const AdminDailyComputation = lazy(() => import('@/pages/AdminDailyComputation'))
const GovernmentDeductionPage = lazy(() => import('@/pages/GovernmentDeductionPage'))
const AdminPayCycleManagementPage = lazy(() => import('@/pages/AdminPayCycleManagementPage'))
const AdminPayComponentsPage = lazy(() => import('@/pages/AdminPayComponentsPage'))
const AdminThirteenthMonthPayPage = lazy(() => import('@/pages/AdminThirteenthMonthPayPage'))
const AdminDeductionScheduleSettingsPage = lazy(() => import('@/pages/AdminDeductionScheduleSettingsPage'))
const AdminDeductionsLoansPage = lazy(() => import('@/pages/AdminDeductionsLoansPage'))
const AdminGeneratePayslipsPage = lazy(() => import('@/pages/AdminGeneratePayslipsPage'))
const AdminFinalizePayrollPage = lazy(() => import('@/pages/AdminFinalizePayrollPage'))
const AdminExecomManagementPage = lazy(() => import('@/pages/AdminExecomManagementPage'))
const AdminExecomFinalizePayrollPage = lazy(() => import('@/pages/AdminExecomFinalizePayrollPage'))
const AdminConsultantFinalizePayrollPage = lazy(() => import('@/pages/AdminConsultantFinalizePayrollPage'))
const TeamPayslipsPage = lazy(() => import('@/pages/TeamPayslipsPage'))
const AdminPayslipViewPage = lazy(() => import('@/pages/AdminPayslipViewPage'))
const EmployeeLoansDeductionsPage = lazy(() => import('@/pages/EmployeeLoansDeductionsPage'))
const ScheduleRequestsPage = lazy(() => import('@/pages/ScheduleRequestsPage'))
const MySchedule = lazy(() => import('@/pages/MySchedule'))
const AdminDashboard = lazy(() => import('@/pages/AdminDashboard'))
const AdminAttendance = lazy(() => import('@/pages/AdminAttendance'))
const ManualAttendance = lazy(() => import('@/pages/ManualAttendance'))
const AdminEmployeeLogs = lazy(() => import('@/pages/AdminEmployeeLogs'))
const AdminGeofencing = lazyWithChunkReload(() => import('@/pages/AdminGeofencing'))
const AdminReports = lazy(() => import('@/pages/AdminReports'))
const AdminCompanies = lazy(() => import('@/pages/AdminCompanies'))
const AdminAreas = lazy(() => import('@/pages/AdminAreas'))
const AdminBranches = lazy(() => import('@/pages/AdminBranches'))
const AdminDepartments = lazy(() => import('@/pages/AdminDepartments'))
const AdminDivisions = lazy(() => import('@/pages/AdminDivisions'))
const AdminSectionUnits = lazy(() => import('@/pages/AdminSectionUnits'))
const OrganizationsLayout = lazy(() => import('@/layouts/OrganizationsLayout').then((m) => ({ default: m.OrganizationsLayout })))
const AdminLeave = lazy(() => import('@/pages/AdminLeave'))
const AdminLeaveCredits = lazy(() => import('@/pages/AdminLeaveCredits'))
const AdminHoliday = lazy(() => import('@/pages/AdminHoliday'))
const AdminOvertime = lazy(() => import('@/pages/AdminOvertime'))
const AdminOvertimeAutoApprove = lazy(() => import('@/pages/AdminOvertimeAutoApprove'))
const AdminRecruitment = lazy(() => import('@/pages/AdminRecruitment'))
const NotificationsCenter = lazy(() => import('@/pages/NotificationsCenter'))
const AdminEmailNotifications = lazy(() => import('@/pages/AdminEmailNotifications'))
const AdminEvaluation = lazy(() => import('@/pages/AdminEvaluation'))
const AdminRefundsPage = lazy(() => import('@/pages/AdminRefundsPage'))
const AdminPayrollAccountingMappingPage = lazy(() => import('@/pages/AdminPayrollAccountingMappingPage'))
const EmployeeDashboard = lazy(() => import('@/pages/EmployeeDashboard'))
const EmployeeAttendance = lazy(() => import('@/pages/EmployeeAttendance'))
const EmployeeHolidaysPage = lazy(() => import('@/pages/EmployeeHolidaysPage'))
const EmployeeCorrectionRequests = lazy(() => import('@/pages/EmployeeCorrectionRequests'))
const EmployeeLeave = lazy(() => import('@/pages/EmployeeLeave'))
const EmployeeOvertime = lazy(() => import('@/pages/EmployeeOvertime'))
const AttendanceCorrections = lazy(() => import('@/pages/AttendanceCorrections'))
const AdminSchedules = lazy(() => import('@/pages/AdminSchedules'))
const AdminPolicySettings = lazy(() => import('@/pages/AdminPolicySettings'))
const AdminApprovalWorkflowSettings = lazy(() => import('@/pages/AdminApprovalWorkflowSettings'))
const AdminUsersPermissions = lazy(() => import('@/pages/AdminUsersPermissions'))
const AdminPayrollLogisticsPlaceholder = lazy(() => import('@/pages/AdminPayrollLogisticsPlaceholder'))
const AdminEmployeeCompensationPage = lazy(() => import('@/pages/AdminEmployeeCompensationPage'))
const EmployeeMyQr = lazy(() => import('@/pages/EmployeeMyQr'))

function withSuspense(node, fallback) {
  return (
    <ErrorBoundary>
      <Suspense fallback={fallback}>{node}</Suspense>
    </ErrorBoundary>
  )
}

export const HR_PANEL_CHILD_ROUTES = [
  <Route key="hr-idx" index element={<Navigate to="dashboard" replace />} />,
  <Route key="hr-dash" path="dashboard" element={withSuspense(<AdminDashboard />, <DataTableRouteFallback titleWidth="w-64" />)} />,
  <Route key="hr-emp" path="employees" element={withSuspense(<AdminEmployees />, <DataTableRouteFallback titleWidth="w-72" />)} />,
  <Route key="hr-emp-list" path="employees/list" element={<EmployeeListRedirect />} />,
  <Route key="hr-emp-add" path="employees/add" element={withSuspense(<AdminEmployees />, <DataTableRouteFallback titleWidth="w-72" />)} />,
  <Route key="hr-users" path="users-permissions" element={withSuspense(<AdminUsersPermissions />, <DataTableRouteFallback titleWidth="w-72" />)} />,
  <Route
    key="hr-emp-id"
    path="employees/:employeeId"
    element={withSuspense(<AdminEmployeeProfile />, <ProfileRouteFallback />)}
  />,
  <Route
    key="hr-reg"
    path="regularization"
    element={withSuspense(<AdminRegularization />, <DataTableRouteFallback titleWidth="w-64" />)}
  />,
  <Route key="hr-recruitment-root" path="recruitment" element={<Navigate to="applicants" replace />} />,
  <Route
    key="hr-recruitment"
    path="recruitment/:tab"
    element={withSuspense(<AdminRecruitment />, <DataTableRouteFallback titleWidth="w-72" />)}
  />,
  <Route key="hr-ep1" path="employees/employee-profile/personal-info" element={<ToEmployeesRedirect />} />,
  <Route key="hr-ep2" path="employees/employee-profile/employment" element={<ToEmployeesRedirect />} />,
  <Route key="hr-ep3" path="employees/employee-profile/compensation" element={<ToEmployeesRedirect />} />,
  <Route key="hr-ep4" path="employees/employee-profile/benefits" element={<ToEmployeesRedirect />} />,
  <Route key="hr-ep5" path="employees/employee-profile/documents" element={<ToEmployeesRedirect />} />,
  <Route key="hr-ep6" path="employees/employee-profile/emergency-contacts" element={<ToEmployeesRedirect />} />,
  <Route key="hr-ep7" path="employees/employee-profile/skills" element={<ToEmployeesRedirect />} />,
  <Route
    key="hr-org"
    path="organizations"
    element={withSuspense(<OrganizationsLayout />, <DataTableRouteFallback titleWidth="w-64" />)}
  >
    <Route index element={<Navigate to="companies" replace />} />
    <Route path="companies" element={withSuspense(<AdminCompanies />, <DataTableRouteFallback titleWidth="w-64" />)} />
    <Route path="areas" element={withSuspense(<AdminAreas />, <DataTableRouteFallback titleWidth="w-64" />)} />
    <Route path="branches" element={withSuspense(<AdminBranches />, <DataTableRouteFallback titleWidth="w-64" />)} />
    <Route path="divisions" element={withSuspense(<AdminDivisions />, <DataTableRouteFallback titleWidth="w-64" />)} />
    <Route path="departments" element={withSuspense(<AdminDepartments />, <DataTableRouteFallback titleWidth="w-64" />)} />
    <Route path="sections" element={withSuspense(<AdminSectionUnits />, <DataTableRouteFallback titleWidth="w-64" />)} />
  </Route>,
  <Route key="hr-co-legacy" path="companies" element={<Navigate to="../organizations/companies" replace />} />,
  <Route key="hr-ar-legacy" path="areas" element={<Navigate to="../organizations/areas" replace />} />,
  <Route key="hr-br-legacy" path="branches" element={<Navigate to="../organizations/branches" replace />} />,
  <Route key="hr-de-legacy" path="departments" element={<Navigate to="../organizations/departments" replace />} />,
  <Route key="hr-di-legacy" path="divisions" element={<Navigate to="../organizations/divisions" replace />} />,
  <Route key="hr-su-legacy" path="sections-units" element={<Navigate to="../organizations/sections" replace />} />,
  <Route key="hr-le" path="leave" element={withSuspense(<AdminLeave />, <DataTableRouteFallback titleWidth="w-64" />)} />,
  <Route key="hr-leave-credits" path="leave-credits" element={withSuspense(<AdminLeaveCredits />, <DataTableRouteFallback titleWidth="w-64" />)} />,
  <Route key="hr-ho" path="holiday" element={withSuspense(<AdminHoliday />, <DataTableRouteFallback titleWidth="w-64" />)} />,
  <Route key="hr-ov" path="overtime" element={withSuspense(<AdminOvertime />, <DataTableRouteFallback titleWidth="w-64" />)} />,
  <Route key="hr-ov-auto" path="overtime-auto-approve" element={withSuspense(<AdminOvertimeAutoApprove />, <DataTableRouteFallback titleWidth="w-72" />)} />,
  <Route key="hr-notifications" path="notifications" element={withSuspense(<NotificationsCenter />, <DataTableRouteFallback titleWidth="w-64" />)} />,
  <Route key="hr-ms" path="my-schedule" element={withSuspense(<MySchedule />, <MyScheduleRouteFallback />)} />,
  <Route key="hr-my-dash" path="my-dashboard" element={withSuspense(<EmployeeDashboard />, <DataTableRouteFallback titleWidth="w-64" />)} />,
  <Route key="hr-my-leave" path="my-leave" element={withSuspense(<EmployeeLeave />, <DataTableRouteFallback titleWidth="w-64" />)} />,
  <Route key="hr-my-ot" path="my-overtime" element={withSuspense(<EmployeeOvertime />, <DataTableRouteFallback titleWidth="w-64" />)} />,
  <Route key="hr-my-att" path="my-attendance" element={withSuspense(<EmployeeAttendance />, <DataTableRouteFallback titleWidth="w-72" />)} />,
  <Route key="hr-my-corr" path="my-corrections" element={withSuspense(<EmployeeCorrectionRequests />, <DataTableRouteFallback titleWidth="w-72" />)} />,
  <Route key="hr-my-hol" path="my-holidays" element={withSuspense(<EmployeeHolidaysPage />, <DataTableRouteFallback titleWidth="w-64" />)} />,
  <Route key="hr-sr" path="schedule-requests" element={withSuspense(<ScheduleRequestsPage />, <DataTableRouteFallback titleWidth="w-72" />)} />,
  <Route key="hr-dc-rules" path="daily-computation/rules" element={withSuspense(<AdminPayrollLogisticsPlaceholder />, <DataTableRouteFallback titleWidth="w-64" />)} />,
  <Route key="hr-dc-audit" path="daily-computation/audit" element={withSuspense(<AdminPayrollLogisticsPlaceholder />, <DataTableRouteFallback titleWidth="w-64" />)} />,
  <Route key="hr-dc-pol" path="daily-computation/policy-settings" element={withSuspense(<AdminPolicySettings />, <DataTableRouteFallback titleWidth="w-64" />)} />,
  <Route key="hr-approval-workflow" path="approval-workflow-settings" element={withSuspense(<AdminApprovalWorkflowSettings />, <DataTableRouteFallback titleWidth="w-72" />)} />,
  <Route
    key="hr-dc"
    path="daily-computation"
    element={withSuspense(<AdminDailyComputation />, <DataTableRouteFallback titleWidth="w-72" />)}
  />,
  <Route
    key="hr-govded"
    path="compensation/government-deduction"
    element={withSuspense(<GovernmentDeductionPage />, <DataTableRouteFallback titleWidth="w-72" />)}
  />,
  <Route
    key="hr-pay-cycles"
    path="compensation/pay-cycles"
    element={withSuspense(<AdminPayCycleManagementPage />, <DataTableRouteFallback titleWidth="w-60" />)}
  />,
  <Route key="hr-pay-components" path="compensation/pay-components" element={withSuspense(<AdminPayComponentsPage />, <DataTableRouteFallback titleWidth="w-60" />)} />,
  <Route key="hr-thirteenth-month" path="compensation/13th-month-pay" element={withSuspense(<AdminThirteenthMonthPayPage />, <DataTableRouteFallback titleWidth="w-64" />)} />,
  <Route
    key="hr-refunds"
    path="refunds"
    element={withSuspense(<AdminRefundsPage />, <DataTableRouteFallback titleWidth="w-72" />)}
  />,
  <Route
    key="hr-payroll-accounting"
    path="payroll-accounting"
    element={withSuspense(<AdminPayrollAccountingMappingPage />, <DataTableRouteFallback titleWidth="w-72" />)}
  />,
  <Route
    key="hr-deduction-schedule-settings"
    path="compensation/deduction-schedule-settings"
    element={withSuspense(<AdminDeductionScheduleSettingsPage />, <DataTableRouteFallback titleWidth="w-72" />)}
  />,
  <Route
    key="hr-deductions-loans"
    path="compensation/deductions-loans"
    element={withSuspense(<AdminDeductionsLoansPage />, <DataTableRouteFallback titleWidth="w-72" />)}
  />,
  <Route
    key="hr-generate-payslips"
    path="compensation/generate-payslips"
    element={withSuspense(<AdminGeneratePayslipsPage />, <DataTableRouteFallback titleWidth="w-64" />)}
  />,
  <Route
    key="hr-finalize-payroll"
    path="compensation/finalize-payroll"
    element={withSuspense(<AdminFinalizePayrollPage />, <DataTableRouteFallback titleWidth="w-64" />)}
  />,
  <Route
    key="hr-execom-management"
    path="execom/employees"
    element={withSuspense(<AdminExecomManagementPage />, <DataTableRouteFallback titleWidth="w-64" />)}
  />,
  <Route
    key="hr-execom-finalize-payroll"
    path="execom/payroll/finalize"
    element={withSuspense(<AdminExecomFinalizePayrollPage />, <DataTableRouteFallback titleWidth="w-64" />)}
  />,
  <Route
    key="hr-consultant-finalize-payroll"
    path="consultant/payroll/finalize"
    element={withSuspense(<AdminConsultantFinalizePayrollPage />, <DataTableRouteFallback titleWidth="w-64" />)}
  />,
  <Route
    key="hr-payslips-list"
    path="compensation/payslips"
    element={withSuspense(<TeamPayslipsPage />, <DataTableRouteFallback titleWidth="w-56" />)}
  />,
  <Route key="hr-team-payslips-legacy" path="compensation/team-payslips" element={<LegacyTeamPayslipsRedirect />} />,
  <Route
    key="hr-payslip-view"
    path="compensation/payslips/:payslipId/view"
    element={withSuspense(<AdminPayslipViewPage />, <DataTableRouteFallback titleWidth="w-64" />)}
  />,
  <Route
    key="hr-payslip-preview-view"
    path="compensation/payslips/preview/view"
    element={withSuspense(<AdminPayslipViewPage />, <DataTableRouteFallback titleWidth="w-64" />)}
  />,
  <Route key="hr-employee-compensation" path="compensation/employee-compensation" element={withSuspense(<AdminEmployeeCompensationPage />, <DataTableRouteFallback titleWidth="w-72" />)} />,
  <Route
    key="hr-govcontrib-redirect"
    path="government-contributions"
    element={<Navigate to="../compensation/government-deduction" replace />}
  />,
  <Route key="hr-at" path="attendance" element={withSuspense(<AdminAttendance />, <DataTableRouteFallback titleWidth="w-72" />)} />,
  <Route key="hr-manual-att" path="manual-attendance" element={withSuspense(<ManualAttendance />, <DataTableRouteFallback titleWidth="w-72" />)} />,
  <Route key="hr-employee-logs" path="employee-logs" element={withSuspense(<AdminEmployeeLogs />, <DataTableRouteFallback titleWidth="w-72" />)} />,
  <Route key="hr-geofencing" path="geofencing" element={withSuspense(<AdminGeofencing />, <DataTableRouteFallback titleWidth="w-72" />)} />,
  <Route key="hr-email-notifications" path="email-notifications" element={withSuspense(<AdminEmailNotifications />, <DataTableRouteFallback titleWidth="w-72" />)} />,
  <Route key="hr-att-corr" path="attendance-corrections" element={withSuspense(<AttendanceCorrections />, <DataTableRouteFallback titleWidth="w-72" />)} />,
  <Route key="hr-corr" path="corrections" element={withSuspense(<AttendanceCorrections />, <DataTableRouteFallback titleWidth="w-72" />)} />,
  <Route
    key="hr-eval"
    path="evaluations"
    element={withSuspense(<AdminEvaluation />, <DataTableRouteFallback titleWidth="w-72" />)}
  />,
  <Route key="hr-qr" path="qr" element={withSuspense(<EmployeeMyQr />, <DataTableRouteFallback titleWidth="w-56" />)} />,
  <Route key="hr-re" path="reports" element={withSuspense(<AdminReports />, <DataTableRouteFallback titleWidth="w-72" />)} />,
  <Route
    key="hr-my-loans"
    path="loans-deductions"
    element={withSuspense(<EmployeeLoansDeductionsPage />, <DataTableRouteFallback titleWidth="w-72" />)}
  />,
  <Route key="hr-sc" path="schedules" element={withSuspense(<AdminSchedules />, <DataTableRouteFallback titleWidth="w-64" />)} />,
  <Route
    key="hr-pr"
    path="profile"
    element={withSuspense(<AdminEmployeeProfile />, <ProfileRouteFallback />)}
  />,
  <Route
    key="hr-pr-id"
    path="profile/:employeeId"
    element={withSuspense(<AdminEmployeeProfile />, <ProfileRouteFallback />)}
  />,
]
