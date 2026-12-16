import { Fragment, useMemo } from 'react'
import { companyLogoUrl } from '@/api'
import { displayCompanyAddress, displayCompanyTin } from '@/lib/payslipCompanyDisplay'
import { HIDDEN_PAYSLIP_AMOUNT } from '@/lib/payslipAmountPrivacy'
import {
  basicPayAttendanceRefundDisplayLabel,
  isAttendanceRefundIncludedInBasicPayLine,
  isIncorrectLeavePayRefundLine,
  isSalaryRefundLine,
  isRefundBasicPayComponentLine,
} from '@/lib/refundConstants'
import { cn } from '@/lib/utils'

function peso(v) {
  const n = Number(v)
  if (!Number.isFinite(n)) return '\u20B10.00'
  const sign = n < 0 ? '-' : ''
  return `${sign}\u20B1${Math.abs(n).toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 })}`
}

function attendanceDeduction(v) {
  const amount = Number(v || 0)
  if (!Number.isFinite(amount) || amount <= 0) return peso(0)
  return `-${peso(amount)}`
}

function attendanceDetails(row) {
  const details = String(row?.details || '—')
  const deductionDetails = String(row?.deduction_details || '').trim()
  const deductionAmount = Number(row?.deduction_amount || 0)
  if (row?.key === 'half_day' && deductionDetails && Number.isFinite(deductionAmount) && deductionAmount > 0) {
    return `${deductionDetails} deducted`
  }
  if (deductionDetails && deductionDetails !== details && Number.isFinite(deductionAmount) && deductionAmount > 0) {
    return `${details} (${deductionDetails} deducted)`
  }
  return details
}

/**
 * Units are normalized on the backend (PayslipService::formatUnitsAndAmount).
 * The preview modal displays the backend-provided value to stay identical with PDF.
 *
 * @param {number|null|undefined} _minutesWorked
 * @param {string|null|undefined} unitsFallback
 * @returns {string|null}
 */
function formatUnits(_minutesWorked, unitsFallback) {
  const normalized = String(unitsFallback || '').trim()
  if (normalized) return normalized
  return null
}

function dayUnitsFromPaidLeaveLine(line) {
  const metadata = line?.metadata && typeof line.metadata === 'object' ? line.metadata : {}
  const fromMeta = Number(
    metadata.leave_day_units
    ?? metadata.paid_leave_day_units
    ?? 0,
  )
  if (Number.isFinite(fromMeta) && fromMeta > 0) {
    return fromMeta
  }
  const units = String(line?.units || '').trim()
  const match = units.match(/^(\d+(?:\.\d+)?)\s*days?$/i)
  if (match) {
    return Number(match[1])
  }
  return 0
}

function formatLeaveWithPayDayUnits(lines, summary) {
  let days = (Array.isArray(lines) ? lines : []).reduce(
    (sum, line) => sum + dayUnitsFromPaidLeaveLine(line),
    0,
  )
  if (days <= 0.0001) {
    days = Number(
      summary?.leave_with_pay_day_units
      ?? summary?.regular_fixed_paid_leave_day_units
      ?? summary?.paid_leave_day_units
      ?? 0,
    )
  }
  if (days <= 0.0001) {
    const leaveAmount = Number(summary?.leave_with_pay ?? 0)
    const dailyRate = Number(summary?.daily_rate ?? 0)
    if (leaveAmount > 0 && dailyRate > 0) {
      days = leaveAmount / dailyRate
    }
  }
  if (days <= 0.0001) {
    return null
  }
  const rounded = Math.round(days * 10000) / 10000
  const whole = Math.round(rounded)
  const label = Math.abs(rounded - whole) < 0.00005
    ? String(whole)
    : String(rounded).replace(/(\.\d*?)0+$/, '$1').replace(/\.$/, '')
  const n = Number(label)
  return `${label} ${n === 1 ? 'day' : 'days'}`
}

function isUnworkedHolidayPayLine(line) {
  if (isPayrollAdjustmentRefundLine(line)) return false

  const key = String(line?.key || '').trim().toLowerCase()
  const code = String(line?.component_code || '').trim().toUpperCase()
  const label = String(line?.label || line?.name || '').trim().toLowerCase()
  const isHoliday = key.startsWith('holiday:') || code.includes('HOLIDAY') || label.includes('holiday')
  if (!isHoliday) return false
  if (code.includes('UNWORKED')) return true
  if (line?.metadata?.worked === false) return true
  if (line?.metadata?.worked === true) return false
  return !code.includes('WORKED')
}

function isPayrollAdjustmentRefundLine(line) {
  const metadata = line?.metadata && typeof line.metadata === 'object' ? line.metadata : {}
  if (Number(metadata?.refund_request_id || line?.refund_request_id || 0) > 0) return true
  const key = String(line?.key || '').trim().toLowerCase()
  const component = String(line?.component_code || line?.component || '').trim().toLowerCase()
  return key.startsWith('refund_') || component.startsWith('refund_')
}

function isRefundBasicPayLine(line) {
  return isPayrollAdjustmentRefundLine(line) && isRefundBasicPayComponentLine(line)
}

function isPaidLeaveBreakdownLine(line) {
  if (isPayrollAdjustmentRefundLine(line)) return false
  const key = String(line?.key || '').trim().toLowerCase()
  const category = String(line?.category || '').trim().toLowerCase()
  const isPaidLeave = key === 'daily:paid_leave'
    || key === 'daily:paid_leave_daily_flat'
    || category === 'paid_leave'
    || key.includes('paid_leave')
  if (!isPaidLeave) return false
  return true
}

