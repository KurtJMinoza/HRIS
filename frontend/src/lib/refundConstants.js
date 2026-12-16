/**
 * Shared constants for the Refunds & Adjustments module.
 * Mirrors backend App\Models\RefundRequest constants — keep both in sync.
 */

/** Reasons removed from Create Refund; kept for legacy payslips and detail views. */
export const REFUND_REASONS_HIDDEN_FROM_CREATE = new Set([
  'missing_time_in',
  'missing_time_out',
  'missing_rest_day_pay',
  'incorrect_rest_day_premium',
  'missing_night_differential',
])

/** Options shown in Create Refund / Adjustment — mirrors RefundRequest::reasonOptions(). */
export const REFUND_REASONS = [
  { value: 'salary_refund', category: 'basic_pay', label: 'Salary Refund' },
  { value: 'missing_attendance', category: 'basic_pay', label: 'Missing Attendance' },
  { value: 'incorrect_late_deduction', category: 'basic_pay', label: 'Incorrect Late Deduction' },
  { value: 'incorrect_undertime_deduction', category: 'basic_pay', label: 'Incorrect Undertime Deduction' },
  { value: 'incorrect_leave_pay', category: 'basic_pay', label: 'Incorrect Leave Pay' },
  { value: 'missing_overtime', category: 'overtime', label: 'Missing Overtime' },
  { value: 'incorrect_overtime_pay', category: 'overtime', label: 'Incorrect Overtime Pay' },
  { value: 'missing_holiday_pay', category: 'non_basic_payroll', label: 'Missing Holiday Pay' },
  { value: 'government_contribution_refund', category: 'non_basic_payroll', label: 'Government Contribution Refund' },
  { value: 'sss_refund', category: 'non_basic_payroll', label: 'SSS Contribution Refund' },
  { value: 'pag_ibig_refund', category: 'non_basic_payroll', label: 'Pag-IBIG Contribution Refund' },
  { value: 'philhealth_refund', category: 'non_basic_payroll', label: 'PhilHealth Contribution Refund' },
  { value: 'withholding_tax_refund', category: 'non_basic_payroll', label: 'Withholding Tax Refund' },
  { value: 'maxicare_refund', category: 'non_basic_payroll', label: 'Maxicare / HMO Refund' },
  { value: 'custom_non_basic_payroll_refund', category: 'non_basic_payroll', label: 'Custom Payroll Refund' },
]

// Retired and hidden options remain recognizable in historical payslip lines and refund details.
const HIDDEN_LEGACY_REFUND_REASONS = [
  { value: 'missing_time_in', category: 'attendance', label: 'Missing Time In' },
  { value: 'missing_time_out', category: 'attendance', label: 'Missing Time Out' },
  { value: 'missing_rest_day_pay', category: 'attendance', label: 'Missing Rest-Day Pay' },
  { value: 'incorrect_rest_day_premium', category: 'attendance', label: 'Incorrect Rest-Day Premium' },
  { value: 'missing_night_differential', category: 'attendance', label: 'Missing Night Differential' },
]
const RETIRED_REFUND_REASONS = [
  { value: 'incorrect_holiday_pay', label: 'Incorrect Holiday Pay' },
  { value: 'incorrect_leave_deduction', label: 'Incorrect Leave Deduction' },
  { value: 'schedule_error', label: 'Schedule Error' },
  { value: 'payroll_computation_error', label: 'Payroll Computation Error' },
  { value: 'other', label: 'Other' },
]
const ALL_REFUND_REASONS = [...REFUND_REASONS, ...HIDDEN_LEGACY_REFUND_REASONS, ...RETIRED_REFUND_REASONS]

/** Reasons that reference an existing approved leave request. */
export const LEAVE_REASONS = new Set(['incorrect_leave_pay'])

/** Normalize keyed or list-shaped component maps from the API. */
export function refundComponentRows(components) {
  if (!components) return []
  if (Array.isArray(components)) return components
  return Object.entries(components).map(([key, row]) => ({ key, ...row }))
}

/** Refund reasons that land in the payroll report Basic Pay column — mirrors RefundRequest::BASIC_PAY_REPORT_REASONS. */
export const BASIC_PAY_REPORT_REASONS = new Set([
  'missing_time_in',
  'missing_time_out',
  'missing_attendance',
  'incorrect_late_deduction',
  'incorrect_undertime_deduction',
])

