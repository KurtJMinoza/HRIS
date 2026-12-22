import { createElement, useCallback, useEffect, useMemo, useRef, useState } from 'react'
import { motion as Motion } from 'framer-motion'
import { useLocation, useSearchParams } from 'react-router-dom'
import { exportRowsToXlsx } from '@/lib/excelExport'
import { corrFileDialogContentProps, resetRadixModalLock } from '@/lib/radixModalLock'
import {
  Loader2,
  RefreshCw,
  Plus,
  CheckCircle2,
  XCircle,
  Download,
  ArrowUpDown,
  ArrowUp,
  ArrowDown,
  Search,
  HelpCircle,
  Clock,
  ArrowRight,
  ChevronDown,
  ChevronRight,
  Inbox,
  Sparkles,
  FileText,
  Send,
  LogIn,
  LogOut,
  FileSpreadsheet,
  LayoutList,
  CalendarDays,
  Printer,
  Trash2,
  Info,
  MessageSquareText,
  UsersRound,
} from 'lucide-react'
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card'
import { Button } from '@/components/ui/button'
import { useToast } from '@/components/ui/use-toast'
import { Badge } from '@/components/ui/badge'
import { Input } from '@/components/ui/input'
import { Label } from '@/components/ui/label'
import { Textarea } from '@/components/ui/textarea'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select'
import { Checkbox } from '@/components/ui/checkbox'
import { cn } from '@/lib/utils'
import { AnimatedSection } from '@/components/ui/AnimatedSection'
import { AdminDataTableActions } from '@/components/admin/AdminDataTableActions'
import { useAuth } from '@/contexts/AuthContext'
import { useHrBasePath } from '@/contexts/useHrBasePath'
import { hrPanelPath } from '@/lib/hrRoutes'
import { sanitizeApprovalDisplayText } from '@/lib/approvalText'
import {
  Dialog,
  DialogContent,
  DialogDescription,
  DialogFooter,
  DialogHeader,
  DialogTitle,
} from '@/components/ui/dialog'
import { Popover, PopoverContent, PopoverTrigger } from '@/components/ui/popover'
import {
  Table,
  TableBody,
  TableCell,
  TableHead,
  TableHeader,
  TableRow,
} from '@/components/ui/table'
import {
  DropdownMenu,
  DropdownMenuContent,
  DropdownMenuItem,
  DropdownMenuSeparator,
  DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu'
import {
  getAdminPresenceFilings,
  getAdminPresenceFilingCounts,
  getAdminPresenceFilingDetail,
  getAdminPresenceFilingAttendanceDetail,
  getMyPresenceFilings,
  getMyPresenceFilingDetail,
  getMyPresenceFilingAttendanceDetail,
  getEmployees,
  approvePresenceFiling,
  bulkApprovePresenceFilings,
  bulkApprovePresenceFilingsPreview,
  getPresenceFilingBulkProgress,
  rejectPresenceFiling,
  submitAdminPresenceFiling,
  submitPresenceFiling,
  addPresenceFilingHrNote,
  deleteAdminPresenceFiling,
  deleteMyPresenceFiling,
  profileImageUrl,
} from '@/api'
import {
  issueLabel,
  remarksUserText,
  reviewStatusSortValue,
  formatTimeOnly,
  reviewStatusLabel,
} from '@/lib/presenceFilingTable'
import { EMPTY_PLACEHOLDER } from '@/lib/formatEmpty'
import { formatClockTimeDisplay, formatTimeInputHint, toHhMm } from '@/lib/timeFormat'
import {
  EmployeeAvatarNameRoleCell,
  ReviewStatusTableBadge,
  RemarksPreviewCell,
  CorrectionReasonPreviewCell,
  IssueTypeCell,
  TimeCell,
  getInitials,
} from '@/components/presenceFiling/CorrectionTableCells'
import PresenceFilingReasonFields from '@/components/presenceFiling/PresenceFilingReasonFields'
import {
  MAX_PRESENCE_FILING_FILE_BYTES,
  MAX_PRESENCE_FILING_SUPPORTING_FILES,
  CORR_FILE_MODAL_SCROLL_CLASS,
  CORR_FILE_MODAL_SHELL_CLASS,
} from '@/components/presenceFiling/PresenceFilingSupportingDocumentsField'
import CorrectionRequestMobileCard from '@/components/presenceFiling/CorrectionRequestMobileCard'
import ApproverAvatarNameCell, { approverFromRequestRow } from '@/components/approvals/ApproverAvatarNameCell'
import { Avatar, AvatarFallback, AvatarImage } from '@/components/ui/avatar'
import { formatDayName } from '@/components/attendance/attendanceRecordUtils'
import { BulkApprovalSummaryDialog } from '@/components/admin/BulkApprovalSummaryDialog'
import { BulkApproveToolbar } from '@/components/admin/BulkApproveToolbar'
import { BulkApproveConfirmDialog } from '@/components/admin/BulkApproveConfirmDialog'
import { useBulkApprovalSelection } from '@/hooks/useBulkApprovalSelection'
import { HR_PENDING_APPROVALS_CHANGED, notifyPendingApprovalsChanged } from '@/lib/hrPendingApprovalsEvents'
import { ApprovalQueueTabBadge } from '@/components/admin/ApprovalQueueTabBadge'
import { clearRequestReviewSearchParams, parseReviewRequestId } from '@/lib/leaveReviewDeepLink'

const APPROVAL_INFO_SHORT =
  'Multi-step approval: managers first, then HR finalizes and updates attendance.'

const APPROVAL_INFO =
  'Approval chain depends on your role: Employee → Department Head → Admin HR | Department Head → Branch Head → Admin HR | Branch Head → Company Head → Admin HR | Company Head → Admin HR. Each approver can add remarks. HR gives final approval and updates attendance records.'

const ISSUE_KIND_OPTIONS = [
  { value: 'missing_in', label: 'Missing Clock In' },
  { value: 'missing_out', label: 'Missing Clock Out' },
  { value: 'both', label: 'Both (Clock In and Clock Out)' },
]

const brandCardClass =
  'rounded-2xl border border-border bg-card text-card-foreground shadow-sm dark:shadow-[0_18px_50px_-36px_rgba(0,0,0,0.45)]'

function RequestStatCard({ icon, value, label, hint, tone = 'orange' }) {
  const tones = {
    orange: {
      shell:
        'bg-chart-5/15 text-chart-5 ring-chart-5/25 dark:bg-chart-5/20 dark:text-chart-5 dark:ring-chart-5/35',
      value: 'text-chart-5',
    },
    blue: {
      shell:
        'bg-chart-1/15 text-chart-1 ring-chart-1/25 dark:bg-chart-1/20 dark:text-chart-1 dark:ring-chart-1/35',
      value: 'text-chart-1',
    },
    green: {
      shell:
        'bg-chart-2/15 text-chart-2 ring-chart-2/25 dark:bg-chart-2/20 dark:text-chart-2 dark:ring-chart-2/35',
      value: 'text-chart-2',
    },
    red: {
      shell:
        'bg-destructive/10 text-destructive ring-destructive/25 dark:bg-destructive/15 dark:text-destructive dark:ring-destructive/30',
      value: 'text-destructive',
    },
  }
  const t = tones[tone] ?? tones.orange

  return (
    <Card className={cn(brandCardClass, 'overflow-hidden')}>
      <CardContent className="flex items-center gap-5 p-5 @md:p-6">
        <div className={cn('flex size-16 shrink-0 items-center justify-center rounded-full ring-1', t.shell)}>
          {createElement(icon, { className: 'size-7', 'aria-hidden': true })}
        </div>
        <div className="min-w-0">
          <p className={cn('text-3xl font-extrabold leading-none tabular-nums tracking-tight', t.value)}>
            {value}
          </p>
          <p className="mt-2 text-base font-semibold text-foreground">{label}</p>
          <p className="mt-1 text-sm text-muted-foreground">{hint}</p>
        </div>
      </CardContent>
    </Card>
  )
}

function EmployeeStyleStatusPill({ displayStatus, status }) {
  const ds = displayStatus || ''
  const isRejected = status === 'rejected' || ds === 'Rejected'
  const isApproved = status === 'approved' || ds === 'Approved' || ds === 'HR Approved'

  if (isRejected) {
    return (
      <span className="inline-flex items-center gap-2 rounded-full border border-red-200/90 bg-gradient-to-br from-red-50 to-rose-50 px-3.5 py-1.5 text-sm font-semibold text-red-900 shadow-sm ring-1 ring-red-100 dark:border-red-900/50 dark:from-red-950/40 dark:to-rose-950/30 dark:text-red-100 dark:ring-red-900/40">
        <XCircle className="size-4 shrink-0" aria-hidden />
        Rejected
      </span>
    )
  }
  if (isApproved || ds === 'Approved') {
    return (
      <span className="inline-flex items-center gap-2 rounded-full border border-emerald-200/90 bg-gradient-to-br from-emerald-50 to-teal-50 px-3.5 py-1.5 text-sm font-semibold text-emerald-950 shadow-sm ring-1 ring-emerald-100 dark:border-emerald-900/40 dark:from-emerald-950/45 dark:to-teal-950/25 dark:text-emerald-50 dark:ring-emerald-900/30">
        <CheckCircle2 className="size-4 shrink-0 text-emerald-600 dark:text-emerald-400" aria-hidden />
        Approved
      </span>
    )
  }
  return (
    <span className="inline-flex max-w-[min(100%,14rem)] items-center gap-2 rounded-full border border-amber-200/90 bg-gradient-to-br from-amber-50 to-orange-50/80 px-3.5 py-1.5 text-sm font-semibold text-amber-950 shadow-sm ring-1 ring-amber-100 dark:border-amber-900/50 dark:from-amber-950/40 dark:to-orange-950/20 dark:text-amber-50 dark:ring-amber-900/40">
      <Clock className="size-4 shrink-0 text-amber-600 dark:text-amber-400" aria-hidden />
      <span className="line-clamp-2 leading-tight">{ds || 'Pending'}</span>
    </span>
  )
}

/** Map API display_status to badge styles (readable, consistent). */
function statusBadgeClass(displayStatus) {
  if (!displayStatus) return 'bg-muted text-muted-foreground shadow-sm'
  if (displayStatus === 'Approved' || displayStatus === 'HR Approved') {
    return 'bg-gradient-to-br from-emerald-100 to-teal-50 text-emerald-950 shadow-emerald-500/25 ring-1 ring-emerald-200/90 dark:from-emerald-950/50 dark:to-emerald-950/30 dark:text-emerald-50 dark:ring-emerald-500/15'
  }
  if (displayStatus === 'Rejected') {
    return 'bg-gradient-to-br from-red-100 to-rose-50 text-red-950 shadow-red-500/20 ring-1 ring-red-200/80 dark:from-red-950/45 dark:to-red-950/25 dark:text-red-100 dark:ring-red-500/30'
  }
  if (displayStatus === 'Draft') {
    return 'bg-muted text-muted-foreground shadow-sm'
  }
  if (displayStatus.startsWith('Pending Department')) {
    return 'bg-amber-100 text-amber-950 shadow-amber-500/15 ring-1 ring-amber-200/80 dark:bg-amber-950/45 dark:text-amber-100'
  }
  if (displayStatus.startsWith('Pending HR')) {
    return 'bg-violet-100 text-violet-950 shadow-violet-500/15 ring-1 ring-violet-200/70 dark:bg-violet-950/45 dark:text-violet-100'
  }
  if (displayStatus.startsWith('Pending Branch')) {
    return 'bg-sky-100 text-sky-950 shadow-sky-500/15 ring-1 ring-sky-200/70 dark:bg-sky-950/40 dark:text-sky-100'
  }
  if (displayStatus.startsWith('Pending Company')) {
    return 'bg-indigo-100 text-indigo-950 shadow-indigo-500/15 ring-1 ring-indigo-200/70 dark:bg-indigo-950/45 dark:text-indigo-100'
  }
  return 'bg-muted text-muted-foreground shadow-sm'
}

function formatDateTime(iso) {
  if (!iso) return '—'
  const d = new Date(iso)
  return d.toLocaleString('en-PH', { dateStyle: 'medium', timeStyle: 'short' })
}

function formatAttendanceDetailTime(value) {
  if (!value) return 'Missing'
  const hhmm = toHhMm(String(value))
  if (hhmm) {
    const label = formatClockTimeDisplay(hhmm)
    return label === EMPTY_PLACEHOLDER ? 'Missing' : label
  }
  const displayed = formatClockTimeDisplay(value)
  return displayed === EMPTY_PLACEHOLDER ? 'Missing' : displayed
}

function AttendanceDetailNotice({ detail, loading, error }) {
  if (loading) {
    return (
      <div className="rounded-xl border border-border bg-muted/25 px-3 py-3 text-sm text-muted-foreground sm:px-4">
        <span className="inline-flex items-center gap-2 font-medium">
          <Loader2 className="size-4 animate-spin" />
          Loading attendance detail...
        </span>
      </div>
    )
  }
  if (error) {
    return (
      <div className="rounded-xl border border-amber-500/35 bg-amber-500/10 px-3 py-3 text-sm text-amber-950 sm:px-4 dark:text-amber-100">
        {error}
      </div>
    )
  }
  if (!detail) return null

  const toneClass =
    detail.detail_tone === 'info'
      ? 'border-sky-500/35 bg-sky-500/10 text-sky-950 dark:text-sky-100'
      : detail.detail_tone === 'neutral-warning'
        ? 'border-amber-500/35 bg-amber-500/10 text-amber-950 dark:text-amber-100'
        : 'border-orange-500/40 bg-orange-500/10 text-orange-950 dark:text-orange-100'

  return (
    <div className={cn('rounded-xl border px-3 py-3 text-sm shadow-sm sm:px-4', toneClass)}>
      <p className="text-[10px] font-black uppercase tracking-[0.14em] opacity-80 sm:text-xs">Attendance detail</p>
      <p className="mt-2 text-sm font-bold leading-relaxed sm:text-[0.95rem]">{detail.message}</p>
      <dl className="mt-3 grid grid-cols-1 gap-y-2 text-xs leading-relaxed sm:grid-cols-[7.5rem_minmax(0,1fr)] sm:gap-x-3 sm:gap-y-1.5">
        <div className="flex flex-col gap-0.5 sm:contents">
          <dt className="font-semibold opacity-80">Clock In</dt>
          <dd className="min-w-0 break-words">{formatAttendanceDetailTime(detail.clock_in)}</dd>
        </div>
        <div className="flex flex-col gap-0.5 sm:contents">
          <dt className="font-semibold opacity-80">Clock Out</dt>
          <dd className="min-w-0 break-words">{formatAttendanceDetailTime(detail.clock_out)}</dd>
        </div>
        <div className="flex flex-col gap-0.5 sm:contents">
          <dt className="font-semibold opacity-80">Schedule</dt>
          <dd className="min-w-0 break-words">
            {detail.schedule_start || detail.schedule_end
              ? `${formatAttendanceDetailTime(detail.schedule_start)} - ${formatAttendanceDetailTime(detail.schedule_end)}`
              : 'No schedule found'}
          </dd>
        </div>
        <div className="flex flex-col gap-0.5 sm:contents">
          <dt className="font-semibold opacity-80">Status</dt>
          <dd className="min-w-0 break-words">{detail.attendance_status || '—'}</dd>
        </div>
      </dl>
      {Array.isArray(detail.notes) && detail.notes.length > 0 ? (
        <div className="mt-3 space-y-1 border-t border-current/15 pt-3 text-xs leading-relaxed">
          {detail.notes.map((note) => (
            <p key={note}>{note}</p>
          ))}
        </div>
      ) : null}
    </div>
  )
}

/** Compact date for dense tables (no time). */
function formatTableDate(iso) {
  if (!iso) return '—'
  const d = new Date(iso)
  return d.toLocaleDateString('en-PH', { month: 'short', day: 'numeric', year: 'numeric' })
}

function formatTableDateTimeShort(iso) {
  if (!iso) return '—'
  const d = new Date(iso)
  return d.toLocaleString('en-US', {
    month: 'short',
    day: 'numeric',
    hour: 'numeric',
    minute: '2-digit',
    hour12: true,
    timeZone: 'Asia/Manila',
  })
}

function formatDetailDate(date) {
  if (!date) return '—'
  const d = new Date(`${date}T12:00:00`)
  if (Number.isNaN(d.getTime())) return date
  return d.toLocaleDateString('en-PH', { month: 'long', day: 'numeric', year: 'numeric' })
}

function AttendanceTimesHero({ timeIn, timeOut }) {
  const inLabel = formatTimeOnly(timeIn)
  const outLabel = formatTimeOnly(timeOut)
  return (
    <div className="divide-y divide-border/70 dark:divide-white/10">
      <div className="flex min-h-12 items-center justify-between gap-3 py-2 sm:min-h-14 sm:gap-4">
        <p className="text-sm font-bold text-foreground sm:text-[15px]">Time In</p>
        <div className="flex items-center gap-2.5 sm:gap-4">
          <p className="font-mono text-lg font-black tabular-nums tracking-tight text-foreground sm:text-xl">{inLabel}</p>
          <div className="flex size-9 items-center justify-center rounded-lg bg-brand/10 text-brand ring-1 ring-brand/15 sm:size-10 dark:bg-brand/15 dark:ring-brand/25">
            <LogIn className="size-4 sm:size-5" aria-hidden />
          </div>
        </div>
      </div>
      <div className="flex min-h-12 items-center justify-between gap-3 py-3 sm:min-h-14 sm:gap-4 sm:py-4">
        <p className="text-sm font-bold text-foreground sm:text-[15px]">Time Out</p>
        <div className="flex items-center gap-2.5 sm:gap-4">
          <p className="font-mono text-lg font-black tabular-nums tracking-tight text-foreground sm:text-xl">{outLabel}</p>
          <div className="flex size-9 items-center justify-center rounded-lg bg-brand/10 text-brand ring-1 ring-brand/15 sm:size-10 dark:bg-brand/15 dark:ring-brand/25">
            <LogOut className="size-4 sm:size-5" aria-hidden />
          </div>
        </div>
      </div>
    </div>
  )
}

function CorrectionDetailSection({ icon: Icon, title, children, className }) {
  return (
    <section
      className={cn(
        'rounded-xl border border-border/70 bg-card p-4 shadow-[0_10px_28px_-22px_rgba(15,23,42,0.65),0_2px_8px_-6px_rgba(15,23,42,0.28)] sm:p-5 dark:border-white/10 dark:bg-card/95 dark:shadow-[0_18px_42px_-28px_rgba(0,0,0,0.8)]',
        className
      )}
    >
      <h3 className="mb-3 flex items-center gap-2.5 border-b border-border/70 pb-2.5 text-[11px] font-black uppercase tracking-[0.18em] text-brand sm:mb-4 sm:gap-3 sm:pb-3 sm:tracking-[0.2em] dark:border-white/10 dark:text-brand">
        {Icon ? <Icon className="size-4 shrink-0 sm:size-5" aria-hidden /> : null}
        {title}
      </h3>
      {children}
    </section>
  )
}

const corrViewModalShellClass =
  'flex max-h-[min(90dvh,calc(100dvh-2.5rem))] w-[calc(100vw-1.5rem)] max-w-[min(100vw-1.5rem,38rem)] flex-col overflow-hidden rounded-2xl border border-border/80 bg-card p-0 text-card-foreground shadow-[0_24px_80px_-28px_rgba(0,0,0,0.55)] scheme-light sm:max-h-[min(90vh,calc(100dvh-2.5rem))] sm:w-[calc(100vw-2rem)] dark:border-white/10 dark:bg-card dark:scheme-dark'
const corrViewModalInnerClass =
  'flex min-h-0 flex-1 flex-col gap-0 overflow-hidden p-0'
const corrViewModalBodyClass =
  'min-h-0 flex-1 space-y-4 overflow-y-auto overscroll-contain bg-card px-4 py-4 text-sm sm:space-y-5 sm:px-7 sm:py-6 dark:bg-card'
const corrFileFieldClass =
  'h-11 w-full rounded-xl border-input bg-background px-3 text-base text-foreground shadow-sm sm:h-[3.25rem] sm:px-4'
const corrViewDetailDlClass =
  'grid grid-cols-1 gap-y-3 text-sm sm:grid-cols-[minmax(0,10.5rem)_minmax(0,1fr)] sm:gap-x-4 sm:gap-y-3'
const corrViewDetailDtClass =
  'text-xs font-semibold uppercase tracking-wide text-muted-foreground sm:text-sm sm:font-normal sm:normal-case sm:tracking-normal'

function CorrectionInitialsAvatar({ name, imageUrl, className }) {
  return (
    <Avatar
      className={cn(
        'flex size-12 shrink-0 items-center justify-center rounded-full border border-brand/15 bg-brand/10 text-sm font-black uppercase text-brand shadow-sm dark:border-brand/25 dark:bg-brand/15',
        className
      )}
      aria-hidden
    >
      {imageUrl ? <AvatarImage src={profileImageUrl(imageUrl)} alt="" className="object-cover" /> : null}
      <AvatarFallback className="bg-brand/10 text-sm font-black uppercase text-brand">
        {getInitials(name)}
      </AvatarFallback>
    </Avatar>
  )
}

function humanStepStatus(status) {
  switch (status) {
    case 'completed':
      return 'Completed'
    case 'current':
      return 'Pending'
    case 'pending':
      return 'Pending'
    case 'rejected':
      return 'Rejected'
    case 'skipped':
      return 'Skipped'
    default:
      return status ? String(status) : '—'
  }
}

function approvalStepName(step) {
  if (step?.key === 'submitted') return step.submitter_name || '—'
  return step?.approver_name || step?.approver_role_label || '—'
}

function approvalStepRole(step) {
  if (step?.key === 'submitted') return 'Requester'
  return step?.approver_role_label || step?.approver_role || ''
}

function CorrectionApprovalChain({ steps }) {
  if (!Array.isArray(steps) || steps.length === 0) return null

  return (
    <CorrectionDetailSection icon={UsersRound} title="Approval chain">
      <ol className="space-y-4">
        {steps.map((step, idx) => {
          const name = approvalStepName(step)
          const role = approvalStepRole(step)
          const statusLabel = humanStepStatus(step.status)
          const statusLine =
            step.acted_at != null && step.acted_at !== ''
              ? `${statusLabel} · ${formatDateTime(step.acted_at)}`
              : statusLabel
          const remarks = sanitizeApprovalDisplayText(step?.remarks)

          return (
            <li key={step.key || `approval-step-${idx}`}>
              <p className="mb-3 text-[11px] font-black uppercase tracking-[0.18em] text-brand">
                <span className="tabular-nums">{idx + 1}. </span>
                {step.label}
              </p>
              <div
                className={cn(
                  'rounded-xl border border-border/70 bg-background/70 p-4 shadow-sm dark:border-white/10 dark:bg-background/35',
                  step.status === 'current' &&
                    'border-amber-400/70 bg-amber-50/80 ring-2 ring-amber-500/20 dark:border-amber-400/35 dark:bg-amber-950/25'
                )}
              >
                <div className="flex gap-3 sm:gap-4">
                  <CorrectionInitialsAvatar name={name} imageUrl={step.profile_image_url} className="size-10 sm:size-12" />
                  <div className="min-w-0 flex-1">
                    <p className="break-words text-sm font-bold leading-snug text-foreground sm:text-[15px]">{name}</p>
                    {role ? <p className="mt-1 break-words text-xs font-medium text-foreground/85 sm:text-sm">{role}</p> : null}
                    {step?.is_self_approval ? (
                      <span className="mt-2 inline-flex w-fit rounded-full border border-amber-300/70 bg-amber-50 px-2.5 py-1 text-[11px] font-black uppercase tracking-[0.14em] text-amber-800 dark:border-amber-400/40 dark:bg-amber-950/35 dark:text-amber-200">
                        Self Approval
                      </span>
                    ) : null}
                    <p className="mt-1 break-words text-xs leading-relaxed text-muted-foreground sm:text-sm">{statusLine}</p>
                    {remarks ? (
                      <p className="mt-3 text-sm leading-relaxed text-foreground">
                        <span className="font-semibold">Remarks: </span>
                        {remarks}
                      </p>
                    ) : null}
                  </div>
                </div>
              </div>
            </li>
          )
        })}
      </ol>
    </CorrectionDetailSection>
  )
}

function correctionHistoryActionLabel(action) {
  switch (action) {
    case 'hr_remark':
      return 'HR internal remark'
    case 'approve_first':
      return 'Line manager approval'
    case 'approve_final':
      return 'HR final approval'
    case 'reject':
      return 'Rejected'
    case 'file':
      return 'Request filed'
    case 'attendance_sync':
      return 'Attendance synchronized'
    default:
      return action || 'Action'
  }
}

function CorrectionHistoryTimeline({ history }) {
  if (!Array.isArray(history) || history.length === 0) return null

  return (
    <CorrectionDetailSection icon={Clock} title="Approval history">
      <ol className="relative ml-1 border-l-2 border-border/70 pl-6 dark:border-white/10">
        {[...history]
          .sort((a, b) => new Date(a.at || 0) - new Date(b.at || 0))
          .map((item, idx) => {
            const actionLabel = correctionHistoryActionLabel(item.action)
            const details = sanitizeApprovalDisplayText(item?.details)
            const headline = [item.actor_name, item.approver_role].filter(Boolean).join(' · ') || actionLabel
            return (
              <li key={`${item.at}-${idx}-${item.action}`} className="relative pb-7 last:pb-0">
                <span className="absolute -left-[1.95rem] top-3 size-2.5 rounded-full bg-brand ring-4 ring-card dark:ring-card" />
                <div className="rounded-xl border border-border/70 bg-background/70 px-4 py-4 shadow-sm dark:border-white/10 dark:bg-background/35">
                  <div className="flex flex-wrap items-baseline justify-between gap-x-4 gap-y-2">
                    <p className="text-sm font-bold text-foreground">{headline}</p>
                    <time className="text-xs tabular-nums text-foreground/85" dateTime={item.at || undefined}>
                      {item.at ? formatDateTime(item.at) : '—'}
                    </time>
                  </div>
                  {details ? (
                    <p className="mt-3 whitespace-pre-wrap text-sm leading-relaxed text-foreground/90">{details}</p>
                  ) : null}
                </div>
              </li>
            )
          })}
      </ol>
    </CorrectionDetailSection>
  )
}

const STATUS_CHIPS = [
  { value: 'all', label: 'All' },
  { value: 'pending', label: 'Pending' },
  { value: 'approved', label: 'Approved' },
  { value: 'rejected', label: 'Rejected' },
]

export default function AttendanceCorrections() {
  const { toast } = useToast()
  const { user } = useAuth()
  const [searchParams, setSearchParams] = useSearchParams()
  const location = useLocation()
  const hrBase = useHrBasePath()
  const perms = new Set(user?.permissions ?? [])
  const canSeeAll = perms.has('attendance.corrections.approve')
  const canViewEmployeeProfile = perms.has('employees.view')
  const isAdminHr = user?.hr_role === 'admin_hr'
  const allFilingsLabel = isAdminHr ? 'All Filings' : 'For My Approval'

  const deepLinkedRequestIdRaw = searchParams.get('review_id') || searchParams.get('reviewRequestId') || searchParams.get('request_id')
  const deepLinkedRequestId = parseReviewRequestId(deepLinkedRequestIdRaw)
  const deepLinkedStatus = searchParams.get('status')
  const handledDeepLinkRef = useRef(null)
  const handledFileDeepLinkRef = useRef(false)
  const detailAbortRef = useRef(null)
  const detailFetchIdRef = useRef(0)

  // Heads: My Filings default. Admin HR stays on All Filings (deep links still open approval tab).
  const [tab, setTab] = useState(() => (canSeeAll && isAdminHr ? 'all' : 'mine'))

  const loadCorrectionDocuments = useCallback(
    async (id) => {
      const useAdmin = tab === 'all' && canSeeAll
      const loader = useAdmin ? getAdminPresenceFilingDetail : getMyPresenceFilingDetail
      const data = await loader(id)
      return data?.presence_filing?.documents ?? []
    },
    [tab, canSeeAll],
  )

  const [mineItems, setMineItems] = useState([])
  const [allItems, setAllItems] = useState([])
  const [loadingMine, setLoadingMine] = useState(() => !(canSeeAll && isAdminHr))
  const [loadingAll, setLoadingAll] = useState(() => Boolean(canSeeAll && isAdminHr))
  const [minePagination, setMinePagination] = useState(null)
  const [allPagination, setAllPagination] = useState(null)

  const [mineSearch, setMineSearch] = useState('')
  const [allStatus, setAllStatus] = useState(() => (deepLinkedStatus === 'pending' ? 'pending' : 'all'))
  const [allFrom, setAllFrom] = useState('')
  const [allTo, setAllTo] = useState('')
  const [allIssue, setAllIssue] = useState('all')
  const [allQInput, setAllQInput] = useState('')
  const [debouncedAllQ, setDebouncedAllQ] = useState('')

  useEffect(() => {
    const t = setTimeout(() => setDebouncedAllQ(allQInput.trim()), 300)
    return () => clearTimeout(t)
  }, [allQInput])

  const [currentPage, setCurrentPage] = useState(1)
  const itemsPerPage = 25
  const mineListAbortRef = useRef(null)
  const allListAbortRef = useRef(null)
  const countsAbortRef = useRef(null)
  const allListLoadedOnceRef = useRef(false)

  const [sortKey, setSortKey] = useState('filed_at')
  const [sortDir, setSortDir] = useState('desc')
  const [allCountsSummary, setAllCountsSummary] = useState(null)
  const [approvalQueueBadgeCount, setApprovalQueueBadgeCount] = useState(0)

  const [viewOpen, setViewOpen] = useState(false)
  const [approveOpen, setApproveOpen] = useState(false)
  const [rejectOpen, setRejectOpen] = useState(false)
  const [fileOpen, setFileOpen] = useState(false)
  const [selectedItem, setSelectedItem] = useState(null)
  const [selectedLoading, setSelectedLoading] = useState(false)
  const [approveNotes, setApproveNotes] = useState('')
  const [rejectionNote, setRejectionNote] = useState('')
  const [hrNoteText, setHrNoteText] = useState('')
  const [submitting, setSubmitting] = useState(false)
  const [bulkApproveRemarks, setBulkApproveRemarks] = useState('')
  const [totalMatchingApprovable, setTotalMatchingApprovable] = useState(0)
  const [bulkPreviewToken, setBulkPreviewToken] = useState('')
  const [bulkProgress, setBulkProgress] = useState(null)
  const [bulkApproving, setBulkApproving] = useState(false)
  const [bulkConfirmOpen, setBulkConfirmOpen] = useState(false)
  const [bulkSummaryOpen, setBulkSummaryOpen] = useState(false)
  const [bulkSummary, setBulkSummary] = useState(null)
  const [hrNoteSubmitting, setHrNoteSubmitting] = useState(false)
  const [deleteDialog, setDeleteDialog] = useState({ open: false, item: null })
  const [deleteSubmitting, setDeleteSubmitting] = useState(false)

  const [fileDate, setFileDate] = useState('')
  const [fileEmployeeId, setFileEmployeeId] = useState('')
  const [fileEmployees, setFileEmployees] = useState([])
  const [fileEmployeesLoading, setFileEmployeesLoading] = useState(false)
  const [fileIssueKind, setFileIssueKind] = useState('missing_in')
  const [fileTimeIn, setFileTimeIn] = useState('')
  const [fileTimeOut, setFileTimeOut] = useState('')
  const [fileRemarks, setFileRemarks] = useState('')
  const [fileAttachments, setFileAttachments] = useState([])
  const [attendanceDetail, setAttendanceDetail] = useState(null)
  const [attendanceDetailLoading, setAttendanceDetailLoading] = useState(false)
  const [attendanceDetailError, setAttendanceDetailError] = useState('')
  const showFileTimeIn = fileIssueKind === 'missing_in' || fileIssueKind === 'both'
  const showFileTimeOut = fileIssueKind === 'missing_out' || fileIssueKind === 'both'

  useEffect(() => {
    if (handledFileDeepLinkRef.current) return
    if (searchParams.get('file') !== '1') return
    handledFileDeepLinkRef.current = true

    const date = searchParams.get('date')
    const issue = searchParams.get('issue')
    const employeeId = searchParams.get('employee_id')
    if (date) setFileDate(date)
    if (issue === 'missing_in' || issue === 'missing_out' || issue === 'both') {
      setFileIssueKind(issue)
    }
    if (employeeId && canSeeAll) setFileEmployeeId(employeeId)
    setFileOpen(true)

    queueMicrotask(() => {
      const next = new URLSearchParams(searchParams)
      next.delete('file')
      next.delete('date')
      next.delete('issue')
      next.delete('employee_id')
      setSearchParams(next, { replace: true })
    })
  }, [searchParams, setSearchParams, canSeeAll])

  const searchInputRef = useRef(null)
  const [tableDensity, setTableDensity] = useState('comfortable')

  const selfEmployeeId = user?.employee_id != null && user.employee_id !== '' ? String(user.employee_id) : ''
  const selfEmployeeName = user?.employee_name || user?.name || 'My account'
  const fileEmployeeOptions = useMemo(() => {
    const list = Array.isArray(fileEmployees) ? [...fileEmployees] : []
    if (selfEmployeeId && !list.some((employee) => String(employee.id) === selfEmployeeId)) {
      list.unshift({
        id: selfEmployeeId,
        name: selfEmployeeName,
        email: user?.email,
      })
    }

    return list
  }, [fileEmployees, selfEmployeeId, selfEmployeeName, user?.email])

  const loadMine = useCallback(async (opts = {}) => {
    setLoadingMine(true)
    try {
      const res = await getMyPresenceFilings({ page: currentPage, per_page: itemsPerPage, signal: opts.signal })
      setMineItems(res?.presence_filings ?? [])
      setMinePagination(res?.pagination ? { ...res.pagination, summary: res?.summary ?? null } : null)
    } catch (e) {
      if (opts.signal?.aborted || e?.name === 'AbortError') return
      toast({ title: 'Failed to load', description: e.message, variant: 'error' })
      setMineItems([])
    } finally {
      if (!opts.signal?.aborted) setLoadingMine(false)
    }
  }, [toast, currentPage])

  const loadAll = useCallback(async (opts = {}) => {
    setLoadingAll(true)
    try {
      const res = await getAdminPresenceFilings({
        status: allStatus,
        from_date: allFrom || undefined,
        to_date: allTo || undefined,
        issue_type: allIssue,
        q: debouncedAllQ || undefined,
        page: currentPage,
        per_page: itemsPerPage,
        lite: true,
        skip_summary: true,
        signal: opts.signal,
      })
      setAllItems(res?.presence_filings ?? [])
      setAllPagination(res?.pagination ? { ...res.pagination, summary: res?.summary ?? null } : null)
    } catch (e) {
      if (opts.signal?.aborted || e?.name === 'AbortError') return
      toast({ title: 'Failed to load', description: e.message, variant: 'error' })
      setAllItems([])
    } finally {
      if (!opts.signal?.aborted) setLoadingAll(false)
    }
  }, [toast, allStatus, allFrom, allTo, allIssue, debouncedAllQ, currentPage])

  const loadAllCounts = useCallback(async (opts = {}) => {
    if (!canSeeAll) return
    try {
      const res = await getAdminPresenceFilingCounts({
        status: allStatus,
        from_date: allFrom || undefined,
        to_date: allTo || undefined,
        issue_type: allIssue,
        q: debouncedAllQ || undefined,
        signal: opts.signal,
      })
      if (opts.signal?.aborted) return
      setAllCountsSummary({
        total: Number(res?.total ?? res?.all_filings ?? 0) || 0,
        pending: Number(res?.pending ?? 0) || 0,
        approved: Number(res?.approved ?? 0) || 0,
        rejected: Number(res?.rejected ?? 0) || 0,
      })
    } catch (e) {
      if (opts.signal?.aborted || e?.name === 'AbortError') return
      setAllCountsSummary(null)
    }
  }, [canSeeAll, allStatus, allFrom, allTo, allIssue, debouncedAllQ])

  const loadApprovalQueueBadge = useCallback(async (opts = {}) => {
    if (!canSeeAll && !user?.can_view_assigned_approvals) {
      setApprovalQueueBadgeCount(0)
      return
    }
    try {
      const res = await getAdminPresenceFilingCounts({ signal: opts.signal })
      if (opts.signal?.aborted) return
      const pending = Number(res?.pending) || 0
      if (pending > 0) {
        setApprovalQueueBadgeCount(pending)
        return
      }
      const preview = await bulkApprovePresenceFilingsPreview({}, { signal: opts.signal })
      if (opts.signal?.aborted) return
      setApprovalQueueBadgeCount(Number(preview?.eligible_count ?? preview?.approvable_count) || 0)
    } catch (e) {
      if (e?.name === 'AbortError' || opts.signal?.aborted) return
    }
  }, [canSeeAll, user?.can_view_assigned_approvals])

  useEffect(() => {
    if (!user?.id || (!canSeeAll && !user?.can_view_assigned_approvals)) return undefined
    const controller = new AbortController()
    loadApprovalQueueBadge({ signal: controller.signal })
    return () => {
      controller.abort()
    }
  }, [user?.id, user?.can_view_assigned_approvals, canSeeAll, loadApprovalQueueBadge])

  useEffect(() => {
    if (tab !== 'mine') return undefined
    mineListAbortRef.current?.abort()
    const controller = new AbortController()
    mineListAbortRef.current = controller
    loadMine({ signal: controller.signal })
    return () => {
      controller.abort()
    }
  }, [loadMine, tab])

  useEffect(() => {
    if (tab !== 'all' || !canSeeAll) {
      setLoadingAll(false)
      return undefined
    }
    allListAbortRef.current?.abort()
    const controller = new AbortController()
    allListAbortRef.current = controller
    loadAll({ signal: controller.signal }).finally(() => {
      if (!controller.signal.aborted) allListLoadedOnceRef.current = true
    })
    return () => {
      controller.abort()
    }
  }, [tab, canSeeAll, loadAll])

  useEffect(() => {
    if (tab !== 'all' || !canSeeAll) {
      countsAbortRef.current?.abort()
      return undefined
    }
    countsAbortRef.current?.abort()
    const controller = new AbortController()
    countsAbortRef.current = controller
    loadAllCounts({ signal: controller.signal })
    return () => {
      controller.abort()
    }
  }, [tab, canSeeAll, loadAllCounts])

  useEffect(() => {
    if (!canSeeAll) return undefined
    const onPendingApprovalsChanged = () => {
      void loadAllCounts()
      void loadApprovalQueueBadge()
    }
    window.addEventListener(HR_PENDING_APPROVALS_CHANGED, onPendingApprovalsChanged)
    return () => window.removeEventListener(HR_PENDING_APPROVALS_CHANGED, onPendingApprovalsChanged)
  }, [canSeeAll, loadAllCounts, loadApprovalQueueBadge])

  useEffect(() => {
    if (!canSeeAll) return
    if (deepLinkedStatus === 'pending') {
      setTab('all')
      setAllStatus('pending')
    }
  }, [canSeeAll, deepLinkedStatus])

  useEffect(() => {
    if (!canSeeAll || !deepLinkedRequestId) {
      handledDeepLinkRef.current = null
      return
    }
    setTab('all')
    if (handledDeepLinkRef.current === deepLinkedRequestId) return
    handledDeepLinkRef.current = deepLinkedRequestId
    const seed = location.state?.attendanceCorrectionReviewSeed
    const seedId = seed?.id ?? seed?.request_id ?? seed?.correction_request_id
    openView(
      seed && String(seedId) === deepLinkedRequestId
        ? { ...seed, id: deepLinkedRequestId }
        : { id: deepLinkedRequestId },
      { forceAdmin: true },
    )
    clearRequestReviewSearchParams(setSearchParams)
    // openView is intentionally excluded so the URL deep-link opens exactly once per id.
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [canSeeAll, deepLinkedRequestId, location.state, setSearchParams])

  useEffect(() => {
    if (!fileOpen || !canSeeAll) return undefined

    let cancelled = false
    setFileEmployeesLoading(true)
    getEmployees({ per_page: 200, fresh: true })
      .then((data) => {
        if (!cancelled) setFileEmployees(Array.isArray(data?.employees) ? data.employees : [])
      })
      .catch(() => {
        if (!cancelled) setFileEmployees([])
      })
      .finally(() => {
        if (!cancelled) setFileEmployeesLoading(false)
      })

    return () => {
      cancelled = true
    }
  }, [fileOpen, canSeeAll])

  useEffect(() => {
    if (!fileOpen || !fileDate || !fileIssueKind || (canSeeAll && !fileEmployeeId)) {
      setAttendanceDetail(null)
      setAttendanceDetailError('')
      return undefined
    }

    let cancelled = false
    setAttendanceDetailLoading(true)
    setAttendanceDetailError('')
    const loader = canSeeAll
      ? getAdminPresenceFilingAttendanceDetail({
          employee_id: fileEmployeeId,
          date: fileDate,
          issue_type: fileIssueKind,
        })
      : getMyPresenceFilingAttendanceDetail({ date: fileDate, issue_type: fileIssueKind })

    loader
      .then((data) => {
        if (!cancelled) setAttendanceDetail(data)
      })
      .catch((e) => {
        if (!cancelled) {
          setAttendanceDetail(null)
          setAttendanceDetailError(e.message || 'Failed to load attendance detail')
        }
      })
      .finally(() => {
        if (!cancelled) setAttendanceDetailLoading(false)
      })

    return () => {
      cancelled = true
    }
  }, [fileOpen, canSeeAll, fileEmployeeId, fileDate, fileIssueKind])

  const activeItems = tab === 'mine' ? mineItems : allItems
  const loading = tab === 'mine'
    ? loadingMine
    : loadingAll || (tab === 'all' && canSeeAll && !allListLoadedOnceRef.current)
  const activePagination = tab === 'mine' ? minePagination : allPagination
  const activeSummary = tab === 'mine' ? minePagination?.summary : allCountsSummary

  const requestStats = useMemo(() => {
    if (activeSummary && typeof activeSummary === 'object') {
      return {
        total: Number(activeSummary.total ?? activePagination?.total ?? 0) || 0,
        pending: Number(activeSummary.pending ?? 0) || 0,
        approved: Number(activeSummary.approved ?? 0) || 0,
        rejected: Number(activeSummary.rejected ?? 0) || 0,
      }
    }

    const out = { total: activeItems.length, pending: 0, approved: 0, rejected: 0 }
    for (const item of activeItems) {
      const label = String(item.display_status || reviewStatusLabel(item) || '').toLowerCase()
      if (item.status === 'rejected' || label.includes('rejected')) out.rejected += 1
      else if (item.status === 'approved' || label.includes('approved')) out.approved += 1
      else out.pending += 1
    }
    return out
  }, [activeItems, activePagination?.total, activeSummary])

  const filteredSorted = useMemo(() => {
    let list = [...activeItems]

    if (tab === 'mine' && mineSearch.trim()) {
      const term = mineSearch.toLowerCase()
      list = list.filter(
        (item) =>
          String(item.id).includes(term) ||
          (item.date || '').toLowerCase().includes(term) ||
          remarksUserText(item.remarks || '').toLowerCase().includes(term) ||
          (item.display_status || '').toLowerCase().includes(term) ||
          (item.last_action_label || '').toLowerCase().includes(term) ||
          issueLabel(item.issue_type).toLowerCase().includes(term) ||
          (item.requested_by_name || '').toLowerCase().includes(term) ||
          (item.requested_by_position || '').toLowerCase().includes(term) ||
          (item.requested_by_role_label || '').toLowerCase().includes(term) ||
          (item.employee_name || '').toLowerCase().includes(term) ||
          (item.employee_code || '').toLowerCase().includes(term) ||
          (item.employee_position || '').toLowerCase().includes(term) ||
          (item.employee_role_label || '').toLowerCase().includes(term)
      )
    }

    const dir = sortDir === 'asc' ? 1 : -1
    const key = sortKey
    list.sort((a, b) => {
      let va
      let vb
      switch (key) {
        case 'id':
          va = a.id
          vb = b.id
          break
        case 'employee_name':
          va = (a.employee_name || '').toLowerCase()
          vb = (b.employee_name || '').toLowerCase()
          break
        case 'date':
          va = a.date || ''
          vb = b.date || ''
          break
        case 'issue_type':
          va = a.issue_type || ''
          vb = b.issue_type || ''
          break
        case 'display_status':
          va = a.display_status || ''
          vb = b.display_status || ''
          break
        case 'review_status':
          va = reviewStatusSortValue(a)
          vb = reviewStatusSortValue(b)
          break
        case 'requested_by_name':
          va = (a.requested_by_name || '').toLowerCase()
          vb = (b.requested_by_name || '').toLowerCase()
          break
        case 'time_in': {
          const ta = a.requested_time_in ?? a.time_in
          const tb = b.requested_time_in ?? b.time_in
          va = ta ? new Date(ta).getTime() : 0
          vb = tb ? new Date(tb).getTime() : 0
          break
        }
        case 'time_out': {
          const ta = a.requested_time_out ?? a.time_out
          const tb = b.requested_time_out ?? b.time_out
          va = ta ? new Date(ta).getTime() : 0
          vb = tb ? new Date(tb).getTime() : 0
          break
        }
        case 'filed_at':
          va = a.filed_at ? new Date(a.filed_at).getTime() : 0
          vb = b.filed_at ? new Date(b.filed_at).getTime() : 0
          break
        case 'remarks':
          va = (a.remarks || '').toLowerCase()
          vb = (b.remarks || '').toLowerCase()
          break
        case 'last_action_label':
          va = (a.last_action_label || '').toLowerCase()
          vb = (b.last_action_label || '').toLowerCase()
          break
        default:
          va = 0
          vb = 0
      }
      if (va < vb) return -1 * dir
      if (va > vb) return 1 * dir
      return 0
    })

    return list
  }, [activeItems, tab, mineSearch, sortKey, sortDir])

  useEffect(() => {
    setCurrentPage(1)
  }, [mineSearch, tab, allStatus, allFrom, allTo, allIssue, debouncedAllQ, sortKey, sortDir])

  useEffect(() => {
    function onKeyDown(e) {
      const el = e.target
      const tag = el?.tagName
      if (tag === 'INPUT' || tag === 'TEXTAREA' || tag === 'SELECT' || el?.isContentEditable) return
      if (e.key === '/' && !e.ctrlKey && !e.metaKey && !e.altKey) {
        e.preventDefault()
        searchInputRef.current?.focus()
      }
    }
    window.addEventListener('keydown', onKeyDown)
    return () => window.removeEventListener('keydown', onKeyDown)
  }, [])

  const paginatedItems = filteredSorted
  const totalPages = Math.max(1, activePagination?.last_page || Math.ceil(filteredSorted.length / itemsPerPage))
  const bulkApprovalFilters = useMemo(
    () => ({
      date_from: allFrom || undefined,
      date_to: allTo || undefined,
      status: allStatus !== 'all' ? allStatus : undefined,
      issue_type: allIssue !== 'all' ? allIssue : undefined,
      search: debouncedAllQ || undefined,
    }),
    [allFrom, allTo, allStatus, allIssue, debouncedAllQ],
  )
  const bulkFiltersKey = useMemo(() => JSON.stringify(bulkApprovalFilters), [bulkApprovalFilters])

  useEffect(() => {
    if (tab !== 'all' || !canSeeAll) {
      setTotalMatchingApprovable(0)
      setBulkPreviewToken('')
      return undefined
    }
    const controller = new AbortController()
    bulkApprovePresenceFilingsPreview(bulkApprovalFilters, { signal: controller.signal })
      .then((res) => {
        if (!controller.signal.aborted) {
          setTotalMatchingApprovable(Number(res?.eligible_count ?? res?.approvable_count) || 0)
          setBulkPreviewToken(String(res?.bulk_token || ''))
        }
      })
      .catch((e) => {
        if (!controller.signal.aborted && e?.name !== 'AbortError') {
          setTotalMatchingApprovable(0)
          setBulkPreviewToken('')
        }
      })
    return () => {
      controller.abort()
    }
  }, [bulkApprovalFilters, bulkFiltersKey, tab, canSeeAll])

  const pageBulkRows = useMemo(
    () =>
      tab === 'all' && canSeeAll
        ? paginatedItems.filter((item) => item?.status === 'pending' && item?.actor_can_approve)
        : [],
    [canSeeAll, paginatedItems, tab],
  )

  const bulkMatchingCount = (() => {
    const preview = Number(totalMatchingApprovable) || 0
    if (preview > 0) return preview
    if (!allStatus || allStatus === 'all' || allStatus === 'pending') {
      return Number(requestStats.pending) || 0
    }
    return 0
  })()

  const bulkSelection = useBulkApprovalSelection({
    pageRows: pageBulkRows,
    totalMatchingCount: bulkMatchingCount,
    bulkFilters: bulkApprovalFilters,
    bulkToken: bulkPreviewToken,
    filtersKey: bulkFiltersKey,
  })

  function toggleSort(key) {
    if (sortKey === key) {
      setSortDir((d) => (d === 'asc' ? 'desc' : 'asc'))
    } else {
      setSortKey(key)
      setSortDir('asc')
    }
  }

  function SortHead({ col, label }) {
    const active = sortKey === col
    const Icon = !active ? ArrowUpDown : sortDir === 'asc' ? ArrowUp : ArrowDown
    return (
      <Button
        type="button"
        variant="ghost"
        size="sm"
        className="-ml-1 h-7 gap-1 rounded-md px-1 text-[10px] font-semibold uppercase tracking-wide text-muted-foreground hover:bg-muted/80 hover:text-foreground"
        onClick={() => toggleSort(col)}
      >
        {label}
        <Icon className={cn('size-3.5', active ? 'text-primary opacity-100' : 'opacity-50')} />
      </Button>
    )
  }

  function openView(item, opts = {}) {
    const hasSeed = item && Object.keys(item).some((key) => key !== 'id')
    setSelectedItem(hasSeed ? item : null)
    setHrNoteText('')
    setViewOpen(true)
    const id = item?.id
    if (!id) return
    setSelectedLoading(true)

    detailAbortRef.current?.abort()
    const controller = new AbortController()
    detailAbortRef.current = controller
    const fetchId = ++detailFetchIdRef.current

    const useAdmin = opts.forceAdmin || (tab === 'all' && canSeeAll)
    const loader = useAdmin ? getAdminPresenceFilingDetail : getMyPresenceFilingDetail
    loader(id, { signal: controller.signal })
      .then((data) => {
        if (controller.signal.aborted || fetchId !== detailFetchIdRef.current) return
        const next = data?.presence_filing
        if (next) setSelectedItem(next)
      })
      .catch((e) => {
        if (e?.name === 'AbortError' || controller.signal.aborted) return
        toast({ title: 'Failed to load request details', description: e.message, variant: 'error' })
      })
      .finally(() => {
        if (!controller.signal.aborted && fetchId === detailFetchIdRef.current) {
          setSelectedLoading(false)
        }
      })
  }

  const updateCorrectionRowAfterAction = useCallback((requestId, status) => {
    const id = String(requestId)
    const displayStatus = status === 'approved' ? 'Approved' : status === 'rejected' ? 'Rejected' : 'Pending'
    const update = (item) =>
      String(item?.id ?? item?.request_id) === id
        ? {
            ...item,
            status,
            display_status: displayStatus,
            actor_can_approve: false,
            actor_can_reject: false,
            can_approve: false,
            can_reject: false,
          }
        : item
    setAllItems((items) => items.map(update))
    setMineItems((items) => items.map(update))
    setSelectedItem((item) => (item ? update(item) : item))
  }, [])

  function openApprove(item) {
    setSelectedItem(item)
    setApproveNotes('')
    setApproveOpen(true)
  }

  function openReject(item) {
    setSelectedItem(item)
    setRejectionNote('')
    setRejectOpen(true)
  }

  function openFile() {
    resetRadixModalLock()
    const today = new Date().toISOString().split('T')[0]
    setFileDate(today)
    setFileEmployeeId('')
    setFileIssueKind('missing_in')
    setFileTimeIn('')
    setFileTimeOut('')
    setFileRemarks('')
    setFileAttachments([])
    setAttendanceDetail(null)
    setAttendanceDetailError('')
    setFileOpen(true)
  }

  function scrollFileFieldIntoView(fieldId) {
    window.requestAnimationFrame(() => {
      document.getElementById(fieldId)?.scrollIntoView({ behavior: 'smooth', block: 'center' })
    })
  }

  function handleFileIssueKindChange(next) {
    setFileIssueKind(next)
    if (next === 'missing_in') setFileTimeOut('')
    else if (next === 'missing_out') setFileTimeIn('')
  }

  const handleFileOpenChange = useCallback((open) => {
    setFileOpen(open)
    resetRadixModalLock()
  }, [])

  function handleFileForMyself() {
    if (!selfEmployeeId) {
      toast({
        title: 'Employee profile not linked',
        description: 'Your account is not linked to an employee profile.',
        variant: 'error',
      })
      return
    }

    setFileEmployeeId(selfEmployeeId)
  }

  async function submitApprove() {
    try {
      setSubmitting(true)
      await approvePresenceFiling(selectedItem.id, { notes: approveNotes.trim() || undefined })
      updateCorrectionRowAfterAction(selectedItem.id, 'approved')
      toast({ title: 'Approved', description: 'The correction request was updated.', variant: 'success' })
      setApproveOpen(false)
      setViewOpen(false)
      notifyPendingApprovalsChanged()
      if (canSeeAll) void loadAllCounts()
    } catch (e) {
      toast({ title: 'Failed', description: e.message, variant: 'error' })
    } finally {
      setSubmitting(false)
    }
  }

  async function submitBulkApprove() {
    if (bulkSelection.effectiveSelectedCount === 0) return
    setBulkConfirmOpen(false)
    setBulkProgress(null)
    let progressTimer = null
    try {
      setBulkApproving(true)
      const payload = bulkSelection.buildBulkApprovePayload(bulkApproveRemarks)
      if (payload.bulk_token) {
        progressTimer = window.setInterval(() => {
          getPresenceFilingBulkProgress(payload.bulk_token)
            .then(setBulkProgress)
            .catch(() => {})
        }, 2000)
      }
      const res = await bulkApprovePresenceFilings(payload)
      const approved = Number(res?.approved ?? res?.approved_count ?? 0)
      const skipped = Number(res?.skipped ?? res?.skipped_count ?? 0)
      const failed = Number(res?.failed ?? res?.failed_count ?? 0)
      const failedItems = Array.isArray(res?.failed_items) ? res.failed_items : []
      toast({
        title:
          approved > 0
            ? `${approved} Attendance Corrections Approved Successfully`
            : 'No Attendance Corrections Approved',
        description:
          skipped || failed
            ? `${Number(res?.processed ?? approved + skipped + failed)} processed, ${skipped + failed} skipped/failed.`
            : `${Number(res?.processed ?? approved)} processed.`,
        variant: approved > 0 ? 'success' : 'default',
      })
      setBulkSummary({
        approved_count: approved,
        skipped_count: skipped,
        failed_count: failed,
        failed_items: failedItems,
      })
      if (failedItems.length > 0) setBulkSummaryOpen(true)
      if (approved > 0) notifyPendingApprovalsChanged()
      if (approved > 0 && canSeeAll) void loadAllCounts()
      const approvedIds = new Set((res?.approved_ids || []).map((id) => Number(id)))
      bulkSelection.clearSelection()
      if (approvedIds.size > 0) {
        setAllItems((items) => items.filter((item) => !approvedIds.has(Number(item.id))))
        setMineItems((items) => items.filter((item) => !approvedIds.has(Number(item.id))))
      } else if (!bulkSelection.selectAllMatching) {
        setAllItems((items) => items.filter((item) => !bulkSelection.selectedIds.has(Number(item.id))))
        setMineItems((items) => items.filter((item) => !bulkSelection.selectedIds.has(Number(item.id))))
      }
    } catch (e) {
      toast({ title: 'Bulk approval failed', description: e.message, variant: 'error' })
    } finally {
      if (progressTimer) window.clearInterval(progressTimer)
      setBulkApproving(false)
    }
  }

  async function submitHrNote() {
    if (!selectedItem?.id || !hrNoteText.trim()) {
      toast({ title: 'Enter a remark', variant: 'error' })
      return
    }
    try {
      setHrNoteSubmitting(true)
      const data = await addPresenceFilingHrNote(selectedItem.id, hrNoteText.trim())
      const updated = data?.presence_filing
      if (updated) setSelectedItem(updated)
      setHrNoteText('')
      toast({ title: 'Remark saved', description: 'Added to the audit trail.', variant: 'success' })
      await loadAll()
      if (canSeeAll) void loadAllCounts()
      await loadMine()
    } catch (e) {
      toast({ title: 'Failed', description: e.message, variant: 'error' })
    } finally {
      setHrNoteSubmitting(false)
    }
  }

  async function submitReject() {
    if (!rejectionNote.trim()) {
      toast({ title: 'Reason required', variant: 'error' })
      return
    }
    try {
      setSubmitting(true)
      await rejectPresenceFiling(selectedItem.id, rejectionNote)
      updateCorrectionRowAfterAction(selectedItem.id, 'rejected')
      toast({ title: 'Rejected', description: 'The request was rejected.', variant: 'success' })
      setRejectOpen(false)
      setViewOpen(false)
      notifyPendingApprovalsChanged()
      if (canSeeAll) void loadAllCounts()
    } catch (e) {
      toast({ title: 'Failed', description: e.message, variant: 'error' })
    } finally {
      setSubmitting(false)
    }
  }

  async function submitFile() {
    if (canSeeAll && !fileEmployeeId) {
      toast({ title: 'Employee required', description: 'Select the employee for this correction.', variant: 'error' })
      scrollFileFieldIntoView('file-employee')
      return
    }
    if (!fileDate) {
      toast({ title: 'Date required', description: 'Select the attendance date.', variant: 'error' })
      scrollFileFieldIntoView('file-date')
      return
    }
    const ti = String(fileTimeIn || '').trim()
    const to = String(fileTimeOut || '').trim()
    const needIn = fileIssueKind === 'missing_in' || fileIssueKind === 'both'
    const needOut = fileIssueKind === 'missing_out' || fileIssueKind === 'both'
    if (needIn && !ti) {
      toast({
        title: 'Time required',
        description: 'Enter your actual clock in time.',
        variant: 'error',
      })
      scrollFileFieldIntoView('file-time-in')
      return
    }
    if (needOut && !to) {
      toast({
        title: 'Time required',
        description: 'Enter your actual clock out time.',
        variant: 'error',
      })
      scrollFileFieldIntoView('file-time-out')
      return
    }
    if (needIn && !/^\d{2}:\d{2}$/.test(ti)) {
      toast({ title: 'Invalid time', description: 'Use a valid clock in time.', variant: 'error' })
      scrollFileFieldIntoView('file-time-in')
      return
    }
    if (needOut && !/^\d{2}:\d{2}$/.test(to)) {
      toast({ title: 'Invalid time', description: 'Use a valid clock out time.', variant: 'error' })
      scrollFileFieldIntoView('file-time-out')
      return
    }
    if (!fileRemarks.trim()) {
      toast({ title: 'Remarks required', description: 'Explain why you need this correction.', variant: 'error' })
      scrollFileFieldIntoView('file-remarks')
      return
    }
    if (fileAttachments.length === 0) {
      toast({
        title: 'Supporting document required',
        description: 'Upload at least one supporting document.',
        variant: 'error',
      })
      scrollFileFieldIntoView('file-supporting-docs')
      return
    }
    const tooLarge = fileAttachments.find((f) => f.size > MAX_PRESENCE_FILING_FILE_BYTES)
    if (tooLarge) {
      toast({
        title: 'File too large',
        description: `${tooLarge.name} exceeds 10 MB.`,
        variant: 'error',
      })
      return
    }
    if (fileAttachments.length > MAX_PRESENCE_FILING_SUPPORTING_FILES) {
      toast({
        title: 'Too many files',
        description: `You can attach up to ${MAX_PRESENCE_FILING_SUPPORTING_FILES} files.`,
        variant: 'error',
      })
      return
    }
    try {
      setSubmitting(true)
      const payload = {
        date: fileDate,
        issue_kind: fileIssueKind,
        time_in: needIn ? ti : undefined,
        time_out: needOut ? to : undefined,
        remarks: fileRemarks.trim(),
        attachments: fileAttachments,
      }
      if (canSeeAll) {
        await submitAdminPresenceFiling({
          ...payload,
          employee_id: fileEmployeeId,
        })
      } else {
        await submitPresenceFiling(payload)
      }
      toast({
        title: 'Request submitted',
        description: canSeeAll
          ? 'The correction request is pending approval.'
          : 'Your correction request is pending approval.',
        variant: 'success',
      })
      handleFileOpenChange(false)
      window.requestAnimationFrame(() => {
        void loadMine()
        if (canSeeAll) {
          void loadAll()
          void loadAllCounts()
        }
      })
    } catch (e) {
      toast({ title: 'Failed', description: e.message, variant: 'error' })
    } finally {
      setSubmitting(false)
    }
  }

  async function submitDelete() {
    if (!deleteDialog.item) return
    setDeleteSubmitting(true)
    try {
      if (tab === 'all') {
        await deleteAdminPresenceFiling(deleteDialog.item.id)
      } else {
        await deleteMyPresenceFiling(deleteDialog.item.id)
      }
      toast({ title: 'Deleted', description: 'The correction request was deleted.', variant: 'success' })
      setDeleteDialog({ open: false, item: null })
      if (selectedItem?.id && Number(selectedItem.id) === Number(deleteDialog.item.id)) {
        setViewOpen(false)
        setSelectedItem(null)
      }
      await loadMine()
      if (canSeeAll) {
        await loadAll()
        void loadAllCounts()
      }
    } catch (e) {
      toast({ title: 'Failed', description: e.message, variant: 'error' })
    } finally {
      setDeleteSubmitting(false)
    }
  }

  async function refresh() {
    if (tab === 'mine') await loadMine()
    else {
      await loadAll()
      void loadAllCounts()
    }
  }

  function buildExportMatrix(list) {
    const headers = [
      'Employee',
      'Org role',
      'Attendance date',
      'Day',
      'Issue type',
      'Reason',
      'Time in',
      'Time out',
      'Status',
      'Remarks',
      'Date filed',
    ]
    const rows = list.map((item) => {
      const tIn = item.requested_time_in ?? item.time_in
      const tOut = item.requested_time_out ?? item.time_out
      return [
        item.employee_name || item.requested_by_name || '',
        item.employee_role_label ?? item.requested_by_role_label ?? '',
        item.date || '',
        formatDayName(item.date, item.day_name),
        issueLabel(item.issue_type),
        item.reason_code || '',
        tIn ? formatTimeOnly(tIn) : '',
        tOut ? formatTimeOnly(tOut) : '',
        item.display_status || reviewStatusLabel(item),
        remarksUserText(item.remarks || '') || '',
        item.filed_at ? new Date(item.filed_at).toLocaleString('en-PH') : '',
      ]
    })
    return { headers, rows }
  }

  function exportToCSV(list) {
    const { headers, rows } = buildExportMatrix(list)
    const csv = [headers, ...rows]
      .map((row) => row.map((cell) => `"${String(cell).replace(/"/g, '""')}"`).join(','))
      .join('\n')
    const blob = new Blob([csv], { type: 'text/csv;charset=utf-8' })
    const url = URL.createObjectURL(blob)
    const a = document.createElement('a')
    a.href = url
    a.download = `correction-requests-${tab}-${new Date().toISOString().split('T')[0]}.csv`
    a.click()
    URL.revokeObjectURL(url)
  }

  async function exportToExcel(list) {
    const { headers, rows } = buildExportMatrix(list)
    await exportRowsToXlsx(
      headers,
      rows,
      `correction-requests-${tab}-${new Date().toISOString().split('T')[0]}.xlsx`,
      'Corrections',
    )
  }

  const cellPad = tableDensity === 'compact' ? 'p-1.5!' : 'px-1.5! py-2.5!'

  return (
    <>
    <Motion.div
      className="min-h-[calc(100vh-6rem)] min-w-0 max-w-full overflow-x-hidden px-1 py-4 @sm:px-0 @sm:py-6"
      initial={{ opacity: 0, y: 10 }}
      animate={{ opacity: 1, y: 0 }}
      transition={{ duration: 0.25, ease: [0.23, 1, 0.32, 1] }}
    >
      <div className="flex w-full min-w-0 flex-col gap-6 pb-2 @lg:flex-row @lg:items-end @lg:justify-between">
        <div className="max-w-2xl space-y-3">
          <p className="text-sm font-extrabold uppercase tracking-[0.14em] text-chart-5">
            {tab === 'mine' ? 'My Requests' : 'Approval Scope'}
          </p>
          <h1 className="text-3xl font-extrabold tracking-tight text-foreground @md:text-4xl">
            Correction Requests
          </h1>
          <p className="text-base leading-relaxed text-muted-foreground">
            Review filings, approve in sequence, and keep attendance accurate — without the spreadsheet fatigue.
          </p>
          <div className="flex flex-wrap items-center gap-2 pt-1">
            <p className="text-sm text-muted-foreground">{APPROVAL_INFO_SHORT}</p>
            <Popover>
              <PopoverTrigger asChild>
                <button
                  type="button"
                  className="inline-flex items-center gap-1 rounded-full border border-border/70 bg-background px-2.5 py-1 text-xs font-medium text-muted-foreground transition-colors hover:border-primary/40 hover:text-foreground"
                >
                  <HelpCircle className="size-3.5" aria-hidden />
                  How it works
                </button>
              </PopoverTrigger>
              <PopoverContent className="max-w-md text-sm leading-relaxed" align="start">
                <p className="text-foreground">{APPROVAL_INFO}</p>
              </PopoverContent>
            </Popover>
          </div>
        </div>
        <div className="flex w-full flex-wrap items-center gap-3 @lg:w-auto @lg:justify-end">
          <Button
            type="button"
            variant="outline"
            className="h-12 flex-1 gap-2 rounded-xl border-border bg-background px-5 text-base font-semibold text-foreground shadow-sm hover:bg-muted @lg:flex-initial"
            onClick={() => refresh()}
            disabled={loading}
          >
            {loading ? <Loader2 className="size-4 animate-spin" /> : <RefreshCw className="size-4" />}
            Refresh
          </Button>
          <Button
            type="button"
            className="h-12 flex-1 gap-2 rounded-xl bg-gradient-to-r from-orange-500 to-orange-600 px-6 text-base font-bold text-white shadow-[0_18px_32px_-20px_rgba(234,88,12,0.95)] ring-1 ring-orange-500/20 hover:from-orange-600 hover:to-orange-700 @lg:flex-initial"
            onClick={openFile}
          >
            <Plus className="size-4" />
            File new correction
          </Button>
        </div>
      </div>

      <section className="grid gap-5 @md:grid-cols-2 @xl:grid-cols-4">
        <RequestStatCard icon={FileText} value={requestStats.total} label="Total Requests" hint="All correction requests" tone="orange" />
        <RequestStatCard icon={Clock} value={requestStats.pending} label="Pending" hint="Awaiting approval" tone="blue" />
        <RequestStatCard icon={CheckCircle2} value={requestStats.approved} label="Approved" hint="Successfully approved" tone="green" />
        <RequestStatCard icon={XCircle} value={requestStats.rejected} label="Rejected" hint="Not approved" tone="red" />
      </section>

      <Card className={cn(brandCardClass, 'mt-3 w-full min-w-0 overflow-hidden @md:mt-4')}>
        <CardHeader className="border-b border-border bg-card px-6 py-6">
          <CardTitle className="text-xl font-semibold tracking-tight text-foreground">
            {tab === 'mine' ? 'Your filings' : allFilingsLabel}
          </CardTitle>
          <CardDescription className="text-base text-muted-foreground">
            {tab === 'mine' ? 'Each row is one request. Open a row to see the full approval timeline and remarks.' : 'Requests in your approval scope.'}
          </CardDescription>
        </CardHeader>
        <CardContent className="p-0">
          {loading && (tab === 'mine' ? mineItems.length === 0 : allItems.length === 0) ? (
            <div className="flex items-center justify-center py-16">
              <Loader2 className="size-8 animate-spin text-muted-foreground" />
            </div>
          ) : (
            <AnimatedSection staggerChildren={0.04} duration={0.45}>
              <div className="border-b border-slate-100 bg-muted/15 px-4 py-5 dark:border-slate-800 dark:bg-muted/10 @sm:px-6 md:px-8">
                <div className="flex flex-col gap-5">
                  {canSeeAll && (
                    <div className="flex w-full min-w-0 justify-center @sm:justify-start">
                      <div
                        className="inline-flex rounded-xl border border-border/60 bg-muted/40 p-1 shadow-inner dark:bg-muted/30"
                        role="tablist"
                        aria-label="List scope"
                      >
                        {!isAdminHr ? (
                          <>
                            <button
                              type="button"
                              role="tab"
                              aria-selected={tab === 'mine'}
                              onClick={() => setTab('mine')}
                              className={cn(
                                'rounded-lg px-4 py-2.5 text-sm font-semibold transition-all @sm:px-5',
                                tab === 'mine'
                                  ? 'bg-card text-foreground shadow-sm ring-1 ring-border/60'
                                  : 'text-muted-foreground hover:text-foreground'
                              )}
                            >
                              My Filings
                            </button>
                            <button
                              type="button"
                              role="tab"
                              aria-selected={tab === 'all'}
                              onClick={() => setTab('all')}
                              className={cn(
                                'rounded-lg px-4 py-2.5 text-sm font-semibold transition-all @sm:px-5',
                                tab === 'all'
                                  ? 'bg-card text-foreground shadow-sm ring-1 ring-border/60'
                                  : 'text-muted-foreground hover:text-foreground'
                              )}
                            >
                              <span className="inline-flex items-center">
                                {allFilingsLabel}
                                <ApprovalQueueTabBadge count={approvalQueueBadgeCount} />
                              </span>
                            </button>
                          </>
                        ) : (
                          <>
                            <button
                              type="button"
                              role="tab"
                              aria-selected={tab === 'all'}
                              onClick={() => setTab('all')}
                              className={cn(
                                'rounded-lg px-4 py-2.5 text-sm font-semibold transition-all @sm:px-5',
                                tab === 'all'
                                  ? 'bg-card text-foreground shadow-sm ring-1 ring-border/60'
                                  : 'text-muted-foreground hover:text-foreground'
                              )}
                            >
                              <span className="inline-flex items-center">
                                {allFilingsLabel}
                                <ApprovalQueueTabBadge count={approvalQueueBadgeCount} />
                              </span>
                            </button>
                            <button
                              type="button"
                              role="tab"
                              aria-selected={tab === 'mine'}
                              onClick={() => setTab('mine')}
                              className={cn(
                                'rounded-lg px-4 py-2.5 text-sm font-semibold transition-all @sm:px-5',
                                tab === 'mine'
                                  ? 'bg-card text-foreground shadow-sm ring-1 ring-border/60'
                                  : 'text-muted-foreground hover:text-foreground'
                              )}
                            >
                              My Filings
                            </button>
                          </>
                        )}
                      </div>
                    </div>
                  )}

                  <div className="relative w-full min-w-0 max-w-full">
                    <Search
                      className="pointer-events-none absolute left-3.5 top-1/2 size-4 -translate-y-1/2 text-muted-foreground"
                      aria-hidden
                    />
                    <Input
                      ref={searchInputRef}
                      type="search"
                      value={tab === 'mine' ? mineSearch : allQInput}
                      onChange={(e) => (tab === 'mine' ? setMineSearch(e.target.value) : setAllQInput(e.target.value))}
                      placeholder={
                        tab === 'mine'
                          ? 'Search employee, date, status, issue type, remarks…'
                          : 'Search employee name, code, or request ID…'
                      }
                      className="h-12 w-full min-w-0 rounded-xl border-slate-200/90 bg-white pl-10 pr-36 text-[15px] shadow-[0_1px_2px_rgba(15,23,42,0.06)] dark:border-slate-700 dark:bg-slate-950/45"
                      aria-label={tab === 'mine' ? 'Search my filings' : 'Search requested by'}
                    />
                    <div className="absolute right-2 top-1/2 flex -translate-y-1/2 items-center gap-1.5">
                      <kbd className="hidden rounded-md border border-border bg-muted px-1.5 py-0.5 font-mono text-[10px] font-medium text-muted-foreground @sm:inline-block">
                        /
                      </kbd>
                      <Button
                        type="button"
                        variant="secondary"
                        size="icon"
                        className="size-9 rounded-lg"
                        onClick={() => refresh()}
                        disabled={loading}
                        aria-label="Refresh list"
                      >
                        {loading ? <Loader2 className="size-4 animate-spin" /> : <RefreshCw className="size-4" />}
                      </Button>
                    </div>
                  </div>
                  <p className="text-xs text-muted-foreground">
                    {tab === 'mine'
                      ? 'Tip: filter includes employee fields, date, issue type, status, and remarks.'
                      : 'Server search matches name, employee code, and request ID. Use column headers to sort.'}
                  </p>

                  {tab === 'all' && (
                    <div className="flex flex-col gap-5">
                    <div className="flex flex-col gap-5 @xl:flex-row @xl:flex-wrap @xl:items-end @xl:justify-between">
                      <div
                        className="inline-flex min-w-0 flex-wrap gap-2 rounded-2xl border border-slate-200/80 bg-white p-1 shadow-inner dark:border-slate-700 dark:bg-slate-900/40"
                        role="group"
                        aria-label="Filter by status"
                      >
                        {STATUS_CHIPS.map(({ value, label }) => (
                          <button
                            key={value}
                            type="button"
                            onClick={() => setAllStatus(value)}
                            className={cn(
                              'rounded-xl px-4 py-2.5 text-sm font-semibold transition-all',
                              allStatus === value
                                ? 'bg-slate-900 text-white shadow-md dark:bg-white dark:text-slate-900'
                                : 'text-muted-foreground hover:bg-slate-50 hover:text-foreground dark:hover:bg-slate-800/80'
                            )}
                          >
                            {label}
                          </button>
                        ))}
                      </div>
                      <div className="flex w-full min-w-0 flex-col gap-4 @md:flex-row @md:flex-wrap @md:items-end @xl:w-auto @xl:justify-end">
                        <div className="w-full min-w-[10rem] @md:w-48">
                          <Label className="mb-1.5 block text-xs font-medium text-muted-foreground">Issue type</Label>
                          <Select value={allIssue} onValueChange={setAllIssue}>
                            <SelectTrigger className="h-10 rounded-lg text-[15px]">
                              <SelectValue placeholder="All" />
                            </SelectTrigger>
                            <SelectContent>
                              <SelectItem value="all">All issues</SelectItem>
                              <SelectItem value="missing_in">Missing Clock In</SelectItem>
                              <SelectItem value="missing_out">Missing Clock Out</SelectItem>
                              <SelectItem value="both">Both (Clock In and Clock Out)</SelectItem>
                            </SelectContent>
                          </Select>
                        </div>
                      </div>
                    </div>
                    {canSeeAll ? (
                      <BulkApproveToolbar
                        idPrefix="pf-bulk"
                        dateFrom={allFrom}
                        dateTo={allTo}
                        onDateFromChange={setAllFrom}
                        onDateToChange={setAllTo}
                        onApplyFilters={() => loadAll()}
                        applyingFilters={loadingAll}
                        onExportCsv={() => exportToCSV(filteredSorted)}
                        exportDisabled={filteredSorted.length === 0}
                        showBulkActions
                        remarks={bulkApproveRemarks}
                        onRemarksChange={setBulkApproveRemarks}
                        selectedCount={bulkSelection.effectiveSelectedCount}
                        selectAllMatching={bulkSelection.selectAllMatching}
                        pageSelectableCount={bulkSelection.pageCount}
                        totalMatchingCount={bulkSelection.totalCount}
                        showPageSelectAllBanner={bulkSelection.showPageSelectAllBanner}
                        pageAllSelected={bulkSelection.pageAllSelected}
                        onSelectAllMatching={bulkSelection.selectAllMatchingRecords}
                        onClearSelection={bulkSelection.clearSelection}
                        entityLabel="requests"
                        onApproveClick={() => setBulkConfirmOpen(true)}
                        approving={bulkApproving}
                        progress={bulkProgress}
                      />
                    ) : null}
                    </div>
                  )}

                  <div className="flex w-full min-w-0 flex-col gap-3 border-t border-border/40 pt-4 @sm:flex-row @sm:flex-wrap @sm:items-center @sm:justify-between">
                    <div className="flex flex-wrap items-center gap-3 text-sm text-muted-foreground">
                      <p>
                        <span className="font-semibold tabular-nums text-foreground">{filteredSorted.length}</span>
                        {filteredSorted.length === 1 ? ' request' : ' requests'}
                        {tab === 'mine' && mineSearch.trim() ? ' · filtered' : ''}
                      </p>
                    </div>
                    <div className="flex flex-wrap items-center gap-2">
                      <div className="flex w-fit rounded-lg border border-border/70 bg-muted/30 p-0.5 dark:bg-muted/20">
                        <Button
                          type="button"
                          variant={tableDensity === 'comfortable' ? 'secondary' : 'ghost'}
                          size="sm"
                          className="h-8 gap-1.5 rounded-md px-2.5 text-xs"
                          onClick={() => setTableDensity('comfortable')}
                          title="Comfortable row height"
                        >
                          <LayoutList className="size-3.5" />
                          Comfortable
                        </Button>
                        <Button
                          type="button"
                          variant={tableDensity === 'compact' ? 'secondary' : 'ghost'}
                          size="sm"
                          className="h-8 gap-1.5 rounded-md px-2.5 text-xs"
                          onClick={() => setTableDensity('compact')}
                          title="Compact"
                        >
                          Compact
                        </Button>
                      </div>
                      <DropdownMenu>
                        <DropdownMenuTrigger asChild>
                          <Button type="button" variant="outline" size="sm" className="h-10 gap-2 rounded-lg">
                            <Download className="size-4" />
                            Export
                            <ChevronDown className="size-3.5 opacity-60" aria-hidden />
                          </Button>
                        </DropdownMenuTrigger>
                        <DropdownMenuContent align="end" className="w-52">
                          <DropdownMenuItem
                            onClick={() => exportToCSV(filteredSorted)}
                            className="gap-2"
                          >
                            <Download className="size-4" />
                            Export CSV
                          </DropdownMenuItem>
                          <DropdownMenuItem onClick={() => exportToExcel(filteredSorted)} className="gap-2">
                            <FileSpreadsheet className="size-4" />
                            Export Excel
                          </DropdownMenuItem>
                          <DropdownMenuSeparator />
                          <DropdownMenuItem
                            onClick={() => {
                              toast({
                                title: 'Print',
                                description: 'Open a request’s details, then use your browser print dialog (Ctrl+P).',
                              })
                            }}
                            className="gap-2"
                          >
                            <Printer className="size-4" />
                            Print tips
                          </DropdownMenuItem>
                        </DropdownMenuContent>
                      </DropdownMenu>
                    </div>
                  </div>
                </div>
              </div>

              {filteredSorted.length === 0 && !loading ? (
                <div className="flex flex-col items-center justify-center px-6 py-20 text-center">
                  <div className="mb-6 flex size-24 items-center justify-center rounded-3xl border border-dashed border-slate-200 bg-slate-50 dark:border-slate-700 dark:bg-slate-900/40">
                    <Inbox className="size-12 text-slate-400" aria-hidden />
                  </div>
                  <div className="flex items-center gap-2 text-xl font-semibold tracking-tight text-slate-900 dark:text-slate-50">
                    <Sparkles className="size-6 text-amber-500" aria-hidden />
                    No requests match
                  </div>
                  <p className="mt-3 max-w-md text-sm leading-relaxed text-slate-600 dark:text-slate-400">
                    {tab === 'mine'
                      ? 'You have no correction requests yet. File one when you need to fix a missed punch.'
                      : 'Try widening the date range, clearing filters, or searching with a different keyword.'}
                  </p>
                  {tab === 'mine' && (
                    <Button
                      type="button"
                      className="mt-8 rounded-xl bg-black px-6 text-white shadow-md ring-1 ring-black/20 hover:bg-black/90 dark:bg-black dark:text-white dark:ring-white/15 dark:hover:bg-black/90"
                      onClick={openFile}
                    >
                      <Plus className="size-4" />
                      File correction
                    </Button>
                  )}
                </div>
              ) : (
                <>
                  <div className="space-y-3 p-3 md:hidden @sm:p-4">
                    {paginatedItems.map((item) => (
                      <CorrectionRequestMobileCard
                        key={item.id}
                        item={item}
                        loadDocuments={loadCorrectionDocuments}
                        employeeProfileTo={
                          canViewEmployeeProfile && item.user_id
                            ? hrPanelPath(hrBase, `employees/${item.user_id}`)
                            : null
                        }
                        showBulkCheckbox={tab === 'all' && canSeeAll}
                        bulkSelection={bulkSelection}
                        bulkApproving={bulkApproving}
                        showApprove={Boolean(item.actor_can_approve)}
                        showReject={Boolean(item.actor_can_reject)}
                        showDelete={Boolean(item.actor_can_delete)}
                        onView={openView}
                        onApprove={openApprove}
                        onReject={openReject}
                        onDelete={(row) => setDeleteDialog({ open: true, item: row })}
                      />
                    ))}
                  </div>

                  <div className="hidden w-full min-w-0 overflow-x-auto bg-card px-4 pb-8 pt-2 sm:px-6 md:block md:px-8">
                    <Table className="w-full min-w-[980px] table-fixed text-[12px]">
                      <TableHeader>
                        <TableRow className="border-b border-border/60 bg-muted/40 hover:bg-muted/40 dark:bg-muted/25 dark:hover:bg-muted/25">
                          {tab === 'all' && canSeeAll ? (
                            <TableHead className="w-[3%] px-1.5 py-2.5">
                              <Checkbox
                                checked={
                                  bulkSelection.headerCheckboxIndeterminate
                                    ? 'indeterminate'
                                    : bulkSelection.headerCheckboxChecked
                                }
                                disabled={pageBulkRows.length === 0 || bulkApproving}
                                onCheckedChange={bulkSelection.togglePageSelectAll}
                                aria-label="Select all pending attendance corrections on this page"
                              />
                            </TableHead>
                          ) : null}
                          <TableHead className="w-[12%] px-1.5 py-2.5">
                            <SortHead col="employee_name" label="Employee" />
                          </TableHead>
                          <TableHead className="w-[7%] px-1.5 py-2.5">
                            <SortHead col="date" label="Date" />
                          </TableHead>
                          <TableHead className="w-[4%] px-1.5 py-2.5 text-[10px] font-bold uppercase tracking-wide text-muted-foreground">
                            Day
                          </TableHead>
                          <TableHead className="w-[10%] px-2 py-2.5">
                            <SortHead col="issue_type" label="Issue type" />
                          </TableHead>
                          <TableHead className="w-[5.75rem] min-w-[5.75rem] px-2 py-2.5">
                            <span className="text-[10px] font-semibold uppercase tracking-wide text-muted-foreground">
                              Preview
                            </span>
                          </TableHead>
                          <TableHead className="w-[6.5rem] min-w-[6.5rem] px-2 py-2.5">
                            <SortHead col="time_in" label="Time in" />
                          </TableHead>
                          <TableHead className="w-[6.5rem] min-w-[6.5rem] px-2 py-2.5">
                            <SortHead col="time_out" label="Time out" />
                          </TableHead>
                          <TableHead className="w-[12%] px-1.5 py-2.5">
                            <SortHead col="review_status" label="Status" />
                          </TableHead>
                          <TableHead className="w-[12%] px-1.5 py-2.5">
                            <span className="text-[10px] font-semibold uppercase tracking-wide text-muted-foreground">
                              Approver
                            </span>
                          </TableHead>
                          <TableHead className="hidden w-[20%] min-w-[12rem] px-1.5 py-2.5 xl:table-cell">
                            <SortHead col="remarks" label="Remarks" />
                          </TableHead>
                          <TableHead className="hidden w-[8rem] max-w-[8rem] px-1.5 py-2.5 xl:table-cell">
                            <SortHead col="filed_at" label="Date filed" />
                          </TableHead>
                          <TableHead className="w-[12%] px-1.5 py-2.5 text-right">
                            <span className="text-[10px] font-semibold uppercase tracking-wide text-muted-foreground">
                              Actions
                            </span>
                          </TableHead>
                        </TableRow>
                      </TableHeader>
                      <TableBody>
                        {paginatedItems.map((item, rowIdx) => {
                          const employeeProfileTo =
                            canViewEmployeeProfile && item.user_id
                              ? hrPanelPath(hrBase, `employees/${item.user_id}`)
                              : null
                          const empName = item.employee_name || item.requested_by_name || '—'
                          const empImg = item.employee_profile_image_url || item.requested_by_profile_image_url
                          const empRoleLabel = item.employee_role_label ?? item.requested_by_role_label
                          const empHrRole = item.employee_hr_role ?? item.requested_by_hr_role
                          const tIn = item.requested_time_in ?? item.time_in
                          const tOut = item.requested_time_out ?? item.time_out
                          return (
                            <TableRow
                              key={item.id}
                              className={cn(
                                'border-b border-border/50 text-[12px] leading-snug transition-colors',
                                'hover:bg-muted/25 [&>td]:align-middle',
                                rowIdx % 2 === 1 ? 'bg-card' : 'bg-muted/20 dark:bg-muted/10'
                              )}
                            >
                              {tab === 'all' && canSeeAll ? (
                                <TableCell className={cn('align-middle', cellPad)}>
                                  <Checkbox
                                    checked={bulkSelection.isRowSelected(item)}
                                    disabled={item.status !== 'pending' || !item.actor_can_approve || bulkApproving}
                                    onCheckedChange={() => bulkSelection.toggleRow(item)}
                                    aria-label={`Select attendance correction #${item.id}`}
                                  />
                                </TableCell>
                              ) : null}
                              <TableCell className={cn('align-middle', cellPad)}>
                                <EmployeeAvatarNameRoleCell
                                  name={empName}
                                  imageUrl={empImg}
                                  profileTo={employeeProfileTo}
                                  compact={tableDensity === 'compact'}
                                  roleLabel={empRoleLabel}
                                  hrRole={empHrRole}
                                />
                              </TableCell>
                              <TableCell className={cn('align-middle tabular-nums text-foreground', cellPad)}>
                                {item.date ? formatTableDate(`${item.date}T12:00:00`) : '—'}
                              </TableCell>
                              <TableCell className={cn('align-middle text-foreground', cellPad)}>
                                {formatDayName(item.date, item.day_name)}
                              </TableCell>
                              <TableCell className={cn('max-w-0 overflow-hidden align-middle px-2!', cellPad)}>
                                <IssueTypeCell issueType={item.issue_type} />
                              </TableCell>
                              <TableCell
                                className={cn(
                                  'w-[5.75rem] min-w-[5.75rem] overflow-hidden align-middle px-2! py-2!',
                                  cellPad,
                                )}
                                onClick={(e) => e.stopPropagation()}
                              >
                                <CorrectionReasonPreviewCell item={item} loadDocuments={loadCorrectionDocuments} />
                              </TableCell>
                              <TableCell className={cn('w-[6.5rem] min-w-[6.5rem] align-middle px-2!', cellPad)}>
                                <TimeCell iso={tIn} />
                              </TableCell>
                              <TableCell className={cn('w-[6.5rem] min-w-[6.5rem] align-middle px-2!', cellPad)}>
                                <TimeCell iso={tOut} />
                              </TableCell>
                              <TableCell className={cn('max-w-[12rem] align-middle', cellPad)}>
                                <ReviewStatusTableBadge item={item} showApprover={false} />
                              </TableCell>
                              <TableCell className={cn('min-w-0 align-middle', cellPad)}>
                                <ApproverAvatarNameCell {...approverFromRequestRow(item)} />
                              </TableCell>
                              <TableCell
                                className={cn('hidden min-w-0 align-middle xl:table-cell', cellPad)}
                                onClick={(e) => e.stopPropagation()}
                              >
                                <RemarksPreviewCell text={item.remarks} />
                              </TableCell>
                              <TableCell
                                className={cn(
                                  'hidden w-[8rem] max-w-[8rem] align-middle whitespace-nowrap text-[11px] tabular-nums text-foreground xl:table-cell',
                                  cellPad
                                )}
                              >
                                {item.filed_at ? formatTableDateTimeShort(item.filed_at) : '—'}
                              </TableCell>
                              <TableCell className={cn('text-right align-middle', cellPad)}>
                                <AdminDataTableActions
                                  dense
                                  onView={() => openView(item)}
                                  showApprove={Boolean(item.actor_can_approve)}
                                  onApprove={() => openApprove(item)}
                                  showReject={Boolean(item.actor_can_reject)}
                                  onReject={() => openReject(item)}
                                  showDelete={Boolean(item.actor_can_delete)}
                                  onDelete={() => setDeleteDialog({ open: true, item })}
                                />
                              </TableCell>
                            </TableRow>
                          )
                        })}
                      </TableBody>
                    </Table>
                  </div>
                  {totalPages > 1 && (
                    <div className="flex items-center justify-between border-t border-border/40 px-4 pb-6 pt-5 @sm:px-6 md:px-8">
                      <div className="text-sm tabular-nums text-muted-foreground">
                        Page {currentPage} of {totalPages}
                      </div>
                      <div className="flex gap-2">
                        <Button
                          type="button"
                          variant="outline"
                          size="sm"
                          className="rounded-lg"
                          onClick={() => setCurrentPage((p) => Math.max(1, p - 1))}
                          disabled={currentPage === 1}
                        >
                          Previous
                        </Button>
                        <Button
                          type="button"
                          variant="outline"
                          size="sm"
                          className="rounded-lg"
                          onClick={() => setCurrentPage((p) => Math.min(totalPages, p + 1))}
                          disabled={currentPage === totalPages}
                        >
                          Next
                        </Button>
                      </div>
                    </div>
                  )}
                </>
              )}
            </AnimatedSection>
          )}
        </CardContent>
      </Card>
    </Motion.div>

      <Dialog
        open={viewOpen}
        onOpenChange={(open) => {
          setViewOpen(open)
          if (!open) {
            detailAbortRef.current?.abort()
            setSelectedItem(null)
            setSelectedLoading(false)
            clearRequestReviewSearchParams(setSearchParams)
          }
        }}
      >
        <DialogContent
          showCloseButton
          closeButtonClassName="right-3 top-3 size-9 rounded-lg border-border/80 bg-card/95 text-foreground shadow-md hover:bg-muted sm:right-4 sm:top-4 sm:size-10 dark:border-white/10 dark:bg-card"
          innerClassName={corrViewModalInnerClass}
          className={corrViewModalShellClass}
        >
          <DialogHeader className="sr-only">
            <DialogTitle>Correction request details</DialogTitle>
            <DialogDescription>Approval chain, attendance, and approval history.</DialogDescription>
          </DialogHeader>
          {selectedLoading && !selectedItem ? (
            <div className="min-h-[18rem] px-4 py-6 sm:min-h-[28rem] sm:px-7 sm:py-8">
              <p className="text-sm font-medium text-muted-foreground">Loading request details…</p>
              <div className="h-4 w-44 animate-pulse rounded bg-muted" />
              <div className="mt-5 h-10 w-28 animate-pulse rounded bg-muted" />
              <div className="mt-8 space-y-3">
                {Array.from({ length: 9 }).map((_, i) => (
                  <div key={i} className="h-5 animate-pulse rounded bg-muted" />
                ))}
              </div>
            </div>
          ) : null}
          {selectedItem && (
            <>
              <div className="shrink-0 border-b border-border/70 bg-card px-4 pb-4 pt-4 text-left dark:border-white/10 sm:px-7 sm:pb-6 sm:pt-7">
                <div className="space-y-3 pr-10 sm:space-y-4 sm:pr-12">
                  <p className="text-[10px] font-black uppercase tracking-[0.18em] text-brand sm:text-[11px] sm:tracking-[0.22em]">
                    Correction request
                  </p>
                  <div className="flex flex-wrap items-center gap-2.5 sm:gap-3">
                    <span className="font-mono text-2xl font-black leading-none tracking-tight text-foreground sm:text-4xl">
                      #{selectedItem.id}
                    </span>
                    {selectedLoading ? <Loader2 className="size-4 animate-spin text-muted-foreground sm:size-5" aria-hidden /> : null}
                    <Badge
                      className={cn(
                        'rounded-full px-2.5 py-1 text-xs font-bold sm:px-3.5 sm:py-1.5 sm:text-sm',
                        statusBadgeClass(selectedItem.display_status)
                      )}
                    >
                      {selectedItem.display_status || '—'}
                    </Badge>
                  </div>
                  <p className="text-xs leading-relaxed text-muted-foreground sm:text-sm">
                    Review summary, attendance times, approval chain, and history below.
                  </p>
                </div>
              </div>
              <div className={corrViewModalBodyClass}>
                  <CorrectionDetailSection icon={CalendarDays} title="Summary">
                    <div className="mb-3 rounded-xl border border-border/60 bg-muted/20 p-3 sm:mb-4 sm:p-4 dark:bg-muted/10">
                      <EmployeeAvatarNameRoleCell
                        name={selectedItem.employee_name || selectedItem.requested_by_name || 'Employee'}
                        imageUrl={selectedItem.employee_profile_image_url || selectedItem.requested_by_profile_image_url}
                        roleLabel={selectedItem.employee_role_label ?? selectedItem.requested_by_role_label}
                        hrRole={selectedItem.employee_hr_role ?? selectedItem.requested_by_hr_role}
                      />
                    </div>
                    <dl className={corrViewDetailDlClass}>
                      <dt className={corrViewDetailDtClass}>Attendance date</dt>
                      <dd className="break-words font-bold tabular-nums text-foreground">{formatDetailDate(selectedItem.date)}</dd>
                      <dt className={corrViewDetailDtClass}>Day</dt>
                      <dd className="font-bold text-foreground">{formatDayName(selectedItem.date, selectedItem.day_name)}</dd>
                      <dt className={corrViewDetailDtClass}>Issue type</dt>
                      <dd>
                        <Badge variant="outline" className="rounded-full border-brand/25 bg-brand/10 px-3 py-1 font-bold text-brand dark:border-brand/30 dark:bg-brand/15">
                          {issueLabel(selectedItem.issue_type)}
                        </Badge>
                      </dd>
                      <dt className={corrViewDetailDtClass}>Requested time start</dt>
                      <dd className="font-mono font-medium tabular-nums text-foreground">
                        {formatTimeOnly(selectedItem.requested_time_in ?? selectedItem.time_in)}
                      </dd>
                      <dt className={corrViewDetailDtClass}>Requested time end</dt>
                      <dd className="font-mono font-medium tabular-nums text-foreground">
                        {formatTimeOnly(selectedItem.requested_time_out ?? selectedItem.time_out)}
                      </dd>
                      <dt className={corrViewDetailDtClass}>Last action</dt>
                      <dd className="break-words font-medium leading-relaxed text-foreground">{selectedItem.last_action_label || '—'}</dd>
                      {tab === 'all' ? (
                        <>
                          <dt className={corrViewDetailDtClass}>Requested by</dt>
                          <dd className="break-words font-bold text-foreground">{selectedItem.requested_by_name || '—'}</dd>
                        </>
                      ) : null}
                      <dt className={corrViewDetailDtClass}>Filed</dt>
                      <dd className="break-words tabular-nums text-foreground">{formatDateTime(selectedItem.filed_at)}</dd>
                      <dt className={corrViewDetailDtClass}>Last updated</dt>
                      <dd className="break-words tabular-nums text-foreground">{formatDateTime(selectedItem.last_updated)}</dd>
                    </dl>
                  </CorrectionDetailSection>

                  {selectedItem.attendance_logs_synced_at ? (
                    <div
                      role="status"
                      className="rounded-xl border border-brand/20 bg-brand/10 px-4 py-3 text-sm text-foreground shadow-sm sm:px-5 sm:py-4 dark:border-brand/25 dark:bg-brand/15"
                    >
                      <p className="flex items-center gap-2 font-black text-brand">
                        <Info className="size-5 shrink-0" aria-hidden />
                        Applied to attendance
                      </p>
                      <p className="mt-2 leading-relaxed">
                        Corrected times were written to this employee&apos;s attendance logs on{' '}
                        {formatDateTime(selectedItem.attendance_logs_synced_at)}
                        {selectedItem.attendance_logs_synced_by_name
                          ? ` by ${selectedItem.attendance_logs_synced_by_name}`
                          : ''}
                        . The Attendance module reflects these punches.
                      </p>
                    </div>
                  ) : null}

                  <CorrectionDetailSection icon={Clock} title="Attendance times">
                    <AttendanceTimesHero timeIn={selectedItem.time_in} timeOut={selectedItem.time_out} />
                  </CorrectionDetailSection>

                  {selectedItem.remarks ? (
                    <CorrectionDetailSection icon={MessageSquareText} title="Requester remarks">
                      <p className="whitespace-pre-wrap text-sm leading-relaxed text-foreground">{selectedItem.remarks}</p>
                    </CorrectionDetailSection>
                  ) : null}

                  {Array.isArray(selectedItem.documents) && selectedItem.documents.length > 0 ? (
                    <CorrectionDetailSection icon={FileText} title="Supporting documents">
                      <ul className="flex flex-col gap-2">
                        {selectedItem.documents.map((doc, i) => (
                          <li key={doc.url || i}>
                            <a
                              href={profileImageUrl(doc.url) || doc.url}
                              target="_blank"
                              rel="noreferrer"
                              className="inline-flex items-center gap-2 text-sm font-semibold text-primary hover:underline"
                            >
                              <FileText className="size-4" aria-hidden />
                              {doc.filename || `Document ${i + 1}`}
                            </a>
                          </li>
                        ))}
                      </ul>
                    </CorrectionDetailSection>
                  ) : null}

                  {selectedItem.hr_wait_message ? (
                    <div
                      role="status"
                      className="rounded-xl border border-amber-500/45 bg-amber-500/[0.12] px-4 py-3 text-sm text-amber-950 dark:border-amber-500/35 dark:bg-amber-950/25 dark:text-amber-100"
                    >
                      {selectedItem.hr_wait_message}
                    </div>
                  ) : null}

                  {!selectedItem.actor_can_approve && selectedItem.actor_approval_block_reason ? (
                    <div
                      role="status"
                      className="rounded-xl border border-slate-300 bg-muted/40 px-4 py-3 text-sm text-muted-foreground dark:border-white/10 dark:bg-muted/20"
                    >
                      {selectedItem.actor_approval_block_reason}
                    </div>
                  ) : null}

                  {selectedItem.actor_can_add_hr_note ? (
                    <CorrectionDetailSection icon={MessageSquareText} title="HR internal remark">
                      <p className="mb-3 text-xs text-muted-foreground">
                        Does not change workflow — stored in the audit trail only.
                      </p>
                      <Textarea
                        value={hrNoteText}
                        onChange={(e) => setHrNoteText(e.target.value)}
                        rows={3}
                        placeholder="Optional note while waiting on prior approvers…"
                        className="mb-2 rounded-xl border-border/80 bg-background/70 dark:border-white/10 dark:bg-background/35"
                      />
                      <Button
                        type="button"
                        size="sm"
                        variant="secondary"
                        disabled={hrNoteSubmitting || !hrNoteText.trim()}
                        onClick={submitHrNote}
                      >
                        {hrNoteSubmitting ? <Loader2 className="size-4 animate-spin" /> : 'Save remark'}
                      </Button>
                    </CorrectionDetailSection>
                  ) : null}

                  <CorrectionApprovalChain steps={selectedItem.approval_progress} />
                  <CorrectionHistoryTimeline history={selectedItem.approval_history} />

                  {selectedItem.rejection_note ? (
                    <section className="rounded-lg border border-destructive/30 bg-destructive/[0.06] p-4 sm:rounded-xl sm:p-5 dark:border-destructive/25 dark:bg-destructive/10">
                      <h3 className="mb-2 text-[11px] font-semibold uppercase tracking-[0.12em] text-destructive">
                        Rejection reason
                      </h3>
                      <p className="whitespace-pre-wrap text-sm leading-relaxed text-foreground">{selectedItem.rejection_note}</p>
                    </section>
                  ) : null}
              </div>
              <div className="mt-auto flex shrink-0 flex-col-reverse gap-3 border-t border-border/70 bg-card px-4 py-4 dark:border-white/10 sm:flex-row sm:flex-wrap sm:items-center sm:justify-between sm:px-7 sm:py-5">
                <p className="hidden text-xs text-muted-foreground sm:block">
                  <kbd className="rounded border border-border bg-background px-1 font-mono text-[10px]">Esc</kbd> to close
                </p>
                <div className="flex w-full flex-col gap-2 sm:w-auto sm:flex-row sm:flex-wrap sm:items-center sm:justify-end">
                  {selectedItem.actor_can_approve ? (
                    <Button
                      type="button"
                      className="w-full gap-2 bg-gradient-to-r from-orange-500 to-orange-600 text-white hover:from-orange-600 hover:to-orange-700 sm:w-auto"
                      onClick={() => {
                        setViewOpen(false)
                        openApprove(selectedItem)
                      }}
                    >
                      <CheckCircle2 className="size-4" />
                      Approve
                    </Button>
                  ) : null}
                  {selectedItem.actor_can_reject ? (
                    <Button
                      type="button"
                      variant="outline"
                      className="w-full gap-2 border-destructive/40 text-destructive hover:bg-destructive/10 hover:text-destructive sm:w-auto"
                      onClick={() => {
                        setViewOpen(false)
                        openReject(selectedItem)
                      }}
                    >
                      <XCircle className="size-4" />
                      Reject
                    </Button>
                  ) : null}
                  {selectedItem.actor_can_delete ? (
                    <Button type="button" variant="destructive" className="w-full sm:w-auto" onClick={() => setDeleteDialog({ open: true, item: selectedItem })}>
                      <Trash2 className="size-4" />
                      Delete
                    </Button>
                  ) : null}
                  <Button
                    type="button"
                    variant="outline"
                    className="w-full min-w-0 rounded-lg border-brand/70 bg-card px-6 font-bold text-brand hover:bg-brand/10 hover:text-brand sm:min-w-24 sm:w-auto dark:border-brand/55 dark:bg-card"
                    onClick={() => setViewOpen(false)}
                  >
                    Close
                  </Button>
                </div>
              </div>
            </>
          )}
        </DialogContent>
      </Dialog>

      <BulkApproveConfirmDialog
        open={bulkConfirmOpen}
        onOpenChange={setBulkConfirmOpen}
        selectedCount={bulkSelection.effectiveSelectedCount}
        selectAllMatching={bulkSelection.selectAllMatching}
        remarks={bulkApproveRemarks}
        onConfirm={submitBulkApprove}
        loading={bulkApproving}
        entityLabel="attendance corrections"
      />

      <BulkApprovalSummaryDialog
        open={bulkSummaryOpen}
        onOpenChange={setBulkSummaryOpen}
        title="Bulk correction approval"
        summary={bulkSummary}
      />

      <Dialog open={approveOpen} onOpenChange={setApproveOpen}>
        <DialogContent className="max-w-md rounded-2xl border-border bg-card">
          <DialogHeader className="space-y-2">
            <DialogTitle>Approve request</DialogTitle>
            <DialogDescription>Optional remarks are stored in the audit trail.</DialogDescription>
          </DialogHeader>
          <div className="space-y-3 py-2">
            <div className="space-y-1.5">
              <Label htmlFor="approve-remarks">Remarks</Label>
              <Textarea
                id="approve-remarks"
                value={approveNotes}
                onChange={(e) => setApproveNotes(e.target.value)}
                rows={3}
                placeholder="Notes for auditors…"
              />
            </div>
          </div>
          <DialogFooter className="gap-2">
            <Button type="button" variant="outline" onClick={() => setApproveOpen(false)}>
              Cancel
            </Button>
            <Button type="button" className="bg-gradient-to-r from-orange-500 to-orange-600 text-white hover:from-orange-600 hover:to-orange-700" onClick={submitApprove} disabled={submitting}>
              {submitting ? <Loader2 className="size-4 animate-spin" /> : 'Approve'}
            </Button>
          </DialogFooter>
        </DialogContent>
      </Dialog>

      <Dialog open={rejectOpen} onOpenChange={setRejectOpen}>
        <DialogContent className="max-w-md rounded-2xl border-border bg-card">
          <DialogHeader className="space-y-2">
            <DialogTitle>Reject request</DialogTitle>
            <DialogDescription>Provide a reason for rejection (required).</DialogDescription>
          </DialogHeader>
          <div className="space-y-3 py-2">
            <div className="space-y-1.5">
              <Label htmlFor="reject-note">Rejection remarks *</Label>
              <Textarea
                id="reject-note"
                value={rejectionNote}
                onChange={(e) => setRejectionNote(e.target.value)}
                rows={3}
                placeholder="Explain why this request is rejected…"
              />
            </div>
          </div>
          <DialogFooter className="gap-2">
            <Button type="button" variant="outline" onClick={() => setRejectOpen(false)}>
              Cancel
            </Button>
            <Button type="button" variant="destructive" onClick={submitReject} disabled={submitting}>
              {submitting ? <Loader2 className="size-4 animate-spin" /> : 'Reject'}
            </Button>
          </DialogFooter>
        </DialogContent>
      </Dialog>

      <Dialog open={fileOpen} onOpenChange={handleFileOpenChange}>
        <DialogContent
          pinFooter
          showCloseButton
          closeButtonClassName="right-3 top-3 size-9 rounded-lg border-border/80 bg-card/95 text-foreground shadow-md hover:bg-muted sm:right-4 sm:top-4 sm:size-10"
          innerClassName={corrViewModalInnerClass}
          className={CORR_FILE_MODAL_SHELL_CLASS}
          {...corrFileDialogContentProps()}
        >
          <div className={CORR_FILE_MODAL_SCROLL_CLASS}>
            <DialogHeader className="border-b border-border/70 px-4 pb-4 pt-4 text-left sm:px-7 sm:pb-5 sm:pt-7">
              <div className="flex flex-col gap-3 pr-10 sm:flex-row sm:items-start sm:gap-4 sm:pr-12">
                <div className="flex size-11 shrink-0 items-center justify-center rounded-2xl bg-muted ring-1 ring-border sm:size-14">
                  <FileText className="size-5 text-brand sm:size-6" aria-hidden />
                </div>
                <div className="min-w-0 space-y-1.5">
                  <p className="text-[10px] font-black uppercase tracking-[0.18em] text-brand sm:text-[11px] sm:tracking-[0.2em]">
                    Attendance correction
                  </p>
                  <DialogTitle className="text-xl font-black tracking-tight text-foreground sm:text-2xl">
                    File correction request
                  </DialogTitle>
                  <DialogDescription className="text-sm leading-relaxed text-muted-foreground">
                    Choose the date and issue type. Remarks and at least one supporting document are required.
                  </DialogDescription>
                </div>
              </div>
            </DialogHeader>
            <div className="space-y-4 px-4 py-4 sm:space-y-5 sm:px-7 sm:py-6">
              {canSeeAll ? (
                <div className="space-y-2">
                  <Label htmlFor="file-employee" className="text-sm font-bold text-foreground">
                    Employee <span className="text-destructive">*</span>
                  </Label>
                  <div className="flex flex-col gap-2 sm:flex-row sm:items-stretch">
                    <div className="min-w-0 flex-1">
                      <Select value={fileEmployeeId} onValueChange={setFileEmployeeId}>
                        <SelectTrigger id="file-employee" className={corrFileFieldClass}>
                          <SelectValue placeholder={fileEmployeesLoading ? 'Loading employees...' : 'Select employee'} />
                        </SelectTrigger>
                        <SelectContent>
                          {fileEmployeeOptions.map((employee) => (
                            <SelectItem key={employee.id} value={String(employee.id)}>
                              {employee.name || employee.email || `Employee #${employee.id}`}
                            </SelectItem>
                          ))}
                        </SelectContent>
                      </Select>
                    </div>
                    <Button
                      type="button"
                      variant="outline"
                      className="h-11 w-full shrink-0 rounded-xl border-brand/40 bg-background px-4 text-sm font-bold text-brand hover:bg-brand/10 hover:text-brand sm:h-[3.25rem] sm:w-auto"
                      onClick={handleFileForMyself}
                    >
                      File for Myself
                    </Button>
                  </div>
                  <p className="text-xs leading-relaxed text-muted-foreground">
                    Select the employee whose attendance needs correction.
                  </p>
                </div>
              ) : null}
              <div className="space-y-2">
                <Label htmlFor="file-date" className="text-sm font-bold text-foreground">
                  Attendance date <span className="text-destructive">*</span>
                </Label>
                <Input
                  id="file-date"
                  type="date"
                  className={corrFileFieldClass}
                  value={fileDate}
                  onChange={(e) => setFileDate(e.target.value)}
                  max={new Date().toISOString().split('T')[0]}
                />
                <p className="text-xs leading-relaxed text-muted-foreground">
                  Select the date of the attendance record you want to correct.
                </p>
              </div>
              <div className="space-y-2">
                <Label htmlFor="file-issue" className="text-sm font-bold text-foreground">
                  Issue type <span className="text-destructive">*</span>
                </Label>
                <Select modal={false} value={fileIssueKind} onValueChange={handleFileIssueKindChange}>
                  <SelectTrigger id="file-issue" className={cn(corrFileFieldClass, 'w-full')}>
                    <div className="flex min-w-0 items-center gap-2.5">
                      <Clock className="size-4 shrink-0 text-brand sm:size-5" aria-hidden />
                      <SelectValue />
                    </div>
                  </SelectTrigger>
                  <SelectContent>
                    {ISSUE_KIND_OPTIONS.map((o) => (
                      <SelectItem key={o.value} value={o.value}>
                        {o.label}
                      </SelectItem>
                    ))}
                  </SelectContent>
                </Select>
                <p className="text-xs leading-relaxed text-muted-foreground">
                  Choose the type of correction you&apos;re requesting.
                </p>
              </div>
              <AttendanceDetailNotice
                detail={attendanceDetail}
                loading={attendanceDetailLoading}
                error={attendanceDetailError}
              />
              <div
                className={cn(
                  'grid gap-4',
                  showFileTimeIn && showFileTimeOut ? 'grid-cols-1 sm:grid-cols-2' : 'grid-cols-1'
                )}
              >
                {showFileTimeIn && (
                  <div key="file-time-in" className="space-y-2">
                    <Label htmlFor="file-time-in" className="text-sm font-bold text-foreground">
                      Actual clock in time <span className="text-destructive">*</span>
                    </Label>
                    <Input
                      id="file-time-in"
                      type="time"
                      step={60}
                      className={corrFileFieldClass}
                      value={fileTimeIn}
                      onChange={(e) => setFileTimeIn(e.target.value)}
                    />
                    {fileTimeIn ? (
                      <p className="text-sm font-semibold tabular-nums text-foreground" aria-live="polite">
                        {formatTimeInputHint(fileTimeIn)}
                      </p>
                    ) : null}
                    <p className="text-xs leading-relaxed text-muted-foreground">
                      Enter the actual time you clocked in (12-hour time shown above).
                    </p>
                  </div>
                )}
                {showFileTimeOut && (
                  <div key="file-time-out" className="space-y-2">
                    <Label htmlFor="file-time-out" className="text-sm font-bold text-foreground">
                      Actual clock out time <span className="text-destructive">*</span>
                    </Label>
                    <Input
                      id="file-time-out"
                      type="time"
                      step={60}
                      className={corrFileFieldClass}
                      value={fileTimeOut}
                      onChange={(e) => setFileTimeOut(e.target.value)}
                    />
                    {fileTimeOut ? (
                      <p className="text-sm font-semibold tabular-nums text-foreground" aria-live="polite">
                        {formatTimeInputHint(fileTimeOut)}
                      </p>
                    ) : null}
                    <p className="text-xs leading-relaxed text-muted-foreground">
                      Enter the actual time you clocked out (12-hour time shown above).
                    </p>
                  </div>
                )}
              </div>
              <div className="space-y-2">
                <Label htmlFor="file-remarks" className="text-sm font-bold text-foreground">
                  Remarks <span className="text-destructive">*</span>
                </Label>
                <Textarea
                  id="file-remarks"
                  value={fileRemarks}
                  onChange={(e) => setFileRemarks(e.target.value.slice(0, 500))}
                  rows={4}
                  maxLength={500}
                  className="min-h-[7rem] w-full resize-y rounded-xl border-input bg-background p-3 text-base text-foreground shadow-sm placeholder:text-muted-foreground sm:min-h-[8.5rem] sm:p-4"
                  placeholder="Describe what happened and what correction you need…"
                  required
                />
                <div className="flex flex-col gap-1 sm:flex-row sm:items-start sm:justify-between sm:gap-3">
                  <p className="text-xs leading-relaxed text-muted-foreground">
                    Provide details to help your approver understand the request.
                  </p>
                  <span className="shrink-0 text-xs font-medium tabular-nums text-muted-foreground">
                    {fileRemarks.length} / 500
                  </span>
                </div>
              </div>
              <div id="file-supporting-docs">
                <PresenceFilingReasonFields
                  attachments={fileAttachments}
                  onAttachmentsChange={setFileAttachments}
                  required
                />
              </div>
            </div>
          </div>
          <DialogFooter className="relative z-10 mt-auto flex shrink-0 flex-col-reverse gap-2 border-t border-border bg-card px-4 py-4 sm:flex-row sm:justify-end sm:gap-3 sm:px-7 sm:py-5">
            <Button
              type="button"
              variant="outline"
              className="h-11 w-full rounded-xl border-border bg-background px-6 text-base font-semibold text-foreground shadow-sm hover:bg-muted sm:h-12 sm:w-auto"
              onClick={() => handleFileOpenChange(false)}
            >
              Cancel
            </Button>
            <Button
              type="button"
              className="h-11 w-full gap-2 rounded-xl bg-gradient-to-r from-orange-500 to-orange-600 px-7 text-base font-bold text-white shadow-[0_18px_32px_-20px_rgba(234,88,12,0.95)] ring-1 ring-orange-500/20 hover:from-orange-600 hover:to-orange-700 sm:h-12 sm:w-auto"
              onClick={submitFile}
              disabled={submitting}
            >
              {submitting ? <Loader2 className="size-4 animate-spin" /> : 'Submit request'}
              {!submitting ? <Send className="size-4" aria-hidden /> : null}
            </Button>
          </DialogFooter>
        </DialogContent>
      </Dialog>

      <Dialog open={deleteDialog.open} onOpenChange={(open) => !open && setDeleteDialog({ open: false, item: null })}>
        <DialogContent className="max-w-md rounded-2xl border-border bg-card">
          <div className="px-1">
            <DialogHeader>
              <DialogTitle>Delete correction request</DialogTitle>
              <DialogDescription>Are you sure you want to delete this request?</DialogDescription>
            </DialogHeader>
          </div>
          <DialogFooter>
            <Button type="button" variant="outline" onClick={() => setDeleteDialog({ open: false, item: null })} disabled={deleteSubmitting}>
              Cancel
            </Button>
            <Button type="button" variant="destructive" onClick={submitDelete} disabled={deleteSubmitting}>
              {deleteSubmitting ? <Loader2 className="size-4 animate-spin" /> : <Trash2 className="size-4" />}
              Delete
            </Button>
          </DialogFooter>
        </DialogContent>
      </Dialog>
    </>
  )
}