const REFUND_COMPONENT_LABELS = new Set([
  'attendance refund',
  'missing ot recovery',
  'night differential adjustment',
  'holiday pay adjustment',
  'leave pay adjustment',
  'rest day pay adjustment',
  'payroll adjustment',
  'payroll recovery',
])

/** Payslip display only — normalize refund lines to "Refund" (+ reason when present). */
function refundReasonFromPayslipLine(line) {
  const label = String(line?.label || line?.name || '').trim()
  if (!label) return ''

  const separator = ' — '
  const idx = label.indexOf(separator)
  if (idx >= 0) {
    return label.slice(idx + separator.length).trim()
  }

  if (REFUND_COMPONENT_LABELS.has(label.toLowerCase())) {
    return ''
  }

  return label
}

function refundPayslipLabel(line) {
  const reason = refundReasonFromPayslipLine(line)
  return reason ? `Refund — ${reason}` : 'Refund'
}

function dateValue(value) {
  if (!value) return '—'
  const d = new Date(value)
  if (Number.isNaN(d.getTime())) return String(value)
  return d.toLocaleDateString(undefined, { month: 'short', day: '2-digit', year: 'numeric' })
}

function payCycleRangeNumeric(start, end) {
  const fmt = (value) => {
    if (!value) return null
    const d = new Date(value)
    if (Number.isNaN(d.getTime())) return String(value)
    return `${d.getMonth() + 1}/${d.getDate()}/${d.getFullYear()}`
  }
  const a = fmt(start)
  const b = fmt(end)
  if (!a && !b) return '—'
  if (!a) return b || '—'
  if (!b) return a
  return `${a} - ${b}`
}

function maskId(value) {
  if (value == null || String(value).trim() === '') return 'Not set'
  return String(value)
}

function Field({ label, children, mutedValue = false }) {
  return (
    <div className="min-w-0">
      <p className="text-[13px] font-normal uppercase tracking-[0.1em] text-muted-foreground print:text-[9px]">{label}</p>
      <p
        className={cn(
          'mt-1 leading-[1.5] print:text-[11px]',
          mutedValue
            ? 'text-[15px] font-normal text-muted-foreground'
            : 'text-base font-semibold text-[#0A0A0A]',
        )}
      >
        {children}
      </p>
    </div>
  )
}

const PUBLISHED_PAYSLIP_STATUSES = new Set(['finalized', 'generated', 'emailed', 'sent_finalized', 'viewed'])

function isPublishedPayslipStatus(status) {
  return PUBLISHED_PAYSLIP_STATUSES.has(String(status || '').toLowerCase())
}

/**
 * On-screen payslip layout (finalize preview page, modals, print).
 * @param {{ data: object | null, isPreviewMode?: boolean, hideAmounts?: boolean }} props
 */