/** These reasons are posted as separate payroll refund lines and never as Basic Pay. */
export const NON_BASIC_PAYROLL_REFUND_REASONS = new Set([
  'missing_holiday_pay',
  'government_contribution_refund',
  'sss_refund',
  'pag_ibig_refund',
  'philhealth_refund',
  'withholding_tax_refund',
  'maxicare_refund',
  'other_non_basic_payroll_refund',
  'custom_non_basic_payroll_refund',
])

/** Attendance refunds shown in the breakdown column — already included in Basic Pay. */
export const ATTENDANCE_REFUND_INCLUDED_IN_BASIC_PAY_REASONS = BASIC_PAY_REPORT_REASONS

export const BASIC_PAY_INCLUDED_REFUND_REASONS = new Set([
  ...ATTENDANCE_REFUND_INCLUDED_IN_BASIC_PAY_REASONS,
  'incorrect_leave_pay',
  'salary_refund',
])

/** Mirrors backend RefundPayrollApplicationService::LINE_MAP display/report routing. */
export const REFUND_COMPONENT_META = {
  regular_pay: { label: 'Basic Pay', payslipLine: 'Attendance Refund', reportColumn: 'Other' },
  ot_pay: { label: 'Overtime', payslipLine: 'Missing OT Recovery', reportColumn: 'OT' },
  nd_pay: { label: 'Night Differential', payslipLine: 'Night Differential Adjustment', reportColumn: 'Night Diff' },
  holiday_premium_pay: { label: 'Holiday Pay', payslipLine: 'Holiday Pay Adjustment', reportColumn: 'Holiday' },
  paid_leave: { label: 'Leave Pay', payslipLine: 'Leave Pay Adjustment', reportColumn: 'Leave' },
  rest_day_worked_pay: { label: 'Rest Day Pay', payslipLine: 'Rest Day Pay Adjustment', reportColumn: 'Holiday' },
  standalone_refund: { label: 'Non-Basic Payroll Refund', payslipLine: 'Payroll Refund', reportColumn: 'Other' },
}

export function regularPayRefundPayslipComponentLabel(reasonSlug = '') {
  const slug = String(reasonSlug || '').trim().toLowerCase()
  if (slug === 'salary_refund') return 'Salary Refund'
  if (BASIC_PAY_REPORT_REASONS.has(slug) && REFUND_REASON_LABELS[slug]) {
    return REFUND_REASON_LABELS[slug]
  }
  if (ATTENDANCE_REFUND_INCLUDED_IN_BASIC_PAY_REASONS.has(slug)) {
    return 'Attendance Refund'
  }
  return 'Payroll Adjustment'
}

export function basicPayAttendanceRefundDisplayLabel(line) {
  const slug = refundReasonSlugFromPayslipLine(line)
  if (slug && REFUND_REASON_LABELS[slug]) {
    return REFUND_REASON_LABELS[slug]
  }
  const label = String(line?.label || line?.name || '').trim()
  const parts = label.split(/\s+[—–-]\s+/)
  if (parts.length > 1) {
    return parts.slice(1).join(' — ').trim()
  }
  return label || 'Payroll Adjustment'
}

export function refundReasonSlugFromPayslipLine(line) {
  const metadata = line?.metadata && typeof line.metadata === 'object' ? line.metadata : {}
  const raw = String(metadata.reason ?? line?.reason ?? '').trim().toLowerCase()
  if (raw && raw !== 'null') return raw

  const label = String(line?.label || line?.name || '').trim()
  const normalizedParts = label.split(/\s+[—–-]\s+/)
  if (normalizedParts.length > 1) {
    const reasonLabel = normalizedParts.slice(1).join(' — ').trim()
    const match = ALL_REFUND_REASONS.find((r) => r.label.toLowerCase() === reasonLabel.toLowerCase())
    if (match) return match.value
  }
  const separator = ' — '
  const idx = label.indexOf(separator)
  if (idx >= 0) {
    const reasonLabel = label.slice(idx + separator.length).trim()
    const match = ALL_REFUND_REASONS.find((r) => r.label.toLowerCase() === reasonLabel.toLowerCase())
    if (match) return match.value
  }

  const direct = ALL_REFUND_REASONS.find((r) => r.label.toLowerCase() === label.toLowerCase())
  return direct?.value ?? ''
}

export function isSalaryRefundLine(line) {
  return refundReasonSlugFromPayslipLine(line) === 'salary_refund'
}

export function isRefundBasicPayComponentLine(line) {
  const source = String(line?.source || line?.category || '').trim().toLowerCase()
  const component = String(line?.component_code || line?.key || '').trim().toLowerCase()
  return source === 'basic_pay'
    || component === 'refund_basic_pay'
    || isIncorrectLeavePayRefundLine(line)
}

export function isIncorrectLeavePayRefundLine(line) {
  const reason = refundReasonSlugFromPayslipLine(line)
  if (reason) return reason === 'incorrect_leave_pay'

  const source = String(line?.source || line?.category || '').trim().toLowerCase()
  const component = String(line?.component_code || line?.key || '').trim().toLowerCase()
  return source === 'paid_leave' || component.includes('refund_leave_pay')
}

/** Payslip display grouping for refund lines included in the Basic Pay amount. */
export function isAttendanceRefundIncludedInBasicPayLine(line) {
  if (!isRefundBasicPayComponentLine(line)) return false
  const reason = refundReasonSlugFromPayslipLine(line)
  if (reason) {
    return BASIC_PAY_INCLUDED_REFUND_REASONS.has(reason)
  }
  return true
}

export function refundComponentPayslipLine(componentKey, reasonLabel = '', reasonSlug = '') {
  const slug = String(reasonSlug || '').trim().toLowerCase()
  const reason = String(reasonLabel || '').trim()
  const base = componentKey === 'regular_pay'
    ? regularPayRefundPayslipComponentLabel(slug || (reason.toLowerCase() === 'other' ? 'other' : ''))
    : (REFUND_COMPONENT_META[componentKey]?.payslipLine || 'Payroll Adjustment')
  if (!reason || reason.toLowerCase() === base.toLowerCase()) return base
  return `${base} — ${reason}`
}

export function refundComponentReportColumn(componentKey, reason = '') {
  const reasonSlug = String(reason || '').trim().toLowerCase()
  if (['incorrect_leave_pay', 'salary_refund'].includes(reasonSlug)) {
    return 'Basic Pay'
  }
  if (reasonSlug === 'missing_holiday_pay') {
    return 'Refund - Missing Holiday Pay'
  }
  if (BASIC_PAY_REPORT_REASONS.has(reasonSlug)) {
    return 'Basic Pay'
  }

  if (componentKey === 'standalone_refund') {
    return ALL_REFUND_REASONS.find((item) => item.value === reasonSlug)?.label || 'Payroll Refund'
  }

  return REFUND_COMPONENT_META[componentKey]?.reportColumn || 'Other'
}

export const REFUND_REASON_LABELS = Object.fromEntries(
  ALL_REFUND_REASONS.map((r) => [r.value, r.label]),
)

/** Reasons that need corrected punch inputs. */
export const PUNCH_REASONS = new Set([
  'missing_time_in',
  'missing_time_out',
  'missing_attendance',
  'incorrect_late_deduction',
  'incorrect_undertime_deduction',
])

/** Reasons that reference an existing approved OT request (module never invents OT). */
export const OVERTIME_REASONS = new Set(['missing_overtime', 'incorrect_overtime_pay'])

/** Reasons that allow a manual corrected amount (engine day values shown for reference). */
export const MANUAL_AMOUNT_REASONS = new Set([
  'incorrect_leave_pay',
])

export const REFUND_STATUSES = {
  draft: { label: 'Draft', tone: 'secondary' },
  submitted: { label: 'Submitted for Review', tone: 'blue' },
  payroll_review: { label: 'Payroll Review', tone: 'violet' },
  approved: { label: 'Approved', tone: 'green' },
  rejected: { label: 'Rejected', tone: 'red' },
  queued_for_payroll: { label: 'Queued for Payroll', tone: 'amber' },
  processed: { label: 'Processed', tone: 'emerald' },
  cancelled: { label: 'Cancelled', tone: 'gray' },
  voided: { label: 'Voided', tone: 'gray' },
}

export const REFUND_DIRECTIONS = {
  underpayment: { label: 'Refund / Recovery', description: 'Employee was underpaid' },
  overpayment: { label: 'Payroll Recovery', description: 'Employee was overpaid' },
  payroll_adjustment: { label: 'Payroll Adjustment', description: 'Neutral correction' },
}

/** Tab → backend status filter token (see RefundController::statusesForFilter). */
export const REFUND_TAB_STATUSES = {
  requests: 'requests',
  pending_approval: 'pending_approval',
  processed: 'processed',
  history: 'history',
}

export function formatPeso(value) {
  const n = Number(value || 0)
  return `₱${n.toLocaleString('en-PH', { minimumFractionDigits: 2, maximumFractionDigits: 2 })}`
}