export function PayslipHtmlDocument({ data, isPreviewMode = false, hideAmounts = false }) {
  const summary = data?.summary
  const hasPositiveAmount = (line) => Number(line?.amount || 0) > 0
  const displayAmount = (value) => (
    hideAmounts
      ? HIDDEN_PAYSLIP_AMOUNT
      : Number(value || 0).toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 })
  )
  const displayPeso = (value) => (hideAmounts ? HIDDEN_PAYSLIP_AMOUNT : peso(value))
  const displayAttendanceDeduction = (value) => (hideAmounts ? HIDDEN_PAYSLIP_AMOUNT : attendanceDeduction(value))

  const isExecomPayroll = useMemo(() => {
    const moduleValue = String(data?.payroll?.payroll_module || data?.payroll_module || summary?.payroll_module || '').toLowerCase()
    if (moduleValue === 'execom') return true
    if (summary?.execom_badge || summary?.execom_profile_id || summary?.execom_salary_source_used) return true
    return false
  }, [data, summary])

  const isConsultantPayroll = useMemo(() => {
    // "No work, no pay" consultants are paid from real attendance like a regular employee:
    // they keep the regular earnings breakdown, not the flat consultant Basic Pay.
    if (summary?.consultant_no_work_no_pay) return false
    if (summary?.consultant_fixed_payroll) return true
    const statusValue = String(
      summary?.employment_status ||
        data?.employee?.employment_status ||
        '',
    ).toLowerCase().replace(/[-\s]+/g, '_')
    const typeValue = String(
      summary?.employment_type ||
        data?.employee?.employment_type ||
        '',
    ).toLowerCase().replace(/[-\s]+/g, '_')
    if (statusValue === 'consultant' || typeValue === 'consultant') {
      return !(
        summary?.consultant_no_work_no_pay ||
        data?.snapshot?.summary?.consultant_no_work_no_pay
      )
    }
    return false
  }, [data, summary])

  const earnings = useMemo(() => {
    const rows = Array.isArray(summary?.payslip_earning_lines) ? summary.payslip_earning_lines : []
    return rows.filter(hasPositiveAmount)
  }, [summary])

  const dailyComputationEarnings = useMemo(() => {
    const rows = Array.isArray(summary?.daily_computation_earning_lines) ? summary.daily_computation_earning_lines : []
    return rows.filter(hasPositiveAmount)
  }, [summary])

  const displayEarnings = useMemo(() => {
    const uniqueLines = (rows) => {
      const seen = new Set()
      return rows.filter((line) => {
        const key = [
          String(line?.component_code || line?.code || '').trim().toLowerCase(),
          String(line?.pay_component_id || '').trim().toLowerCase(),
          String(line?.metadata?.refund_request_id || line?.refund_request_id || '').trim().toLowerCase(),
          String(line?.label || line?.name || '').trim().toLowerCase(),
          Number(line?.amount || 0).toFixed(2),
        ].join('|')
        if (seen.has(key)) return false
        seen.add(key)
        return true
      })
    }
    if (isExecomPayroll) {
      return { coreEarnings: uniqueLines(earnings), basicPayRefunds: [], leaveWithPayLines: [], otherPayrollAdjustments: [] }
    }
    if (isConsultantPayroll) {
      return { coreEarnings: uniqueLines(earnings), basicPayRefunds: [], leaveWithPayLines: [], otherPayrollAdjustments: [] }
    }
    if (dailyComputationEarnings.length > 0 || earnings.length > 0) {
      const merged = uniqueLines([...dailyComputationEarnings, ...earnings].filter((line) => !isUnworkedHolidayPayLine(line)))
      const basicPayRefunds = []
      const leaveWithPayLines = []
      const otherPayrollAdjustments = []
      const coreEarnings = []
      merged.forEach((line) => {
        if (isRefundBasicPayLine(line)) {
          if (isAttendanceRefundIncludedInBasicPayLine(line)) {
            basicPayRefunds.push(line)
          } else {
            otherPayrollAdjustments.push(line)
          }
          return
        }
        if (isPaidLeaveBreakdownLine(line)) {
          leaveWithPayLines.push(line)
          return
        }
        if (isPayrollAdjustmentRefundLine(line)) {
          otherPayrollAdjustments.push(line)
          return
        }
        coreEarnings.push(line)
      })
      return { coreEarnings, basicPayRefunds, leaveWithPayLines, otherPayrollAdjustments }
    }
    const fallback = []
    const basic = Number(summary?.basic_pay || summary?.basic_pay_this_period || 0)
    const premium = Number(summary?.attendance_premium_pay_this_period || 0)
    if (basic > 0) {
      fallback.push({
        key: isExecomPayroll || isConsultantPayroll ? 'fallback:basic_pay' : 'fallback:regular_pay',
        label: isExecomPayroll || isConsultantPayroll ? 'Basic Pay' : 'Regular pay',
        amount: basic,
      })
    }
    if (!isExecomPayroll && !isConsultantPayroll && premium > 0) {
      fallback.push({ key: 'fallback:attendance_premium', label: 'Attendance premiums (OT/ND/Holiday)', amount: premium })
    }
    return { coreEarnings: fallback, basicPayRefunds: [], leaveWithPayLines: [], otherPayrollAdjustments: [] }
  }, [dailyComputationEarnings, earnings, isConsultantPayroll, isExecomPayroll, summary])

  const attendanceRefundLines = useMemo(
    () => displayEarnings.basicPayRefunds.filter((line) => {
      if (isIncorrectLeavePayRefundLine(line) || isSalaryRefundLine(line)) {
        return false
      }
      return isAttendanceRefundIncludedInBasicPayLine(line)
    }),
    [displayEarnings.basicPayRefunds],
  )

  const attendanceRefundTotal = useMemo(() => {
    const fromSummary = Number(summary?.attendance_refund ?? NaN)
    if (attendanceRefundLines.length > 0) {
      return attendanceRefundLines.reduce(
        (sum, line) => sum + Number(line?.display_amount ?? line?.amount ?? 0),
        0,
      )
    }
    return Number.isFinite(fromSummary) ? Math.max(0, fromSummary) : 0
  }, [attendanceRefundLines, summary?.attendance_refund])

  const salaryRefundTotal = useMemo(
    () => displayEarnings.basicPayRefunds.reduce(
      (sum, line) => sum + (isSalaryRefundLine(line) ? Number(line?.display_amount ?? line?.amount ?? 0) : 0),
      0,
    ),
    [displayEarnings.basicPayRefunds],
  )

  const incorrectLeavePayRefundTotal = useMemo(
    () => displayEarnings.basicPayRefunds.reduce(
      (sum, line) => sum + (isIncorrectLeavePayRefundLine(line) ? Number(line?.display_amount ?? line?.amount ?? 0) : 0),
      0,
    ),
    [displayEarnings.basicPayRefunds],
  )

  const leaveWithPayTotal = useMemo(() => {
    const fromSummary = Number(summary?.leave_with_pay ?? NaN)
    if (Number.isFinite(fromSummary) && fromSummary > 0) {
      return fromSummary
    }
    return (displayEarnings.leaveWithPayLines || []).reduce(
      (sum, line) => sum + Number(line?.display_amount ?? line?.amount ?? 0),
      0,
    )
  }, [displayEarnings.leaveWithPayLines, summary?.leave_with_pay])

  const leaveWithPayUnits = useMemo(
    () => formatLeaveWithPayDayUnits(displayEarnings.leaveWithPayLines, summary),
    [displayEarnings.leaveWithPayLines, summary],
  )

  const basicPayIncludedAdjustments = attendanceRefundTotal + salaryRefundTotal + incorrectLeavePayRefundTotal + leaveWithPayTotal

  const flatDisplayEarnings = useMemo(
    () => [
      ...displayEarnings.coreEarnings,
      ...displayEarnings.basicPayRefunds,
      ...displayEarnings.otherPayrollAdjustments,
    ],
    [displayEarnings],
  )

  const allDeductions = useMemo(() => {
    const gov = Array.isArray(summary?.payslip_deduction_lines) ? summary.payslip_deduction_lines : []
    const custom = Array.isArray(summary?.payslip_custom_deduction_lines) ? summary.payslip_custom_deduction_lines : []
    const merged = [...gov, ...custom]
    const seen = new Set()
    return merged.filter((line) => {
      const key = String(line?.key || line?.label || '').trim().toLowerCase()
      if (!key) return true
      if (seen.has(key)) return false
      seen.add(key)
      return true
    })
  }, [summary])

  const displayedGrossPay = useMemo(() => {
    if (isConsultantPayroll || isExecomPayroll) {
      const visible = flatDisplayEarnings.reduce(
        (sum, line) => {
          const amount = line?.display_amount !== undefined && line?.display_amount !== null
            ? line.display_amount
            : line?.amount
          return sum + Number(amount || 0)
        },
        0,
      )
      if (visible > 0) {
        return visible
      }
    }
    if (summary?.display_gross_pay !== undefined && summary?.display_gross_pay !== null) {
      return Number(summary.display_gross_pay)
    }

    return Number(data?.amounts?.gross_pay ?? 0)
  }, [data?.amounts?.gross_pay, flatDisplayEarnings, isConsultantPayroll, isExecomPayroll, summary])

  const displayedNetPay = useMemo(() => {
    const deductionTotal = allDeductions.reduce(
      (sum, line) => sum + Number(line?.amount || 0),
      0,
    )
    if (isConsultantPayroll || isExecomPayroll) {
      return Math.round((displayedGrossPay - deductionTotal) * 100) / 100
    }
    if (summary?.display_net_pay !== undefined && summary?.display_net_pay !== null) {
      return Number(summary.display_net_pay)
    }

    return Number(data?.amounts?.net_pay ?? 0)
  }, [allDeductions, data?.amounts?.net_pay, displayedGrossPay, isConsultantPayroll, isExecomPayroll, summary])

  const attendanceBreakdown = summary?.attendance_pay_breakdown && typeof summary.attendance_pay_breakdown === 'object'
    ? summary.attendance_pay_breakdown
    : null
  const attendanceRows = Array.isArray(attendanceBreakdown?.rows) ? attendanceBreakdown.rows : []

  const payrollStatusRaw = String(data?.payroll?.status || '').toLowerCase()
  const netPay = displayedNetPay
  const isSentFinalizedLike = payrollStatusRaw === 'sent_finalized' || payrollStatusRaw === 'emailed'

  const statusLabel = useMemo(() => {
    if (!data) return '—'
    if (isPreviewMode) {
      if (isSentFinalizedLike) return 'Sent finalized'
      if (payrollStatusRaw && isPublishedPayslipStatus(payrollStatusRaw)) return 'Finalized'
      if (!payrollStatusRaw) return 'Draft / Preview'
      return 'Draft / Preview'
    }
    if (payrollStatusRaw === 'viewed') return 'Viewed'
    if (isSentFinalizedLike) return 'Sent finalized'
    if (isPublishedPayslipStatus(payrollStatusRaw)) return 'Finalized'
    return 'Draft'
  }, [data, isPreviewMode, isSentFinalizedLike, payrollStatusRaw])

  const companyLogoSrc = isExecomPayroll ? null : companyLogoUrl(data?.company ?? null)
  const companyDisplayName = isExecomPayroll ? 'Execom' : (data?.company?.name || 'Company')

  const generatedFooter = useMemo(
    () =>
      new Date().toLocaleString(undefined, {
        month: 'short',
        day: '2-digit',
        year: 'numeric',
        hour: 'numeric',
        minute: '2-digit',
      }),
    [],
  )

  if (!data) return null

  return (
    <article
      data-payslip-document
      className="overflow-hidden rounded-2xl border border-slate-200/90 bg-white text-[#0A0A0A] shadow-sm print:rounded-none print:border print:shadow-none"
    >
      <header
        data-payslip-doc-header
        className="border-b border-slate-100 bg-white px-6 py-5 @md:px-10 @md:py-6"
      >
        <div className="flex flex-col gap-4 lg:flex-row lg:items-start lg:justify-between lg:gap-6">
          <div className="flex min-w-0 flex-1 items-start gap-3 @md:gap-4">
            {companyLogoSrc ? (
              <div className="size-22 shrink-0 overflow-hidden rounded-full p-0 [&>img]:m-0 [&>img]:block [&>img]:p-0 print:size-14">
                <img src={companyLogoSrc} alt="" className="h-full w-full max-h-full max-w-full object-contain object-center" />
              </div>
            ) : null}
            <div className="min-w-0 flex-1 space-y-1">
              <h1 className="text-[1.65rem] font-bold leading-[1.15] tracking-tight text-[#0A0A0A] print:text-xl @md:text-[1.75rem] @2xl:text-[2rem]">
                {companyDisplayName}
              </h1>
              {!isExecomPayroll ? (
                <>
                  <div className="leading-snug text-[#0A0A0A]">
                    <span className="text-[13px] font-normal uppercase tracking-wide text-muted-foreground">Company address</span>
                    <span className="mt-0.5 block text-sm font-normal text-[#0A0A0A]/85 print:text-[10px]">
                      {displayCompanyAddress(data?.company?.address)}
                    </span>
                  </div>
                  <p className="leading-snug text-[#0A0A0A]">
                    <span className="text-[13px] font-normal uppercase tracking-wide text-muted-foreground">Company TIN </span>
                    <span className="text-sm font-medium tabular-nums text-[#0A0A0A] print:text-[10px]">{displayCompanyTin(data?.company?.tin)}</span>
                  </p>
                </>
              ) : null}
            </div>
          </div>

          <div className="flex w-full shrink-0 flex-col items-start gap-3 lg:w-auto lg:items-end">
            <div className="flex flex-wrap items-center justify-end gap-2">
              {isExecomPayroll ? (
                <span className="inline-flex items-center rounded-full border border-violet-200/80 bg-violet-50 px-3 py-1.5 text-[11px] font-bold uppercase tracking-[0.18em] text-violet-950 print:border-violet-200 print:bg-violet-50">
                  EXECOM
                </span>
              ) : null}
              <span className="inline-flex items-center rounded-full border border-sky-200/80 bg-sky-50 px-3 py-1.5 text-[11px] font-bold uppercase tracking-[0.22em] text-sky-950 print:border-sky-200 print:bg-sky-50">
                Official payslip
              </span>
            </div>
          </div>
        </div>
      </header>

      <div className="payslip-content space-y-5 px-6 pt-6 pb-8 @md:px-10 @md:pb-10">
        <section data-payslip-meta-bar className="rounded-xl border border-slate-200/80 bg-white px-4 py-3">
          <div className="grid grid-cols-1 gap-3 text-sm sm:grid-cols-2 lg:grid-cols-6">
            <div>
              <p className="text-[11px] font-semibold uppercase tracking-[0.1em] text-muted-foreground">Pay cycle</p>
              <p className="mt-1 font-semibold tabular-nums text-[#0A0A0A]">
                {payCycleRangeNumeric(data?.payroll?.pay_period_start, data?.payroll?.pay_period_end)}
              </p>
            </div>
            <div>
              <p className="text-[11px] font-semibold uppercase tracking-[0.1em] text-muted-foreground">Pay date</p>
              <p className="mt-1 font-semibold text-[#0A0A0A]">{dateValue(data?.payroll?.pay_date)}</p>
            </div>
            <div>
              <p className="text-[11px] font-semibold uppercase tracking-[0.1em] text-muted-foreground">Status</p>
              <p className="mt-1 font-semibold text-[#0A0A0A]">{statusLabel}</p>
            </div>
            <div>
              <p className="text-[11px] font-semibold uppercase tracking-[0.1em] text-muted-foreground">Daily Rate</p>
              <p className="mt-1 font-semibold tabular-nums text-[#0A0A0A]">{displayPeso(data?.payroll?.daily_rate || data?.summary?.daily_rate || 0)}</p>
            </div>
            <div>
              <p className="text-[11px] font-semibold uppercase tracking-[0.1em] text-muted-foreground">Monthly Basic Salary</p>
              <p className="mt-1 font-semibold tabular-nums text-[#0A0A0A]">{displayPeso(data?.summary?.monthly_basic_salary || 0)}</p>
            </div>
            <div>
              <p className="text-[11px] font-semibold uppercase tracking-[0.1em] text-muted-foreground">Semi-Monthly Basic Salary</p>
              <p className="mt-1 font-semibold tabular-nums text-[#0A0A0A]">{displayPeso(data?.summary?.semi_monthly_basic_salary || 0)}</p>
            </div>
          </div>
        </section>

        <section data-payslip-section className="rounded-xl border border-slate-200/80 bg-white p-5 shadow-sm">
          <h2 className="mb-4 border-l-[3px] border-l-emerald-600 pl-3 text-lg font-bold uppercase tracking-[0.08em] text-[#0A0A0A]">
            Employee Information
          </h2>
          <div data-payslip-employee-headline className="mb-4">
            <p className="text-[1.05rem] font-bold text-[#0A0A0A]">{data?.employee?.name || '—'}</p>
            <p className="text-[13px] text-[#0A0A0A]/70">{data?.employee?.position?.trim() || '—'}</p>
          </div>
          <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
            <div className="grid grid-cols-1 gap-4">
              <Field label="Employee ID">{data?.employee?.employee_code || '—'}</Field>
              <Field label="Department">{data?.employee?.department || '—'}</Field>
              <Field label="Employment Status">{maskId(data?.employee?.employment_status_label)}</Field>
              <Field label="Employment Type">{maskId(data?.employee?.employment_type_label)}</Field>
            </div>
            <div className="grid grid-cols-2 gap-4">
              <Field label="TIN" mutedValue>
                {maskId(data?.employee?.tin_number)}
              </Field>
              <Field label="SSS" mutedValue>
                {maskId(data?.employee?.sss_number)}
              </Field>
              <Field label="PhilHealth" mutedValue>
                {maskId(data?.employee?.philhealth_number)}
              </Field>
              <Field label="Pag-IBIG" mutedValue>
                {maskId(data?.employee?.pagibig_number)}
              </Field>
            </div>
          </div>
        </section>

        <section data-payslip-tables-grid className="grid grid-cols-1 gap-6 lg:grid-cols-2 lg:gap-8">
          <div className="overflow-hidden rounded-xl border border-slate-200/80 bg-white shadow-sm">
            <div
              data-payslip-table-header
              className="border-b border-slate-100 bg-white px-4 py-3.5 pl-5 border-l-4 border-l-emerald-600"
            >
              <h3 className="text-[1.1rem] font-bold uppercase tracking-[0.06em] text-emerald-950">Earnings</h3>
            </div>
            <div className="px-1 pb-2 pt-0">
              <table data-payslip-lines-table className="w-full text-[14px] leading-[1.45] text-[#0A0A0A]/90">
                <thead>
                  <tr className="border-0 bg-white">
                    <th className="py-2.5 pl-3 pr-2 text-left text-[12px] font-semibold uppercase tracking-[0.12em] text-[#0A0A0A]/55">Description</th>
                    <th className="px-2 py-2.5 text-center text-[12px] font-semibold uppercase tracking-[0.12em] text-[#0A0A0A]/55">Units</th>
                    <th className="py-2.5 pl-2 pr-3 text-right text-[12px] font-semibold uppercase tracking-[0.12em] text-[#0A0A0A]/55 w-32">
                      Amount (PHP)
                    </th>
                  </tr>
                </thead>
                <tbody>
                  {displayEarnings.coreEarnings.map((line, idx) => {
                    const isThirteenthMonth = String(line?.component_code || '').trim().toUpperCase() === '13TH_MONTH_PAY'
                    const basisType = String(line?.metadata?.basis_type || '').trim().toLowerCase()
                    const lineKey = String(line?.key || '').trim().toLowerCase()
                    const lineLabel = String(line?.label || '').trim().toLowerCase()
                    const isRegularPayLine = lineKey === 'daily:regular_pay'
                      || lineKey === 'fallback:regular_pay'
                      || lineLabel === 'regular pay'
                    const earningLabel = isThirteenthMonth
                      ? `13th Month Pay (${basisType === 'gross' ? 'Gross Pay' : 'Basic Pay'} Method)`
                      : (isRegularPayLine && basicPayIncludedAdjustments > 0.0001
                        ? 'Basic Pay'
                        : (line?.label || 'Daily computation'))
                    const lineAmountBase = (() => {
                      if (line?.display_amount != null && line?.display_amount !== '') {
                        return Number(line.display_amount)
                      }
                      return Number(line?.amount || 0)
                    })()
                    return (
                      <Fragment key={`dc-${idx}`}>
                        <tr className="border-b border-slate-100/90 transition-colors last:border-b-0 bg-white hover:bg-white">
                          <td className="py-2.5 pl-3 pr-2 font-normal text-[#0A0A0A]/88">
                            {earningLabel}
                          </td>
                          <td className="px-2 py-2.5 text-center text-[13px] font-medium tabular-nums text-[#0A0A0A]/70">
                            {formatUnits(line?.minutes_worked, line?.units) || '-'}
                          </td>
                          <td className="py-2.5 pl-2 pr-3 text-right text-[14px] font-semibold tabular-nums text-[#0A0A0A]">
                            {displayAmount(lineAmountBase)}
                          </td>
                        </tr>
                        {isRegularPayLine && !isConsultantPayroll && attendanceBreakdown?.available ? (
                          <>
                            <tr className="bg-slate-50/45">
                              <td className="py-1.5 pl-6 pr-2 text-[13px] text-[#0A0A0A]/70">Scheduled regular days</td>
                              <td className="px-2 py-1.5 text-center text-[12px] tabular-nums text-[#0A0A0A]/60">
                                {Number(attendanceBreakdown?.scheduled_days_count || 0)} {Number(attendanceBreakdown?.scheduled_days_count || 0) === 1 ? 'day' : 'days'}
                              </td>
                              <td className="py-1.5 pl-2 pr-3 text-right text-[13px] tabular-nums text-[#0A0A0A]/60">—</td>
                            </tr>
                            {attendanceRows.filter((row) => row?.key !== 'scheduled_regular_days').map((row, rowIdx) => (
                              <tr key={`attendance-detail-${row?.key || rowIdx}`} className="bg-slate-50/45">
                                <td className="py-1.5 pl-6 pr-2 text-[13px] text-[#0A0A0A]/70">{row?.label || 'Attendance adjustment'}</td>
                                <td className="px-2 py-1.5 text-center text-[12px] tabular-nums text-[#0A0A0A]/60">{attendanceDetails(row)}</td>
                                <td className="py-1.5 pl-2 pr-3 text-right text-[13px] tabular-nums text-[#0A0A0A]/70">{displayAttendanceDeduction(row?.deduction_amount ?? row?.amount)}</td>
                              </tr>
                            ))}
                            <tr className="border-b border-emerald-100 bg-slate-50/45">
                              <td className="py-1.5 pl-6 pr-2 text-[13px] font-semibold text-[#0A0A0A]/75">Total attendance reductions</td>
                              <td className="px-2 py-1.5 text-center text-[12px] text-[#0A0A0A]/60">—</td>
                              <td className="py-1.5 pl-2 pr-3 text-right text-[13px] font-semibold tabular-nums text-[#0A0A0A]/75">
                                {displayAttendanceDeduction(attendanceBreakdown?.total_deduction)}
                              </td>
                            </tr>
                            {attendanceBreakdown?.regular_pay_after_reductions != null ? (
                              <tr className="border-b border-emerald-100 bg-emerald-50/45">
                                <td className="py-1.5 pl-6 pr-2 text-[13px] font-semibold text-[#0A0A0A]/80">Regular pay after reductions</td>
                                <td className="px-2 py-1.5 text-center text-[12px] text-[#0A0A0A]/60">-</td>
                                <td className="py-1.5 pl-2 pr-3 text-right text-[13px] font-semibold tabular-nums text-[#0A0A0A]">
                                  {displayAmount(attendanceBreakdown.regular_pay_after_reductions)}
                                </td>
                              </tr>
                            ) : null}
                            {attendanceBreakdown?.note ? (
                              <tr className="border-b border-slate-100 bg-slate-50/35">
                                <td colSpan={3} className="px-6 py-1.5 text-[11px] leading-relaxed text-[#0A0A0A]/55">{attendanceBreakdown.note}</td>
                              </tr>
                            ) : null}
                          </>
                        ) : null}
                        {isRegularPayLine && basicPayIncludedAdjustments > 0.0001 ? (
                          <>
                            {attendanceRefundLines.length > 0 ? (
                              <>
                                {attendanceRefundLines.map((line, refundIdx) => {
                                  const lineAmount = Number(line?.display_amount ?? line?.amount ?? 0)
                                  if (lineAmount <= 0.0001) return null
                                  const lineKey = [
                                    line?.component_code,
                                    line?.metadata?.refund_request_id,
                                    refundIdx,
                                  ].filter(Boolean).join('-')
                                  return (
                                    <tr key={`attendance-refund-${lineKey}`} className="bg-slate-50/45">
                                      <td className="py-1.5 pl-6 pr-2 text-[13px] text-[#0A0A0A]/70">
                                        {basicPayAttendanceRefundDisplayLabel(line)}
                                      </td>
                                      <td className="px-2 py-1.5 text-center text-[12px] tabular-nums text-[#0A0A0A]/60">—</td>
                                      <td className="py-1.5 pl-2 pr-3 text-right text-[13px] font-semibold tabular-nums text-[#0A0A0A]">
                                        {displayAmount(lineAmount)}
                                      </td>
                                    </tr>
                                  )
                                })}
                                <tr className="border-b border-slate-100 bg-slate-50/35">
                                  <td colSpan={3} className="px-8 py-1 text-[11px] leading-relaxed text-[#0A0A0A]/55">
                                    Included in Basic Pay
                                  </td>
                                </tr>
                              </>
                            ) : attendanceRefundTotal > 0.0001 ? (
                              <>
                                <tr className="bg-slate-50/45">
                                  <td className="py-1.5 pl-6 pr-2 text-[13px] text-[#0A0A0A]/70">Attendance Refund</td>
                                  <td className="px-2 py-1.5 text-center text-[12px] tabular-nums text-[#0A0A0A]/60">—</td>
                                  <td className="py-1.5 pl-2 pr-3 text-right text-[13px] font-semibold tabular-nums text-[#0A0A0A]">
                                    {displayAmount(attendanceRefundTotal)}
                                  </td>
                                </tr>
                                <tr className="border-b border-slate-100 bg-slate-50/35">
                                  <td colSpan={3} className="px-8 py-1 text-[11px] leading-relaxed text-[#0A0A0A]/55">
                                    Included in Basic Pay
                                  </td>
                                </tr>
                              </>
                            ) : null}
                            {salaryRefundTotal > 0.0001 ? (
                              <>
                                <tr className="bg-slate-50/45">
                                  <td className="py-1.5 pl-6 pr-2 text-[13px] text-[#0A0A0A]/70">Salary Refund</td>
                                  <td className="px-2 py-1.5 text-center text-[12px] tabular-nums text-[#0A0A0A]/60">—</td>
                                  <td className="py-1.5 pl-2 pr-3 text-right text-[13px] font-semibold tabular-nums text-[#0A0A0A]">
                                    {displayAmount(salaryRefundTotal)}
                                  </td>
                                </tr>
                                <tr className="border-b border-slate-100 bg-slate-50/35">
                                  <td colSpan={3} className="px-8 py-1 text-[11px] leading-relaxed text-[#0A0A0A]/55">
                                    Included in Basic Pay
                                  </td>
                                </tr>
                              </>
                            ) : null}
                            {incorrectLeavePayRefundTotal > 0.0001 ? (
                              <>
                                <tr className="bg-slate-50/45">
                                  <td className="py-1.5 pl-6 pr-2 text-[13px] text-[#0A0A0A]/70">Incorrect Leave Pay</td>
                                  <td className="px-2 py-1.5 text-center text-[12px] tabular-nums text-[#0A0A0A]/60">—</td>
                                  <td className="py-1.5 pl-2 pr-3 text-right text-[13px] font-semibold tabular-nums text-[#0A0A0A]">
                                    {displayAmount(incorrectLeavePayRefundTotal)}
                                  </td>
                                </tr>
                                <tr className="border-b border-slate-100 bg-slate-50/35">
                                  <td colSpan={3} className="px-8 py-1 text-[11px] leading-relaxed text-[#0A0A0A]/55">
                                    Included in Basic Pay
                                  </td>
                                </tr>
                              </>
                            ) : null}
                            {leaveWithPayTotal > 0.0001 ? (
                              <>
                                <tr className="bg-slate-50/45">
                                  <td className="py-1.5 pl-6 pr-2 text-[13px] text-[#0A0A0A]/70">Leave With Pay</td>
                                  <td className="px-2 py-1.5 text-center text-[12px] tabular-nums text-[#0A0A0A]/60">
                                    {leaveWithPayUnits || '-'}
                                  </td>
                                  <td className="py-1.5 pl-2 pr-3 text-right text-[13px] font-semibold tabular-nums text-[#0A0A0A]">
                                    {displayAmount(leaveWithPayTotal)}
                                  </td>
                                </tr>
                                <tr className="border-b border-slate-100 bg-slate-50/35">
                                  <td colSpan={3} className="px-8 py-1 text-[11px] leading-relaxed text-[#0A0A0A]/55">
                                    Included in Basic Pay
                                  </td>
                                </tr>
                              </>
                            ) : null}
                          </>
                        ) : null}
                      </Fragment>
                    )
                  })}
                  {displayEarnings.otherPayrollAdjustments.length > 0 ? (
                    <>
                      <tr className="border-b border-slate-100 bg-slate-50/60">
                        <td colSpan={3} className="py-2 pl-3 pr-2 text-[12px] font-semibold uppercase tracking-[0.08em] text-[#0A0A0A]/55">
                          Refunds
                        </td>
                      </tr>
                      {displayEarnings.otherPayrollAdjustments.map((line, idx) => (
                        <tr key={`payroll-adjustment-${idx}`} className="border-b border-slate-100/90 bg-white">
                          <td className="py-2.5 pl-6 pr-2 font-normal text-[#0A0A0A]/88">
                            {refundPayslipLabel(line)}
                          </td>
                          <td className="px-2 py-2.5 text-center text-[13px] font-medium tabular-nums text-[#0A0A0A]/70">—</td>
                          <td className="py-2.5 pl-2 pr-3 text-right text-[14px] font-semibold tabular-nums text-[#0A0A0A]">
                            {displayAmount(line?.amount || 0)}
                          </td>
                        </tr>
                      ))}
                    </>
                  ) : null}
                  <tr className="border-t border-emerald-100 bg-white text-[#0A0A0A]">
                    <td className="py-3 pl-3 pr-2 text-[15px] font-bold">Total Gross Earnings</td>
                    <td className="px-2 py-3 text-center text-[13px] font-bold text-[#0A0A0A]/70" />
                    <td className="py-3 pl-2 pr-3 text-right text-[15px] font-bold tabular-nums">
                      {displayAmount(displayedGrossPay)}
                    </td>
                  </tr>
                </tbody>
              </table>
            </div>
          </div>

          <div className="overflow-hidden rounded-xl border border-slate-200/80 bg-white shadow-sm">
            <div
              data-payslip-table-header
              className="border-b border-slate-100 bg-white px-4 py-3.5 pl-5 border-l-4 border-l-red-600"
            >
              <h3 className="text-[1.1rem] font-bold uppercase tracking-[0.06em] text-red-950">Deductions</h3>
            </div>
            <div className="px-1 pb-2 pt-0">
              <table data-payslip-deductions-table className="w-full text-[14px] leading-[1.45] text-[#0A0A0A]/90">
                <thead>
                  <tr className="border-0 bg-white">
                    <th className="w-[72%] py-2.5 pl-3 pr-2 text-left text-[12px] font-semibold uppercase tracking-[0.12em] text-[#0A0A0A]/55">
                      Description
                    </th>
                    <th className="w-[28%] py-2.5 pl-2 pr-3 text-right text-[12px] font-semibold uppercase tracking-[0.12em] text-[#0A0A0A]/55">
                      Amount (PHP)
                    </th>
                  </tr>
                </thead>
                <tbody>
                  {allDeductions.map((line, idx) => (
                    <tr
                      key={`d-${idx}`}
                      className="border-b border-slate-100/90 transition-colors last:border-b-0 bg-white hover:bg-white"
                    >
                      <td className="py-2.5 pl-3 pr-2 font-normal text-[#0A0A0A]/88">{line?.label || 'Deduction'}</td>
                      <td className="py-2.5 pl-2 pr-3 text-right text-[14px] font-medium tabular-nums text-[#0A0A0A]">
                        {displayAmount(line?.amount)}
                      </td>
                    </tr>
                  ))}
                  <tr className="border-t border-red-100 bg-white text-[#0A0A0A]">
                    <td className="py-3 pl-3 pr-2 text-[15px] font-bold">Total Deductions</td>
                    <td className="py-3 pl-2 pr-3 text-right text-[15px] font-bold tabular-nums">
                      {displayAmount(data?.amounts?.total_deductions)}
                    </td>
                  </tr>
                </tbody>
              </table>
            </div>
          </div>
        </section>

        <section className="flex justify-center">
          <div
            data-payslip-net-hero
            className="flex w-full flex-col items-center justify-center overflow-hidden rounded-2xl bg-[#0A0A0A] px-6 py-7 text-center text-primary-foreground shadow-lg ring-1 ring-white/10 print:rounded-lg print:shadow-none"
          >
            <p className="text-[11px] font-medium uppercase tracking-[0.32em] text-white/65">Net Take-Home Pay</p>
            <p className="mt-2 text-4xl font-bold tabular-nums leading-none tracking-tight text-white print:text-3xl @md:text-5xl">
              {displayPeso(displayedNetPay)}
            </p>
            <p className="mt-4 text-[14px] font-normal leading-snug text-white/60">
              For the period {payCycleRangeNumeric(data?.payroll?.pay_period_start, data?.payroll?.pay_period_end)}
            </p>
            {!hideAmounts && netPay < 0 ? (
              <p className="mt-2 text-[12px] font-semibold text-red-100">Negative Net Pay</p>
            ) : !hideAmounts && netPay === 0 ? (
              <p className="mt-2 text-[12px] font-normal text-white/50">Zero net pay</p>
            ) : null}
          </div>
        </section>

        <p data-payslip-footer className="text-center text-[12px] text-muted-foreground print:text-[8px]">
          This is a system-generated document. Generated {generatedFooter}.
        </p>
      </div>
    </article>
  )
}

export default PayslipHtmlDocument
