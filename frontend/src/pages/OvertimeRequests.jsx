import { useCallback, useEffect, useLayoutEffect, useMemo, useRef, useState } from 'react'
import { motion as Motion } from 'framer-motion'
import {
  AlertTriangle,
  ArrowRight,
  Calendar,
  CalendarDays,
  CheckCircle2,
  ChevronLeft,
  ChevronRight,
  Clock,
  ExternalLink,
  Eye,
  FileDown,
  FileText,
  Info,
  Loader2,
  Pencil,
  Plus,
  RefreshCw,
  Timer,
  Trash2,
  X,
  XCircle,
  Inbox,
  Sparkles,
} from 'lucide-react'
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card'
import { Button } from '@/components/ui/button'
import { Badge } from '@/components/ui/badge'
import { Input } from '@/components/ui/input'
import { Label } from '@/components/ui/label'
import { Textarea } from '@/components/ui/textarea'
import { Checkbox } from '@/components/ui/checkbox'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select'
import { cn } from '@/lib/utils'
import {
  requestModuleActionsColClass,
  requestModuleActionsTdClass,
  requestModuleActionsThClass,
  requestModuleActionsThPlainClass,
  requestModuleActionsTdPlainClass,
  requestModuleDateFiledColClass,
  requestModuleApproverColClass,
  requestModuleApproverThPlainClass,
  requestModuleApproverTdPlainClass,
  requestModuleDateFiledThPlainClass,
  requestModuleDateFiledTdPlainClass,
  requestModuleOtStatusCellClass,
  requestModuleOtStatusColClass,
  requestModuleOtAdminOptionalColClass,
  requestModuleOtAdminTableScrollClass,
  requestModuleOtDateColClass,
  requestModuleOtTimeRangeColClass,
  requestModuleOtDateCellClass,
  requestModuleOtTimeRangeCellClass,
  requestModuleActionsWrapRowClass,
  requestModuleCompactButtonClass,
  requestModuleHeadRowClass,
  requestModuleRowClass,
  overtimeAdminTableClass,
  overtimeEmployeeTableClass,
  requestModuleTdClass,
  requestModuleTdMutedClass,
  requestModuleThClass,
  requestModuleThRightClass,
  requestModuleTableScrollWrapClass,
} from '@/lib/requestModuleTable'
import { useToast } from '@/components/ui/use-toast'
import { useAuth } from '@/contexts/AuthContext'
import { useHrBasePath } from '@/contexts/useHrBasePath'
import { Link, useLocation, useSearchParams } from 'react-router-dom'
import { hrPanelPath } from '@/lib/hrRoutes'
import { normalizeApprovalHeadTitle, sanitizeApprovalDisplayText } from '@/lib/approvalText'
import {
  CorrectionReasonPreviewCell,
  RemarksPreviewCell,
} from '@/components/presenceFiling/CorrectionTableCells'
import OvertimeStatusBadge from '@/components/overtime/OvertimeStatusBadge'
import ApproverAvatarNameCell, {
  approverFromApprovalProgress,
  approverFromRequestRow,
} from '@/components/approvals/ApproverAvatarNameCell'
import { formatHHmmTo12h, toHhMm, toTimeInputValue } from '@/lib/timeFormat'
import { AgcBrandLogo } from '@/components/AgcBrandLogo'
import {
  Dialog,
  DialogContent,
  DialogDescription,
  DialogFooter,
  DialogHeader,
  DialogTitle,
} from '@/components/ui/dialog'
import {
  Table,
  TableBody,
  TableCell,
  TableHead,
  TableHeader,
  TableRow,
} from '@/components/ui/table'
import { Avatar, AvatarFallback, AvatarImage } from '@/components/ui/avatar'
import {
  createMyOvertimeRequest,
  cancelMyOvertimeRequest,
  getMyOrganizationAssignments,
  getMyOvertimeRequestContext,
  getMyOvertimeRequests,
  getAllMyOvertimeRequestsInRange,
  getMyOvertimeDetail,
  getMyAttendanceSummary,
  updateMyOvertimeRequest,
  getAdminOvertime,
  getAdminOvertimeDetail,
  getAdminOvertimeCounts,
  updateAdminOvertimeStatus,
  bulkApproveAdminOvertime,
  bulkApproveAdminOvertimePreview,
  getOvertimeBulkProgress,
  deleteAdminOvertimeRequest,
  exportAdminOvertimeCsv,
} from '@/api'
import {
  ADMIN_FORM_DIALOG_BODY_CLASS,
  ADMIN_FORM_DIALOG_DESC_CLASS,
  ADMIN_FORM_DIALOG_FOOTER_CLASS,
  ADMIN_FORM_DIALOG_HEADER_INNER_CLASS,
  ADMIN_FORM_DIALOG_HEADER_WRAP_CLASS,
  ADMIN_FORM_DIALOG_MAX_W_LG,
  ADMIN_FORM_DIALOG_PRIMARY_BUTTON_CLASS,
  ADMIN_FORM_DIALOG_TITLE_CLASS,
  adminFormDialogContentClass,
} from '@/lib/adminFormDialogStyles'
import { AnimatedSection } from '@/components/ui/AnimatedSection'
import { AdminDataTableActions } from '@/components/admin/AdminDataTableActions'
import PresenceFilingSupportingDocumentsField from '@/components/presenceFiling/PresenceFilingSupportingDocumentsField'
import { BulkApprovalSummaryDialog } from '@/components/admin/BulkApprovalSummaryDialog'
import { BulkApproveToolbar } from '@/components/admin/BulkApproveToolbar'
import { BulkApproveConfirmDialog } from '@/components/admin/BulkApproveConfirmDialog'
import { useBulkApprovalSelection } from '@/hooks/useBulkApprovalSelection'
import { notifyPendingApprovalsChanged, HR_PENDING_APPROVALS_CHANGED } from '@/lib/hrPendingApprovalsEvents'
import { ApprovalQueueTabBadge } from '@/components/admin/ApprovalQueueTabBadge'
import { clearRequestReviewSearchParams, parseReviewRequestId } from '@/lib/leaveReviewDeepLink'

const MAX_OT_SUPPORTING_FILES = 5

function overtimePreviewRow(row) {
  if (!row || typeof row !== 'object') return null
  return {
    ...row,
    id: row.id,
    remarks: row.reason,
    reason: row.reason,
    documents: row.documents,
    attachment_count: row.attachment_count ?? (row.has_attachment ? 1 : 0),
  }
}

const OT_TYPE_LABEL = {
  regular: 'Regular Day OT',
  rest_day: 'Rest Day OT',
  holiday: 'Holiday OT',
  emergency: 'Emergency OT',
  project: 'Project-Based OT',
}

function otTypeLabel(v) {
  return OT_TYPE_LABEL[v] || v || '—'
}

function formatDateShort(dateStr) {
  if (!dateStr) return '—'
  try {
    return new Date(dateStr).toLocaleDateString('en-PH', { year: 'numeric', month: 'short', day: 'numeric' })
  } catch {
    return dateStr
  }
}

function formatDateTime(value) {
  if (!value) return '—'
  const date = new Date(value)
  return Number.isNaN(date.getTime()) ? value : date.toLocaleString('en-PH', { dateStyle: 'medium', timeStyle: 'short' })
}

function formatTableDate(iso) {
  if (!iso) return '—'
  const d = new Date(iso)
  return d.toLocaleDateString('en-PH', { month: 'short', day: 'numeric', year: 'numeric' })
}

function formatTimeHm(t) {
  if (!t) return '—'
  const normalized = toHhMm(String(t))
  const formatted = formatHHmmTo12h(normalized)
  return formatted || String(t)
}

function formatOtRange12h(startHm, endHm) {
  const a = formatHHmmTo12h(toHhMm(startHm))
  const b = formatHHmmTo12h(toHhMm(endHm))
  if (!a || !b) return null
  return `${a} - ${b}`
}

function formatPhRuleOption(opt) {
  if (!opt) return 'Ordinary Day - 1st 8h - 1 OT - 1.25'
  return `${opt.day_type_label} - 1st 8h x${opt.first_8_multiplier} - OT x${opt.ot_multiplier}`
}

function formatPhPayRule(row) {
  const label = row.ph_ot_rule_label
  const f8 = row.first_8_multiplier
  const ot = row.ot_multiplier
  if (label && f8 != null && ot != null) {
    return `${label} 1st 8h x${f8} / OT x${ot}`
  }
  if (label) return label
  if (row.ph_ot_rule) return row.ph_ot_rule
  return '—'
}

function roundHours1(n) {
  const x = typeof n === 'number' && Number.isFinite(n) ? n : 0
  return Math.round(x * 10) / 10
}

function formatUnfiledOtClockSummary12h(preSeg, postSeg, totalHours) {
  const parts = []
  const preStart = preSeg?.start ?? preSeg?.start_time
  const preEnd = preSeg?.end ?? preSeg?.end_time
  const postStart = postSeg?.start ?? postSeg?.start_time
  const postEnd = postSeg?.end ?? postSeg?.end_time
  if (preStart && preEnd) {
    const range = formatOtRange12h(preStart, preEnd)
    const h = typeof preSeg.hours === 'number' ? preSeg.hours : (preSeg.minutes || 0) / 60
    if (range) parts.push(`${range} (${roundHours1(h)}h)`)
  }
  if (postStart && postEnd) {
    const range = formatOtRange12h(postStart, postEnd)
    const h = typeof postSeg.hours === 'number' ? postSeg.hours : (postSeg.minutes || 0) / 60
    if (range) parts.push(`${range} (${roundHours1(h)}h)`)
  }
  if (!parts.length) return null
  if (parts.length === 1) return parts[0]
  return `${parts.join(' + ')} = ${roundHours1(totalHours)}h`
}

function segmentUiLabel(key) {
  return key === 'pre_shift' ? 'Pre-shift OT' : 'Post-shift OT'
}

/** Attendance summary day `date`: keep YYYY-MM-DD for type="date" + API. */
function normalizeAttendanceDateYmd(d) {
  if (d == null || d === '') return ''
  const m = String(d).trim().match(/^(\d{4}-\d{2}-\d{2})/)
  return m ? m[1] : ''
}

/** Normalize raw API / UI OT clock segment bounds for `<input type="time">`. */
function resolveOtClockSegmentBounds(seg) {
  if (!seg || typeof seg !== 'object') return { key: '', start: '', end: '' }
  const key = String(seg.key ?? seg.kind ?? '').trim()
  const rawStart = seg.start_time ?? seg.start ?? seg.begin ?? seg.time_in ?? seg.clock_in
  const rawEnd = seg.end_time ?? seg.end ?? seg.finish ?? seg.time_out ?? seg.clock_out
  return {
    key: key === 'pre_shift' || key === 'post_shift' ? key : '',
    start: toTimeInputValue(rawStart),
    end: toTimeInputValue(rawEnd),
  }
}

function normalizeSelectableSegments(segments) {
  if (!Array.isArray(segments)) return []
  return segments
    .map((seg) => {
      const { key, start, end } = resolveOtClockSegmentBounds(seg)
      if (key !== 'pre_shift' && key !== 'post_shift') return null
      if (!start || !end) return null
      const minutes = Number(seg?.minutes || 0)
      const hours = Number.isFinite(Number(seg?.hours)) ? Number(seg.hours) : (minutes > 0 ? minutes / 60 : 0)
      return {
        key,
        start_time: start,
        end_time: end,
        minutes: Number.isFinite(minutes) ? minutes : 0,
        hours: roundHours1(hours),
        label: String(seg?.label ?? ''),
      }
    })
    .filter(Boolean)
}

/** Fallback when normalizeSelectableSegments rejects a single legacy-shaped segment */
function coerceSingleSelectableSegment(raw) {
  if (!raw || typeof raw !== 'object') return null
  const { key, start, end } = resolveOtClockSegmentBounds(raw)
  if (!start || !end || (key !== 'pre_shift' && key !== 'post_shift')) return null
  const minutes = Number(raw.minutes || 0)
  const hours = Number.isFinite(Number(raw.hours)) ? Number(raw.hours) : (minutes > 0 ? minutes / 60 : 0)
  return {
    key,
    start_time: start,
    end_time: end,
    minutes: Number.isFinite(minutes) ? minutes : 0,
    hours: roundHours1(hours),
    label: String(raw.label ?? ''),
  }
}

function repairSelectableSegmentsList(rawSegments) {
  const normalized = normalizeSelectableSegments(rawSegments)
  if (normalized.length > 0 || !Array.isArray(rawSegments)) return normalized
  if (rawSegments.length !== 1) return normalized
  const coerced = coerceSingleSelectableSegment(rawSegments[0])
  return coerced ? [coerced] : normalized
}

function timeToMinutes(t) {
  if (!t) return null
  const s = String(t).trim()
  const m = s.match(/^(\d{1,2}):(\d{2})/)
  if (!m) return null
  return parseInt(m[1], 10) * 60 + parseInt(m[2], 10)
}

function segmentCoveredByRequest(seg, request) {
  if (!seg || !request) return false
  const cs = seg.start ?? seg.start_time
  const ce = seg.end ?? seg.end_time
  if (!cs || !ce) return false
  const segStart = timeToMinutes(cs)
  const reqStart = timeToMinutes(request.start_time || request.schedule_end)
  const reqEnd = timeToMinutes(request.end_time || request.expected_end_time)
  if (segStart == null || reqStart == null || reqEnd == null) return false
  const segEnd = timeToMinutes(ce)
  if (segEnd == null) return false
  const overlapStart = Math.max(segStart, reqStart)
  const overlapEnd = Math.min(segEnd, reqEnd)
  const overlap = overlapEnd - overlapStart
  const segDuration = segEnd - segStart
  return segDuration > 0 && overlap >= segDuration * 0.5
}

function getInitials(name) {
  if (!name || typeof name !== 'string') return '?'
  const parts = name.trim().split(/\s+/).filter(Boolean)
  if (parts.length === 0) return '?'
  if (parts.length === 1) return parts[0].slice(0, 2).toUpperCase()
  return `${parts[0][0] ?? ''}${parts[parts.length - 1][0] ?? ''}`.toUpperCase() || '?'
}

function requesterRoleBadgeClass(hrRole) {
  switch (hrRole) {
    case 'admin_hr':
      return 'border-blue-200/80 bg-blue-100 text-blue-950 shadow-sm dark:border-blue-500/35 dark:bg-blue-950/50 dark:text-blue-50'
    case 'department_head':
      return 'border-teal-200/80 bg-teal-100 text-teal-950 shadow-sm dark:border-teal-500/35 dark:bg-teal-950/45 dark:text-teal-50'
    case 'branch_head':
      return 'border-indigo-200/80 bg-indigo-100 text-indigo-950 shadow-sm dark:border-indigo-500/35 dark:bg-indigo-950/45 dark:text-indigo-50'
    case 'company_head':
      return 'border-violet-200/80 bg-violet-100 text-violet-950 shadow-sm dark:border-violet-500/35 dark:bg-violet-950/45 dark:text-violet-50'
    case 'employee':
    default:
      return 'border-border/70 bg-muted text-muted-foreground dark:border-border/60 dark:bg-muted/80'
  }
}

function RequesterCell({ item, profileTo, avatarLinkable, compact = false }) {
  const name = item.requested_by_name || item.employee_name || '—'
  const position = (item.requested_by_position && String(item.requested_by_position).trim()) || ''
  const roleLabel = item.requested_by_role_label || 'Employee'
  const hrRole = item.requested_by_hr_role || 'employee'
  const imgSrc = item.requested_by_profile_image_url || item.employee_profile_image || undefined

  const avatarInner = (
    <Avatar
      className={cn(
        'shrink-0 border-2 border-white shadow-md ring-1 ring-slate-200/80 ring-offset-2 ring-offset-background dark:border-slate-800 dark:ring-slate-700/60',
        compact ? 'size-9' : 'size-11'
      )}
    >
      {imgSrc ? <AvatarImage src={imgSrc} alt="" className="object-cover" /> : null}
      <AvatarFallback className="bg-gradient-to-br from-slate-200 to-slate-300 text-xs font-bold text-slate-800 dark:from-slate-700 dark:to-slate-600 dark:text-slate-100">
        {getInitials(name)}
      </AvatarFallback>
    </Avatar>
  )

  return (
    <div className={cn('flex min-w-0 items-center gap-3', compact && 'items-start gap-2.5')}>
      {avatarLinkable && profileTo ? (
        <Link
          to={profileTo}
          className="shrink-0 rounded-full outline-none transition hover:opacity-90 focus-visible:ring-2 focus-visible:ring-emerald-500/50"
          aria-label={`View profile: ${name}`}
        >
          {avatarInner}
        </Link>
      ) : (
        <div className="shrink-0">{avatarInner}</div>
      )}
      <div className="min-w-0 flex flex-1 flex-col gap-1">
        <span
          className={cn(
            'line-clamp-2 font-bold leading-snug tracking-tight text-foreground',
            compact ? 'text-sm' : 'text-[15px]'
          )}
          title={name}
        >
          {name}
        </span>
        {position ? (
          <p className="line-clamp-1 text-xs leading-snug text-muted-foreground" title={position}>
            {position}
          </p>
        ) : null}
        <Badge
          variant="secondary"
          className={cn(
            'h-5 w-fit rounded-md border px-2 py-0 text-[10px] font-semibold tracking-wide',
            requesterRoleBadgeClass(hrRole)
          )}
        >
          {roleLabel}
        </Badge>
      </div>
    </div>
  )
}

function formatOtHoursDisplay(row) {
  if (row.computed_hours != null && row.computed_hours !== '') {
    return `${Number(row.computed_hours).toFixed(2)} h`
  }
  if (row.requested_ot_hours != null && row.requested_ot_hours !== '') {
    return `${Number(row.requested_ot_hours).toFixed(2)} h`
  }
  if (row.computed_hours != null) return `${Number(row.computed_hours).toFixed(2)} h`
  return '—'
}

function formatOvertimeTimeRange(row) {
  const start = row.start_time || row.schedule_end
  const end = row.end_time || row.expected_end_time
  const range = formatOtRange12h(start, end)
  if (range) return range
  const startHm = formatTimeHm(start)
  const endHm = formatTimeHm(end)
  if (startHm !== '—' && endHm !== '—') return `${startHm} - ${endHm}`
  return startHm !== '—' ? startHm : '—'
}

/** One line: step progress + current status (matches Correction Requests clarity). */
function formatOvertimeStatusLine(row) {
  const s = String(row.status || '').toLowerCase()
  if (s === 'approved') return 'Approved'
  if (s === 'rejected') return 'Rejected'
  const step = normalizeApprovalHeadTitle(row.current_stage || row.current_step_name)
  if (step) return `Waiting for ${step}`
  return row.display_status || row.status || '—'
}

function OvertimeStatusCell({ row, showApprover = true, showApproverLabel = false, compact = false }) {
  return (
    <OvertimeStatusBadge
      row={row}
      showApprover={showApprover}
      showApproverLabel={showApproverLabel}
      compact={compact}
    />
  )
}

function OvertimeRowActions({ row, tab, canEdit, canAct, onView, onEdit, onDelete, onApprove, onReject, mobile = false }) {
  const baseActionButtonClass = mobile
    ? 'h-9 flex-1 gap-1.5 rounded-lg px-3 text-xs font-bold shadow-sm'
    : 'size-7 shrink-0 gap-0 rounded-md p-0 text-[10px] font-bold shadow-sm'

  if (mobile) {
    return (
      <div className="flex w-full flex-wrap items-stretch gap-2">
        {canAct ? (
          <>
            <Button
              type="button"
              variant="default"
              size="sm"
              className={cn(baseActionButtonClass, 'bg-emerald-600 text-white hover:bg-emerald-700')}
              onClick={onApprove}
            >
              <CheckCircle2 className="size-3.5 shrink-0" />
              Approve
            </Button>
            <Button
              type="button"
              variant="outline"
              size="sm"
              className={cn(baseActionButtonClass, 'border-rose-300 text-rose-700 hover:bg-rose-50')}
              onClick={onReject}
            >
              <XCircle className="size-3.5 shrink-0" />
              Reject
            </Button>
          </>
        ) : null}
        <Button type="button" variant="outline" size="sm" className={baseActionButtonClass} onClick={onView}>
          <Eye className="size-3.5 shrink-0" />
          View
        </Button>
        {tab === 'mine' && canEdit ? (
          <Button type="button" variant="outline" size="sm" className={baseActionButtonClass} onClick={onEdit}>
            <Pencil className="size-3.5 shrink-0" />
            Edit
          </Button>
        ) : null}
        {row.actor_can_delete ? (
          <Button type="button" variant="ghost" size="sm" className={baseActionButtonClass} onClick={onDelete}>
            <Trash2 className="size-3.5 shrink-0" />
            Delete
          </Button>
        ) : null}
      </div>
    )
  }

  return (
    <div className={requestModuleActionsWrapRowClass}>
      <AdminDataTableActions
        dense
        onView={onView}
        showApprove={canAct}
        onApprove={onApprove}
        showReject={canAct}
        onReject={onReject}
        showDelete={Boolean(row.actor_can_delete)}
        onDelete={onDelete}
      />
      {tab === 'mine' && canEdit ? (
        <Button
          type="button"
          variant="outline"
          size="sm"
          className="size-7 shrink-0 rounded-md p-0"
          onClick={onEdit}
          title="Edit request"
          aria-label="Edit request"
        >
          <Pencil className="size-3.5 shrink-0" aria-hidden />
        </Button>
      ) : null}
    </div>
  )
}

function OvertimeRequestMobileCard({
  row,
  tab,
  showRequesterColumn,
  showBulkCheckbox,
  bulkSelection,
  bulkApproving,
  profileTo,
  canViewEmployeeProfile,
  canEdit,
  canAct,
  onView,
  onEdit,
  onDelete,
  onApprove,
  onReject,
  loadDocuments,
}) {
  const filed = row.filed_at || row.created_at
  const profileLink =
    canViewEmployeeProfile && (row.requested_by_id || row.employee_id)
      ? profileTo
      : null
  const pending = String(row?.status || '').toLowerCase() === 'pending'
  const currentApprover = String(row?.current_approver_name || row?.current_approver || '').trim()
  const requesterName = row.requested_by_name || row.employee_name || '—'
  const imgSrc = row.requested_by_profile_image_url || row.employee_profile_image || undefined
  const initials = getInitials(requesterName)

  return (
    <div className="space-y-2 rounded-xl border border-border/70 bg-card p-4 shadow-sm dark:border-white/10">
      <div className="flex items-start gap-3">
        {showBulkCheckbox ? (
          <Checkbox
            checked={bulkSelection.isRowSelected(row)}
            disabled={row.status !== 'pending' || !row.actor_can_approve || bulkApproving}
            onCheckedChange={() => bulkSelection.toggleRow(row)}
            aria-label={`Select overtime request #${row.id}`}
            className="mt-0.5 shrink-0"
          />
        ) : null}
        <button
          type="button"
          onClick={onView}
          className="min-w-0 flex-1 text-left transition active:scale-[0.99]"
        >
          <div className="flex items-start justify-between gap-3">
            <span className="inline-flex items-center gap-1.5 rounded-lg border border-sky-200/90 bg-gradient-to-br from-sky-50 to-blue-50 px-2.5 py-1 text-xs font-semibold text-sky-950 shadow-sm ring-1 ring-black/5 dark:border-sky-900/40 dark:from-sky-950/40 dark:to-blue-950/30 dark:text-sky-50 dark:ring-white/10">
              {otTypeLabel(row.ot_type)}
            </span>
            <OvertimeStatusCell row={row} showApprover={false} />
          </div>

          <div className="mt-2" onClick={(e) => e.stopPropagation()} onKeyDown={(e) => e.stopPropagation()}>
            <CorrectionReasonPreviewCell
              item={overtimePreviewRow(row)}
              loadDocuments={loadDocuments}
            />
          </div>

          {showRequesterColumn ? (
            <div className="mt-3 flex min-w-0 items-center gap-3">
              {profileLink ? (
                <Link
                  to={profileLink}
                  onClick={(e) => e.stopPropagation()}
                  className="shrink-0 rounded-full outline-none focus-visible:ring-2 focus-visible:ring-brand/40"
                  aria-label={`View profile: ${requesterName}`}
                >
                  <Avatar className="size-9 rounded-full">
                    {imgSrc ? <AvatarImage src={imgSrc} alt="" className="object-cover" /> : null}
                    <AvatarFallback className="rounded-full bg-teal-500/20 text-xs font-bold text-teal-700 dark:text-teal-300">
                      {initials}
                    </AvatarFallback>
                  </Avatar>
                </Link>
              ) : (
                <Avatar className="size-9 shrink-0 rounded-full">
                  {imgSrc ? <AvatarImage src={imgSrc} alt="" className="object-cover" /> : null}
                  <AvatarFallback className="rounded-full bg-teal-500/20 text-xs font-bold text-teal-700 dark:text-teal-300">
                    {initials}
                  </AvatarFallback>
                </Avatar>
              )}
              <span className="line-clamp-2 text-sm font-semibold leading-snug text-foreground" title={requesterName}>
                {requesterName}
              </span>
            </div>
          ) : null}

          <div className="mt-3 grid grid-cols-2 gap-x-3 gap-y-2 text-xs">
            <div className="col-span-2">
              <p className="font-semibold uppercase tracking-wide text-muted-foreground">Date</p>
              <p className="mt-0.5 text-sm leading-snug text-foreground">
                {row.date ? formatTableDate(`${row.date}T12:00:00`) : '—'}
              </p>
            </div>
            <div>
              <p className="font-semibold uppercase tracking-wide text-muted-foreground">Time range</p>
              <p className="mt-0.5 font-mono text-sm leading-snug text-foreground">{formatOvertimeTimeRange(row)}</p>
            </div>
            <div>
              <p className="font-semibold uppercase tracking-wide text-muted-foreground">OT hours</p>
              <p className="mt-0.5 font-mono text-sm font-semibold tabular-nums text-foreground">{formatOtHoursDisplay(row)}</p>
            </div>
            {!showRequesterColumn ? (
              <div className="col-span-2">
                <p className="font-semibold uppercase tracking-wide text-muted-foreground">PH pay rule</p>
                <p className="mt-0.5 font-mono text-[13px] leading-snug text-foreground">{formatPhPayRule(row)}</p>
              </div>
            ) : null}
            {row.reason ? (
              <div className="col-span-2">
                <p className="font-semibold uppercase tracking-wide text-muted-foreground">Reason / remarks</p>
                <p className="mt-0.5 line-clamp-2 text-sm leading-snug text-foreground/90">{row.reason}</p>
              </div>
            ) : null}
            <div className="col-span-2">
              <p className="font-semibold uppercase tracking-wide text-muted-foreground">Approver</p>
              <div className="mt-1">
                <ApproverAvatarNameCell {...approverFromRequestRow(row)} />
              </div>
            </div>
          </div>

          <div className="mt-3 flex items-center justify-between border-t border-border/60 pt-3">
            <span className="text-xs text-muted-foreground">
              Filed {filed ? formatDateTime(filed) : '—'}
            </span>
            <ChevronRight className="size-5 shrink-0 text-muted-foreground" aria-hidden />
          </div>
        </button>
      </div>

      <div className="flex flex-wrap gap-2">
        <Button
          type="button"
          variant="outline"
          size="sm"
          className={cn(requestModuleCompactButtonClass, 'flex-1 border-border/80 bg-card hover:bg-brand/10 hover:text-brand')}
          onClick={onView}
        >
          <Eye className="size-3.5" aria-hidden />
          View details
        </Button>
        {tab === 'mine' && canEdit ? (
          <Button
            type="button"
            variant="outline"
            size="sm"
            className={cn(requestModuleCompactButtonClass, 'flex-1 border-border/80 bg-muted/40')}
            onClick={onEdit}
          >
            <Pencil className="size-3.5" aria-hidden />
            Edit
          </Button>
        ) : null}
        {row.actor_can_delete ? (
          <Button
            type="button"
            variant="outline"
            size="sm"
            className={cn(requestModuleCompactButtonClass, 'flex-1 border-destructive/40 text-destructive hover:bg-destructive/10')}
            onClick={onDelete}
          >
            <Trash2 className="size-3.5" aria-hidden />
            Delete
          </Button>
        ) : null}
        {canAct ? (
          <>
            <Button
              type="button"
              variant="default"
              size="sm"
              className={cn(requestModuleCompactButtonClass, 'flex-1 bg-emerald-600 text-white hover:bg-emerald-700')}
              onClick={onApprove}
            >
              <CheckCircle2 className="size-3.5" />
              Approve
            </Button>
            <Button
              type="button"
              variant="outline"
              size="sm"
              className={cn(
                requestModuleCompactButtonClass,
                'flex-1 border-rose-300 text-rose-700 hover:bg-rose-50 dark:border-rose-800 dark:text-rose-300',
              )}
              onClick={onReject}
            >
              <XCircle className="size-3.5" />
              Reject
            </Button>
          </>
        ) : null}
      </div>
    </div>
  )
}

/** Approve/Reject only when API says the actor is the current approver and the row is still actionable. */
function showOvertimeActions(row, hasApprovePermission) {
  if (!hasApprovePermission) return false
  if (!row || row.status !== 'pending') return false
  if (row.pending_approval === false) return false
  if (!row.actor_can_approve || !row.actor_can_reject) return false
  return true
}

const APPROVAL_INFO =
  'Approval chain depends on your role: Employee → Department Head → Admin (HR); Department Head → Branch Head → Admin (HR); Branch Head → Company Head → Admin (HR); Company Head → Admin (HR). Admin (HR) is always the final approver; assigned Admin/HR self-approval still requires a manual approve or reject action.'

const STATUS_CHIPS = [
  { value: 'all', label: 'All' },
  { value: 'pending', label: 'Pending' },
  { value: 'approved', label: 'Approved' },
  { value: 'rejected', label: 'Rejected' },
  { value: 'cancelled', label: 'Cancelled' },
]

const EMPLOYEE_OT_DATE_FILTERS = [
  { value: 'recent', label: 'Latest 60 days' },
  { value: 'current_month', label: 'Current month' },
  { value: 'last_month', label: 'Last month' },
  { value: 'this_year', label: 'This year' },
  { value: 'all', label: 'All dates' },
]

const EMPLOYEE_OT_PAGE_SIZES = [10, 15, 25, 50]
const UNFILED_OT_PAGE_SIZE = 4

const employeeOvertimeCardClass =
  'rounded-[18px] border border-border/70 bg-card shadow-[0_12px_34px_-24px_rgba(15,23,42,0.55),0_2px_10px_-7px_rgba(15,23,42,0.25)] dark:border-white/10 dark:bg-card/95 dark:shadow-[0_18px_44px_-24px_rgba(0,0,0,0.75)]'
const employeeOvertimePrimaryButtonClass =
  'h-11 gap-2 rounded-lg bg-brand px-5 text-sm font-semibold text-brand-foreground shadow-[0_12px_22px_-14px_rgba(234,88,12,0.9)] transition hover:bg-brand-strong dark:shadow-[0_12px_24px_-16px_rgba(251,146,60,0.75)]'
const employeeOvertimeOutlineButtonClass =
  'h-11 gap-2 rounded-lg border-border/80 bg-card px-5 text-sm font-semibold text-foreground shadow-sm transition hover:border-brand/45 hover:bg-brand/10 hover:text-brand dark:border-white/10 dark:bg-card/80 dark:hover:bg-brand/12'

const otModalLabelClass = 'text-sm font-semibold tracking-tight text-foreground sm:text-base'
const otModalFieldClass =
  'h-11 w-full rounded-xl border-border/80 bg-background px-3 text-base font-medium tabular-nums text-foreground shadow-sm transition focus-visible:border-brand focus-visible:ring-brand/25 sm:h-14 sm:px-4 dark:border-white/12 dark:bg-background/40 dark:focus-visible:border-brand/70'
const otModalSelectClass =
  'h-11 w-full rounded-xl border border-brand bg-background px-4 text-base font-semibold text-foreground shadow-sm outline-none transition focus:border-brand focus:ring-4 focus:ring-brand/15 sm:h-14 sm:px-5 sm:text-lg dark:bg-background/40 dark:focus:ring-brand/20'
const otFileModalShellClass =
  'flex max-h-[min(90dvh,calc(100dvh-2.5rem))] w-[calc(100vw-1.5rem)] max-w-[min(100vw-1.5rem,40rem)] flex-col overflow-hidden rounded-2xl border border-border/80 bg-card p-0 text-card-foreground shadow-[0_24px_80px_-28px_rgba(0,0,0,0.55)] sm:max-h-[min(90vh,calc(100dvh-2.5rem))] sm:w-[calc(100vw-2rem)] dark:border-white/10 dark:bg-card'
const otFileModalInnerClass = 'flex min-h-0 flex-1 flex-col gap-0 overflow-hidden p-0'
const otFileModalCloseClass =
  'right-3 top-3 size-9 rounded-lg border-border/80 bg-card/95 text-foreground shadow-md hover:bg-muted sm:right-4 sm:top-4 sm:size-10 dark:border-white/10 dark:bg-card'

function OvertimeModalHeaderArt() {
  return (
    <div
      className="pointer-events-none absolute bottom-0 right-6 hidden h-40 w-40 items-center justify-center text-brand opacity-20 dark:opacity-25 lg:flex"
      aria-hidden
    >
      <Timer className="size-36" strokeWidth={1.15} />
    </div>
  )
}

function DetailSection({ title, children, className }) {
  return (
    <section
      className={cn(
        'rounded-xl border border-border/70 bg-card p-5 shadow-[0_10px_28px_-22px_rgba(15,23,42,0.65),0_2px_8px_-6px_rgba(15,23,42,0.28)] dark:border-white/10 dark:bg-card/95 dark:shadow-[0_18px_42px_-28px_rgba(0,0,0,0.8)]',
        className
      )}
    >
      <h3 className="mb-4 flex items-center gap-3 border-b border-border/70 pb-3 text-[11px] font-black uppercase tracking-[0.2em] text-brand dark:border-white/10">
        {title}
      </h3>
      {children}
    </section>
  )
}

function OvertimeStatusPill({ row }) {
  const label = formatOvertimeStatusLine(row)
  const color = row.display_badge_color || (row.status === 'approved' ? 'green' : row.status === 'rejected' ? 'red' : 'orange')
  const Icon = color === 'green' ? CheckCircle2 : color === 'red' ? XCircle : Clock
  const tone =
    color === 'green'
      ? 'border-emerald-200/80 bg-emerald-50 text-emerald-800 dark:border-emerald-900/40 dark:bg-emerald-950/35 dark:text-emerald-100'
      : color === 'red'
        ? 'border-rose-200/80 bg-rose-50 text-rose-800 dark:border-rose-900/40 dark:bg-rose-950/35 dark:text-rose-100'
        : 'border-amber-200/80 bg-amber-50 text-amber-800 dark:border-amber-900/40 dark:bg-amber-950/35 dark:text-amber-100'

  return (
    <span className={cn('inline-flex max-w-full items-center gap-2 rounded-full border px-3.5 py-1.5 text-sm font-bold shadow-sm', tone)}>
      <Icon className="size-4 shrink-0" aria-hidden />
      <span className="line-clamp-2 leading-tight">{label}</span>
    </span>
  )
}

function OvertimeInitialsAvatar({ name }) {
  return (
    <div className="flex size-12 shrink-0 items-center justify-center rounded-full border border-brand/15 bg-brand/10 text-sm font-black uppercase text-brand shadow-sm dark:border-brand/25 dark:bg-brand/15">
      {getInitials(name)}
    </div>
  )
}

function humanApprovalStepStatus(status) {
  switch (status) {
    case 'completed':
      return 'Completed'
    case 'current':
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

function overtimeHistoryActionLabel(action) {
  switch (action) {
    case 'file':
      return 'Request filed'
    case 'approve_first':
      return 'Line manager approval'
    case 'approve_final':
      return 'HR final approval'
    case 'reject':
      return 'Rejected'
    default:
      return action ? String(action).replace(/_/g, ' ') : 'Action'
  }
}

function OvertimeApprovalChain({ steps }) {
  if (!Array.isArray(steps) || steps.length === 0) {
    return <p className="text-sm text-muted-foreground">No approval step data for this request.</p>
  }

  return (
    <ol className="space-y-4">
      {steps.map((step, idx) => {
        const name = approvalStepName(step)
        const role = approvalStepRole(step)
        const stepLabel = normalizeApprovalHeadTitle(step.label) || step.label
        const statusLabel = humanApprovalStepStatus(step.status)
        const statusLine = step.acted_at ? `${statusLabel} - ${formatDateTime(step.acted_at)}` : statusLabel
        const remarks = sanitizeApprovalDisplayText(step?.remarks)

        return (
          <li key={step.key || `ot-step-${idx}`}>
            <p className="mb-3 text-[11px] font-black uppercase tracking-[0.18em] text-brand">
              <span className="tabular-nums">{idx + 1}. </span>
              {stepLabel}
            </p>
            <div
              className={cn(
                'rounded-xl border border-border/70 bg-background/70 p-4 shadow-sm dark:border-white/10 dark:bg-background/35',
                step.status === 'current' &&
                  'border-amber-400/70 bg-amber-50/80 ring-2 ring-amber-500/20 dark:border-amber-400/35 dark:bg-amber-950/25'
              )}
            >
              <div className="flex gap-4">
                <OvertimeInitialsAvatar name={name} />
                <div className="min-w-0 flex-1">
                  <p className="text-[15px] font-bold leading-snug text-foreground">{name}</p>
                  {role ? <p className="mt-1 text-sm font-medium text-foreground/85">{role}</p> : null}
                  {step?.is_self_approval ? (
                    <span className="mt-2 inline-flex w-fit rounded-full border border-amber-300/70 bg-amber-50 px-2.5 py-1 text-[11px] font-black uppercase tracking-[0.14em] text-amber-800 dark:border-amber-400/40 dark:bg-amber-950/35 dark:text-amber-200">
                      Self Approval
                    </span>
                  ) : null}
                  <p className="mt-1 text-sm leading-relaxed text-muted-foreground">{statusLine}</p>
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
  )
}

function OvertimeHistoryTimeline({ history }) {
  if (!Array.isArray(history) || history.length === 0) return null

  return (
    <ol className="relative ml-1 border-l-2 border-border/70 pl-6 dark:border-white/10">
      {[...history]
        .sort((a, b) => new Date(a.at || 0) - new Date(b.at || 0))
        .map((item, idx) => {
          const actionLabel = overtimeHistoryActionLabel(item.action)
          const details = sanitizeApprovalDisplayText(item?.details)
          const headline = [item.actor_name, item.approver_role].filter(Boolean).join(' - ') || actionLabel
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
                {details ? <p className="mt-3 whitespace-pre-wrap text-sm leading-relaxed text-foreground/90">{details}</p> : null}
              </div>
            </li>
          )
        })}
    </ol>
  )
}

/**
 * @param {{ variant?: 'employee' | 'hr' }} props
 */
export default function OvertimeRequests({ variant = 'employee' }) {
  const { toast } = useToast()
  const { user } = useAuth()
  const [searchParams, setSearchParams] = useSearchParams()
  const location = useLocation()
  const hrBase = useHrBasePath()
  const perms = new Set(user?.permissions ?? [])
  const isHr = variant === 'hr'
  /** Line approvers (dept/branch/company heads) use the same admin list API when they have overtime.view. */
  const canSeeAllTab = perms.has('overtime.view')
  const canViewEmployeeProfile = perms.has('employees.view')
  const canExport = isHr && perms.has('overtime.export')
  const canApproveOvertime = perms.has('overtime.approve')
  const isAdminHr = user?.hr_role === 'admin_hr'
  const canUseApprovalQueue = canSeeAllTab && (isHr || canApproveOvertime)
  /**
   * Employee variant without the approval queue: dashboard "Recent filings" deep-links point at
   * the employee's own overtime request, which the admin review API cannot serve.
   */
  const employeeScopedDeepLink = !isHr && !canUseApprovalQueue
  const allOvertimeTabLabel = isAdminHr ? 'All Filings' : 'For My Approval'

  const [monthYear, setMonthYear] = useState(() => new Date().getFullYear())
  const [monthIndex, setMonthIndex] = useState(() => new Date().getMonth()) // 0-based
  const monthFrom = useMemo(() => `${monthYear}-${String(monthIndex + 1).padStart(2, '0')}-01`, [monthYear, monthIndex])
  const monthTo = useMemo(() => {
    const last = new Date(monthYear, monthIndex + 1, 0)
    return `${last.getFullYear()}-${String(last.getMonth() + 1).padStart(2, '0')}-${String(last.getDate()).padStart(2, '0')}`
  }, [monthYear, monthIndex])

  function goPrevMonth() {
    if (monthIndex === 0) {
      setMonthIndex(11)
      setMonthYear((y) => y - 1)
    } else setMonthIndex((m) => m - 1)
  }

  function goNextMonth() {
    if (monthIndex === 11) {
      setMonthIndex(0)
      setMonthYear((y) => y + 1)
    } else setMonthIndex((m) => m + 1)
  }

  function goThisMonth() {
    const t = new Date()
    setMonthYear(t.getFullYear())
    setMonthIndex(t.getMonth())
  }

  const initialReviewIdRaw = searchParams.get('review_id') || searchParams.get('reviewRequestId') || searchParams.get('request_id')
  const initialReviewId = parseReviewRequestId(initialReviewIdRaw)
  const hasDeepLinkReview = Boolean(canUseApprovalQueue && initialReviewId)
  // Heads: My Filings default. Admin HR (and deep-link review) stay on All Filings.
  const [tab, setTab] = useState(() => (hasDeepLinkReview || isAdminHr ? 'all' : 'mine'))

  const [mineItems, setMineItems] = useState([])
  const [allItems, setAllItems] = useState([])
  const [approvalQueueBadgeCount, setApprovalQueueBadgeCount] = useState(0)
  const [loadingMine, setLoadingMine] = useState(true)
  const [loadingAll, setLoadingAll] = useState(() => Boolean(hasDeepLinkReview || (canUseApprovalQueue && isAdminHr)))
  const mineListAbortRef = useRef(null)
  const allListAbortRef = useRef(null)
  const allListLoadedOnceRef = useRef(false)
  const mineListLoadedOnceRef = useRef(false)
  const detailAbortRef = useRef(null)
  const [unfiledLoading, setUnfiledLoading] = useState(false)
  const [unfiledRows, setUnfiledRows] = useState([])
  const [unfiledPage, setUnfiledPage] = useState(1)

  const [allStatus, setAllStatus] = useState('all')
  const [allFrom, setAllFrom] = useState('')
  const [allTo, setAllTo] = useState('')
  const [allPage, setAllPage] = useState(1)
  const [allPagination, setAllPagination] = useState(null)
  const [mineStatus, setMineStatus] = useState(() => searchParams.get('status') || 'all')
  const [mineDateFilter, setMineDateFilter] = useState(() => searchParams.get('date_filter') || 'recent')
  const [mineSearchInput, setMineSearchInput] = useState(() => searchParams.get('search') || '')
  const [mineSearch, setMineSearch] = useState(() => {
    const raw = searchParams.get('search') || ''
    return raw.trim().length >= 2 ? raw.trim() : ''
  })
  const [minePage, setMinePage] = useState(() => Math.max(1, Number(searchParams.get('page') || 1) || 1))
  const [minePerPage, setMinePerPage] = useState(() => {
    const raw = Number(searchParams.get('per_page') || 15)
    return EMPLOYEE_OT_PAGE_SIZES.includes(raw) ? raw : 15
  })
  const [minePagination, setMinePagination] = useState(null)
  const [mineCounts, setMineCounts] = useState(null)

  const [fileOpen, setFileOpen] = useState(false)
  const [date, setDate] = useState(() => new Date().toISOString().slice(0, 10))

  /** Dashboard "File OT" deep-link: /employee/overtime?date=YYYY-MM-DD */
  const dateFromUrl = searchParams.get('date')
  const segmentsFromUrl = searchParams.get('segments')
  useEffect(() => {
    if (isHr || !dateFromUrl || !/^\d{4}-\d{2}-\d{2}$/.test(dateFromUrl)) return
    const urlSegments = String(segmentsFromUrl || '')
      .split(',')
      .map((s) => s.trim())
      .filter((s) => s === 'pre_shift' || s === 'post_shift')
      .slice(0, 1)
      .map((key) => ({ key }))
    openFile({ date: dateFromUrl, segments: urlSegments })
    const next = new URLSearchParams(searchParams.toString())
    next.delete('date')
    next.delete('segments')
    setSearchParams(next, { replace: true })
  }, [isHr, dateFromUrl, segmentsFromUrl, searchParams, setSearchParams])

  const deepLinkedOtRequestId = canUseApprovalQueue || employeeScopedDeepLink
    ? parseReviewRequestId(
        searchParams.get('review_id') || searchParams.get('reviewRequestId') || searchParams.get('request_id'),
      )
    : null
  const handledOtDeepLinkRef = useRef(null)

  const [startTime, setStartTime] = useState('')
  const [endTime, setEndTime] = useState('')
  const [category, setCategory] = useState('regular')
  const [phOtRule, setPhOtRule] = useState('ORD')
  const phOtRuleUserSelectedRef = useRef(false)
  const [reason, setReason] = useState('')
  const [otFileAttachments, setOtFileAttachments] = useState([])
  const [submitting, setSubmitting] = useState(false)
  const [submitError, setSubmitError] = useState(null)
  const [assignmentContexts, setAssignmentContexts] = useState([])
  const [assignmentContextsLoading, setAssignmentContextsLoading] = useState(false)
  const [selectedAssignmentId, setSelectedAssignmentId] = useState('')
  const [otContext, setOtContext] = useState(null)
  const [contextLoading, setContextLoading] = useState(false)
  const [contextError, setContextError] = useState(null)
  const [selectedSegments, setSelectedSegments] = useState([])
  const [, setSeedSegments] = useState([])
  const fileModalClockPrefillRef = useRef({ start: '', end: '' })
  const [viewOpen, setViewOpen] = useState(() => hasDeepLinkReview)
  const [detailLoading, setDetailLoading] = useState(() => hasDeepLinkReview)
  const [detail, setDetail] = useState(() => {
    if (!hasDeepLinkReview) return null
    const seed = location.state?.overtimeReviewSeed
    const seedId = Number(seed?.id ?? seed?.request_id ?? 0)
    if (seed && seedId === Number(initialReviewId)) return seed
    return { id: Number(initialReviewId) }
  })

  const [approveOpen, setApproveOpen] = useState(false)
  const [rejectOpen, setRejectOpen] = useState(false)
  const [actionRow, setActionRow] = useState(null)
  const [actionRemarks, setActionRemarks] = useState('')
  const [actionSubmitting, setActionSubmitting] = useState(false)
  const [bulkApproveRemarks, setBulkApproveRemarks] = useState('')
  const [totalMatchingApprovable, setTotalMatchingApprovable] = useState(0)
  const [bulkPreviewToken, setBulkPreviewToken] = useState('')
  const [bulkProgress, setBulkProgress] = useState(null)
  const [bulkApproving, setBulkApproving] = useState(false)
  const [bulkConfirmOpen, setBulkConfirmOpen] = useState(false)
  const [bulkSummaryOpen, setBulkSummaryOpen] = useState(false)
  const [bulkSummary, setBulkSummary] = useState(null)

  const [exportingCsv, setExportingCsv] = useState(false)
  const [approvalInfoOpen, setApprovalInfoOpen] = useState(false)

  const [editOpen, setEditOpen] = useState(false)
  const [editId, setEditId] = useState(null)
  const [editStartTime, setEditStartTime] = useState('')
  const [editEndTime, setEditEndTime] = useState('')
  const [editCategory, setEditCategory] = useState('regular')
  const [editReason, setEditReason] = useState('')
  const [editPhOtRule, setEditPhOtRule] = useState('ORD')
  const [editPhRuleOptions, setEditPhRuleOptions] = useState([])
  const [editFileAttachments, setEditFileAttachments] = useState([])
  const [editSubmitting, setEditSubmitting] = useState(false)
  const [editError, setEditError] = useState(null)
  const [deleteDialog, setDeleteDialog] = useState({ open: false, row: null })
  const [deleteSubmitting, setDeleteSubmitting] = useState(false)

  const loadMine = useCallback(async (opts = {}) => {
    setLoadingMine(true)
    try {
      const res = await getMyOvertimeRequests({
        page: minePage,
        per_page: minePerPage,
        status: mineStatus !== 'all' ? mineStatus : undefined,
        date_filter: mineDateFilter,
        search: mineSearch || undefined,
        signal: opts.signal,
      })
      setMineItems(Array.isArray(res.overtimes) ? res.overtimes : [])
      setMinePagination(res.pagination || null)
      setMineCounts(res.counts || null)
    } catch (e) {
      if (e?.name === 'AbortError') return
      toast({ title: 'Failed to load', description: e.message, variant: 'error' })
      setMineItems((rows) => rows)
    } finally {
      if (!opts.signal?.aborted) setLoadingMine(false)
    }
  }, [toast, minePage, minePerPage, mineStatus, mineDateFilter, mineSearch])

  useEffect(() => {
    const timer = window.setTimeout(() => {
      const next = mineSearchInput.trim()
      setMineSearch(next.length >= 2 ? next : '')
      setMinePage(1)
    }, 350)

    return () => window.clearTimeout(timer)
  }, [mineSearchInput])

  useEffect(() => {
    if (isHr || tab !== 'mine') return
    const next = new URLSearchParams(searchParams.toString())
    if (mineStatus && mineStatus !== 'all') next.set('status', mineStatus)
    else next.delete('status')
    if (mineDateFilter && mineDateFilter !== 'recent') next.set('date_filter', mineDateFilter)
    else next.delete('date_filter')
    if (mineSearch) next.set('search', mineSearch)
    else next.delete('search')
    if (minePage > 1) next.set('page', String(minePage))
    else next.delete('page')
    if (minePerPage !== 15) next.set('per_page', String(minePerPage))
    else next.delete('per_page')

    if (next.toString() !== searchParams.toString()) {
      setSearchParams(next, { replace: true })
    }
  }, [isHr, tab, mineStatus, mineDateFilter, mineSearch, minePage, minePerPage, searchParams, setSearchParams])

  const loadUnfiledForMonth = useCallback(async () => {
    if (isHr) return
    setUnfiledLoading(true)
    try {
      const seenStorageKey = `hris:employee-overtime:seen-unfiled:${user?.id || 'me'}`
      let seenRaw = []
      try {
        seenRaw = JSON.parse(window.localStorage.getItem(seenStorageKey) || '[]')
      } catch {
        seenRaw = []
      }
      const seenKeys = new Set(Array.isArray(seenRaw) ? seenRaw.map((item) => String(item)).filter(Boolean) : [])
      const attendance = await getMyAttendanceSummary({ from_date: monthFrom, to_date: monthTo })
      const days = Array.isArray(attendance?.days) ? attendance.days : []
      const requests = await getAllMyOvertimeRequestsInRange(monthFrom, monthTo, { dashboard_lite: true })

      const requestsByDate = {}
      for (const r of requests) {
        if (!r?.date || (r.status !== 'pending' && r.status !== 'approved')) continue
        if (!requestsByDate[r.date]) requestsByDate[r.date] = []
        requestsByDate[r.date].push(r)
      }

      const rows = []
      for (const d of days) {
        if (!d?.date) continue
        const preSeg = d.raw_pre_ot ?? d.rawPreOt ?? null
        const postSeg = d.raw_post_ot ?? d.rawPostOt ?? null
        if (!preSeg && !postSeg) continue

        const dateRequests = requestsByDate[d.date] || []
        const preIsCovered = preSeg && dateRequests.some((r) => segmentCoveredByRequest(preSeg, r))
        const postIsCovered = postSeg && dateRequests.some((r) => segmentCoveredByRequest(postSeg, r))

        const unfiledPre = preSeg && !preIsCovered ? preSeg : null
        const unfiledPost = postSeg && !postIsCovered ? postSeg : null

        if (!unfiledPre && !unfiledPost) continue

        const unfiledH =
          (unfiledPre ? (typeof unfiledPre.hours === 'number' ? unfiledPre.hours : (unfiledPre.minutes || 0) / 60) : 0) +
          (unfiledPost ? (typeof unfiledPost.hours === 'number' ? unfiledPost.hours : (unfiledPost.minutes || 0) / 60) : 0)

        if (unfiledH <= 0.001) continue

        const summary = formatUnfiledOtClockSummary12h(unfiledPre, unfiledPost, unfiledH)
        if (!summary) continue
        const preEndMinutes = unfiledPre ? timeToMinutes(unfiledPre.end ?? unfiledPre.end_time) : null
        const postEndMinutes = unfiledPost ? timeToMinutes(unfiledPost.end ?? unfiledPost.end_time) : null
        const sortMinutes = Math.max(preEndMinutes ?? -1, postEndMinutes ?? -1)
        rows.push({
          key: `${normalizeAttendanceDateYmd(d.date) || String(d.date ?? '').trim().slice(0, 10)}:${unfiledPre ? 'pre' : ''}:${unfiledPost ? 'post' : ''}:${summary}`,
          date: normalizeAttendanceDateYmd(d.date) || String(d.date ?? '').trim().slice(0, 10),
          sortMinutes,
          rawHours: roundHours1(unfiledH),
          pre: unfiledPre,
          post: unfiledPost,
          summary,
        })
      }
      rows.sort((a, b) => {
        const dateCompare = String(b.date).localeCompare(String(a.date))
        if (dateCompare !== 0) return dateCompare
        return (Number(b.sortMinutes) || 0) - (Number(a.sortMinutes) || 0)
      })
      const latestRow = rows[0] || null
      const latestKey = latestRow ? String(latestRow.key) : ''
      const markedRows = rows.map((row) => ({
        ...row,
        isNew: String(row.key) === latestKey && !seenKeys.has(String(row.key)),
      }))
      setUnfiledRows(markedRows)
      setUnfiledPage(1)
      window.localStorage.setItem(seenStorageKey, JSON.stringify(rows.map((row) => row.key).slice(0, 200)))
    } catch {
      setUnfiledRows([])
    } finally {
      setUnfiledLoading(false)
    }
  }, [isHr, monthFrom, monthTo, user?.id])

  const loadAll = useCallback(async (opts = {}) => {
    setLoadingAll(true)
    try {
      const res = await getAdminOvertime({
        from_date: allFrom || undefined,
        to_date: allTo || undefined,
        status: allStatus !== 'all' ? allStatus : undefined,
        page: allPage,
        per_page: 25,
        signal: opts.signal,
      })
      const rows = res.overtimes || []
      setAllItems(rows)
      setAllPagination(res.pagination || null)
    } catch (e) {
      if (e?.name === 'AbortError') return
      toast({ title: 'Failed to load', description: e.message, variant: 'error' })
      setAllItems([])
    } finally {
      if (!opts.signal?.aborted) setLoadingAll(false)
    }
  }, [toast, allStatus, allFrom, allTo, allPage])

  const loadApprovalQueueBadge = useCallback(async (opts = {}) => {
    if (!canApproveOvertime && !user?.can_view_assigned_approvals) {
      setApprovalQueueBadgeCount(0)
      return
    }
    try {
      const counts = await getAdminOvertimeCounts({ signal: opts.signal })
      if (opts.signal?.aborted) return
      const pending = Number(counts?.pending) || 0
      if (pending > 0) {
        setApprovalQueueBadgeCount(pending)
        return
      }
      const res = await bulkApproveAdminOvertimePreview({}, { signal: opts.signal })
      if (opts.signal?.aborted) return
      setApprovalQueueBadgeCount(Number(res?.eligible_count ?? res?.approvable_count) || 0)
    } catch (e) {
      if (e?.name === 'AbortError' || opts.signal?.aborted) return
    }
  }, [canApproveOvertime, user?.can_view_assigned_approvals])

  useEffect(() => {
    if (!user?.id || (!canApproveOvertime && !user?.can_view_assigned_approvals)) return undefined
    const controller = new AbortController()
    loadApprovalQueueBadge({ signal: controller.signal })
    return () => {
      controller.abort()
    }
  }, [user?.id, user?.can_view_assigned_approvals, canApproveOvertime, loadApprovalQueueBadge])

  useEffect(() => {
    if (!canApproveOvertime && !user?.can_view_assigned_approvals) return undefined
    const onPendingApprovalsChanged = () => {
      void loadApprovalQueueBadge()
    }
    window.addEventListener(HR_PENDING_APPROVALS_CHANGED, onPendingApprovalsChanged)
    return () => window.removeEventListener(HR_PENDING_APPROVALS_CHANGED, onPendingApprovalsChanged)
  }, [canApproveOvertime, user?.can_view_assigned_approvals, loadApprovalQueueBadge])

  useEffect(() => {
    if (isHr && tab !== 'mine') {
      setLoadingMine(false)
      return undefined
    }
    mineListAbortRef.current?.abort()
    const controller = new AbortController()
    mineListAbortRef.current = controller
    const delay = mineListLoadedOnceRef.current ? 300 : 0
    const timer = setTimeout(() => {
      loadMine({ signal: controller.signal }).finally(() => {
        if (!controller.signal.aborted) mineListLoadedOnceRef.current = true
      })
    }, delay)
    return () => {
      clearTimeout(timer)
      controller.abort()
    }
  }, [isHr, loadMine, tab])

  useEffect(() => {
    void loadUnfiledForMonth()
  }, [loadUnfiledForMonth])

  useEffect(() => {
    if (tab !== 'all' || !canSeeAllTab) {
      setLoadingAll(false)
      return undefined
    }
    allListAbortRef.current?.abort()
    const controller = new AbortController()
    allListAbortRef.current = controller
    const delay = allListLoadedOnceRef.current ? 300 : 0
    const timer = setTimeout(() => {
      loadAll({ signal: controller.signal }).finally(() => {
        if (!controller.signal.aborted) allListLoadedOnceRef.current = true
      })
    }, delay)
    return () => {
      clearTimeout(timer)
      controller.abort()
    }
  }, [tab, canSeeAllTab, loadAll])

  useEffect(() => {
    if (!deepLinkedOtRequestId) {
      handledOtDeepLinkRef.current = null
      return
    }
    if (handledOtDeepLinkRef.current === deepLinkedOtRequestId) return
    const idNum = Number(deepLinkedOtRequestId)
    if (!Number.isFinite(idNum) || idNum <= 0) return

    handledOtDeepLinkRef.current = deepLinkedOtRequestId
    const useApprovalQueue = canUseApprovalQueue
    setTab(useApprovalQueue ? 'all' : 'mine')
    const seed = location.state?.overtimeReviewSeed
    const seedId = Number(seed?.id ?? seed?.request_id ?? seed?.overtime_request_id ?? 0)
    const hasSeed = seed && seedId === idNum && Object.keys(seed).some((key) => key !== 'id')
    setDetail(hasSeed ? { ...seed, id: idNum } : { id: idNum })
    setViewOpen(true)
    setDetailLoading(true)

    detailAbortRef.current?.abort()
    const controller = new AbortController()
    detailAbortRef.current = controller

    const fetcher = useApprovalQueue ? getAdminOvertimeDetail : getMyOvertimeDetail
    fetcher(idNum, { signal: controller.signal })
      .then((res) => {
        if (controller.signal.aborted) return
        const ot = res?.overtime ?? res?.request ?? res?.data?.overtime ?? res?.data?.request
        if (ot && typeof ot === 'object') {
          setDetail(ot)
          mergeOvertimeDetailIntoRows(ot)
        } else {
          toast({
            title: 'Could not load full details',
            description: 'The server response was incomplete.',
            variant: 'error',
          })
        }
      })
      .catch((e) => {
        if (e?.name === 'AbortError' || controller.signal.aborted) return
        toast({
          title: 'Failed to load details',
          description: e.message || 'Could not load this overtime request.',
          variant: 'error',
        })
      })
      .finally(() => {
        if (!controller.signal.aborted) setDetailLoading(false)
      })

    clearRequestReviewSearchParams(setSearchParams)
  }, [canUseApprovalQueue, deepLinkedOtRequestId, location.state, setSearchParams, toast])

  useEffect(() => {
    let cancelled = false
    async function loadCtx() {
      if (!fileOpen) return
      setContextError(null)
      setContextLoading(true)
      try {
        const ctx = await getMyOvertimeRequestContext(date)
        if (!cancelled) setOtContext(ctx)
      } catch (err) {
        if (!cancelled) {
          setOtContext(null)
          setContextError(err.message || 'Could not load schedule for this date.')
        }
      } finally {
        if (!cancelled) setContextLoading(false)
      }
    }
    loadCtx()
    return () => {
      cancelled = true
    }
  }, [date, fileOpen])

  useEffect(() => {
    if (!fileOpen) return
    let alive = true
    setAssignmentContextsLoading(true)
    getMyOrganizationAssignments({ fresh: true, date: date || undefined })
      .then((data) => {
        if (!alive) return
        const list = Array.isArray(data?.assignments) ? data.assignments : []
        const selected = data?.default_assignment && typeof data.default_assignment === 'object'
          ? data.default_assignment
          : (list.find((item) => item.is_primary) || list[0])
        setAssignmentContexts(list)
        setSelectedAssignmentId(selected?.id ? String(selected.id) : '')
      })
      .catch(() => {
        if (!alive) return
        setAssignmentContexts([])
        setSelectedAssignmentId('')
      })
      .finally(() => {
        if (alive) setAssignmentContextsLoading(false)
      })

    return () => {
      alive = false
    }
  }, [fileOpen, date])

  useLayoutEffect(() => {
    if (!fileOpen) return
    const { start, end } = fileModalClockPrefillRef.current
    if (start) setStartTime(start)
    if (end) setEndTime(end)
  }, [fileOpen])

  useEffect(() => {
    if (phOtRuleUserSelectedRef.current) return
    if (!otContext?.default_ph_ot_rule) return
    setPhOtRule(String(otContext.default_ph_ot_rule))
  }, [otContext])

  function handlePhOtRuleChange(code) {
    phOtRuleUserSelectedRef.current = true
    setPhOtRule(code)
  }

  const phRuleSelectOptions = useMemo(() => {
    const opts = otContext?.ph_ot_rule_options
    if (Array.isArray(opts) && opts.length > 0) return opts
    return [
      {
        code: 'ORD',
        day_type_label: 'Ordinary Day',
        ot_multiplier: 1.25,
        first_8_multiplier: 1,
      },
    ]
  }, [otContext])

  const selectedAssignmentContext = useMemo(
    () => assignmentContexts.find((assignment) => String(assignment.id) === String(selectedAssignmentId)) || null,
    [assignmentContexts, selectedAssignmentId],
  )

  const canSubmitFile = useMemo(() => {
    const hasSegmentSelection = selectedSegments.length > 0
    return (
      date &&
      (hasSegmentSelection || (startTime && endTime)) &&
      reason.trim().length >= 2 &&
      otFileAttachments.some((f) => f instanceof File) &&
      !submitting &&
      !contextLoading
    )
  }, [date, selectedSegments, startTime, endTime, reason, otFileAttachments, submitting, contextLoading])

  const loadOvertimeDocuments = useCallback(
    async (id) => {
      const useAdmin = tab === 'all' && canSeeAllTab
      const loader = useAdmin ? getAdminOvertimeDetail : getMyOvertimeDetail
      const data = await loader(id)
      const ot = data?.overtime ?? data
      if (Array.isArray(ot?.documents) && ot.documents.length > 0) {
        return ot.documents
      }
      if (ot?.attachment_url) {
        return [{ url: ot.attachment_url, filename: ot.attachment_filename || 'Attachment' }]
      }
      return []
    },
    [tab, canSeeAllTab],
  )

  const activeItems = tab === 'mine' ? mineItems : allItems
  const loading = tab === 'mine'
    ? loadingMine
    : loadingAll || (tab === 'all' && canSeeAllTab && !allListLoadedOnceRef.current)
  const showRequesterColumn = tab === 'all'
  const showBulkCheckbox = tab === 'all' && canApproveOvertime
  const overtimeTableClass = showRequesterColumn ? overtimeAdminTableClass : overtimeEmployeeTableClass
  const bulkApprovalFilters = useMemo(
    () => ({
      date_from: allFrom || undefined,
      date_to: allTo || undefined,
      status: allStatus !== 'all' ? allStatus : undefined,
    }),
    [allFrom, allTo, allStatus],
  )
  const bulkFiltersKey = useMemo(() => JSON.stringify(bulkApprovalFilters), [bulkApprovalFilters])

  useEffect(() => {
    if (tab !== 'all' || !canApproveOvertime) {
      setTotalMatchingApprovable(0)
      setBulkPreviewToken('')
      return undefined
    }
    const controller = new AbortController()
    bulkApproveAdminOvertimePreview(bulkApprovalFilters, { signal: controller.signal })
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
  }, [bulkApprovalFilters, bulkFiltersKey, tab, canApproveOvertime])

  const pageBulkRows = useMemo(
    () =>
      tab === 'all' && canApproveOvertime
        ? activeItems.filter((row) => row?.status === 'pending' && row?.actor_can_approve)
        : [],
    [activeItems, canApproveOvertime, tab],
  )

  const bulkMatchingCount = (() => {
    const preview = Number(totalMatchingApprovable) || 0
    if (preview > 0) return preview
    if (!allStatus || allStatus === 'all' || allStatus === 'pending') {
      return Number(approvalQueueBadgeCount) || 0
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

  const totalAllPages = allPagination?.last_page || 1
  const totalMinePages = minePagination?.last_page || 1
  const totalUnfiledPages = Math.max(1, Math.ceil(unfiledRows.length / UNFILED_OT_PAGE_SIZE))
  const visibleUnfiledRows = useMemo(
    () => unfiledRows.slice((unfiledPage - 1) * UNFILED_OT_PAGE_SIZE, unfiledPage * UNFILED_OT_PAGE_SIZE),
    [unfiledRows, unfiledPage],
  )

  useEffect(() => {
    setUnfiledPage((page) => Math.min(Math.max(1, page), totalUnfiledPages))
  }, [totalUnfiledPages])

  function openFile(optsMaybe) {
    const opts =
      optsMaybe && typeof optsMaybe === 'object' && typeof optsMaybe.preventDefault !== 'function'
        ? optsMaybe
        : {}

    const rawSegs = Array.isArray(opts.segments) ? opts.segments : []
    let normalizedSegments = repairSelectableSegmentsList(rawSegs)

    let initialStart = toTimeInputValue(opts.start_time ?? opts.start ?? '')
    let initialEnd = toTimeInputValue(opts.end_time ?? opts.end ?? '')
    if (normalizedSegments.length === 1) {
      initialStart = normalizedSegments[0].start_time
      initialEnd = normalizedSegments[0].end_time
    }

    const ymd = normalizeAttendanceDateYmd(opts.date) || String(opts.date ?? '').trim().slice(0, 10)
    const initialDate = ymd && /^\d{4}-\d{2}-\d{2}$/.test(ymd) ? ymd : null

    fileModalClockPrefillRef.current = {
      start: initialStart || '',
      end: initialEnd || '',
    }

    setSubmitError(null)
    setReason('')
    setOtFileAttachments([])
    setStartTime(initialStart || '')
    setEndTime(initialEnd || '')
    setSeedSegments(normalizedSegments)
    setSelectedSegments(normalizedSegments.length === 1 ? [normalizedSegments[0].key] : [])
    setDate(initialDate || new Date().toISOString().slice(0, 10))
    setCategory('regular')
    setSelectedAssignmentId('')
    setFileOpen(true)
  }

  async function handleFileSubmit(e) {
    e.preventDefault()
    if (!canSubmitFile) return
    const newAttachments = otFileAttachments.filter((f) => f instanceof File)
    if (newAttachments.length < 1) {
      setSubmitError('Upload at least one supporting document before submitting.')
      return
    }
    setSubmitError(null)
    setSubmitting(true)
    try {
      const res = await createMyOvertimeRequest({
        date,
        start_time: startTime,
        end_time: endTime,
        category,
        selected_segments: selectedSegments,
        ph_ot_rule: phOtRule,
        reason: reason.trim(),
        attachments: newAttachments,
        assignment_id: selectedAssignmentId || undefined,
      })
      toast({ title: 'Overtime requested', description: 'Your request was submitted for approval.', variant: 'success' })
      setFileOpen(false)
      const created = Array.isArray(res?.overtimes) ? res.overtimes : []
      if (created.length > 0) {
        setMinePage(1)
        setMineItems((rows) => [...created, ...rows.filter((row) => !created.some((item) => String(item.id) === String(row.id)))].slice(0, minePerPage))
      }
      void loadMine()
      if (tab === 'all') await loadAll()
    } catch (err) {
      setSubmitError(err.message)
    } finally {
      setSubmitting(false)
    }
  }

  function mergeOvertimeDetailIntoRows(ot) {
    if (!ot || typeof ot !== 'object') return
    const id = String(ot.id ?? ot.request_id ?? '')
    if (!id) return

    const currentStep = Array.isArray(ot.approval_progress)
      ? ot.approval_progress.find((step) => step?.status === 'current')
      : null
    const fromProgress = approverFromApprovalProgress(ot.approval_progress)
    const currentStage = ot.current_stage || currentStep?.label || ot.current_step_name
    const currentStepName = normalizeApprovalHeadTitle(currentStage) || ot.current_step_name
    const currentApprover =
      ot.current_approver_name
      || ot.current_approver
      || ot.approved_by_name
      || currentStep?.approver_name
      || fromProgress.name
      || null
    const currentApproverImage =
      ot.current_approver_profile_image
      || ot.current_approver_profile_image_url
      || currentStep?.profile_image_url
      || fromProgress.imageUrl
      || null
    const patch = {
      ...ot,
      current_stage: currentStage,
      current_step_name: currentStepName,
      current_approver_name: currentApprover,
      current_approver: currentApprover,
      current_approver_profile_image: currentApproverImage,
    }
    const applyPatch = (row) => (
      String(row?.id ?? row?.request_id ?? '') === id ? { ...row, ...patch } : row
    )

    setAllItems((rows) => rows.map(applyPatch))
    setMineItems((rows) => rows.map(applyPatch))
  }

  function openView(row) {
    if (!row || row.id == null) return
    const hasSeed = row && Object.keys(row).some((key) => key !== 'id')
    setDetail(hasSeed ? row : { id: row.id })
    setViewOpen(true)
    setDetailLoading(true)
    const useAdmin = canSeeAllTab && tab === 'all'
    const fetcher = useAdmin ? getAdminOvertimeDetail : getMyOvertimeDetail
    detailAbortRef.current?.abort()
    const controller = new AbortController()
    detailAbortRef.current = controller
    fetcher(row.id, { signal: controller.signal })
      .then((res) => {
        if (controller.signal.aborted) return
        const ot = res?.overtime ?? res?.request ?? res?.data?.overtime ?? res?.data?.request
        if (ot && typeof ot === 'object') {
          setDetail(ot)
          mergeOvertimeDetailIntoRows(ot)
        } else if (!hasSeed) {
          toast({
            title: 'Could not load full details',
            description: 'The server response was incomplete.',
            variant: 'error',
          })
        }
      })
      .catch((e) => {
        if (e?.name === 'AbortError' || controller.signal.aborted) return
        toast({
          title: 'Failed to load details',
          description: e.message || 'You can still see data from the list.',
          variant: 'error',
        })
      })
      .finally(() => {
        if (!controller.signal.aborted) setDetailLoading(false)
      })
  }

  function openApprove(row) {
    setActionRow(row)
    setActionRemarks('')
    setApproveOpen(true)
  }

  function openReject(row) {
    setActionRow(row)
    setActionRemarks('')
    setRejectOpen(true)
  }

  const updateOvertimeRowAfterAction = useCallback((requestId, patch) => {
    const id = String(requestId)
    const applyPatch = (row) => {
      if (String(row?.id ?? row?.request_id) !== id) return row
      const nextStatus = patch.status ?? row.status
      const displayStatus =
        nextStatus === 'approved'
          ? 'HR Approved'
          : nextStatus === 'rejected'
          ? 'Rejected'
          : patch.display_status ?? row.display_status
      return {
        ...row,
        ...patch,
        status: nextStatus,
        display_status: displayStatus,
        actor_can_approve: false,
        actor_can_reject: false,
        can_approve: false,
        can_reject: false,
      }
    }
    setAllItems((rows) => rows.map(applyPatch))
    setMineItems((rows) => rows.map(applyPatch))
    setDetail((current) => (current && String(current?.id ?? current?.request_id) === id ? applyPatch(current) : current))
  }, [])

  async function submitApprove() {
    if (!actionRow) return
    setActionSubmitting(true)
    try {
      const res = await updateAdminOvertimeStatus(actionRow.id, 'approved', actionRemarks)
      toast({ title: 'Approval recorded', variant: 'success' })
      setApproveOpen(false)
      setViewOpen(false)
      setDetail(null)
      updateOvertimeRowAfterAction(actionRow.id, {
        status: res.status ?? 'approved',
        approval_stage: res.approval_stage,
      })
      notifyPendingApprovalsChanged()
    } catch (e) {
      toast({ title: 'Failed', description: e.message, variant: 'error' })
    } finally {
      setActionSubmitting(false)
    }
  }

  async function submitBulkApprove() {
    if (bulkSelection.effectiveSelectedCount === 0) return
    setBulkConfirmOpen(false)
    setBulkApproving(true)
    setBulkProgress(null)
    let progressTimer = null
    try {
      const payload = bulkSelection.buildBulkApprovePayload(bulkApproveRemarks)
      if (payload.bulk_token) {
        progressTimer = window.setInterval(() => {
          getOvertimeBulkProgress(payload.bulk_token)
            .then(setBulkProgress)
            .catch(() => {})
        }, 300)
      }
      const res = await bulkApproveAdminOvertime(payload)
      const approved = Number(res?.approved_count || 0)
      const skipped = Number(res?.skipped_count || 0)
      const failed = Number(res?.failed_count || 0)
      const failedItems = Array.isArray(res?.failed_items) ? res.failed_items : []
      toast({
        title: 'Bulk approval complete',
        description: `${approved} approved${skipped || failed ? `, ${skipped + failed} skipped/failed` : ''}.`,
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
      const approvedIds = new Set((res?.approved_ids || []).map((id) => String(id)))
      bulkSelection.clearSelection()
      if (approvedIds.size > 0) {
        setAllItems((rows) =>
          allStatus === 'pending'
            ? rows.filter((row) => !approvedIds.has(String(row?.id)))
            : rows.map((row) =>
                approvedIds.has(String(row?.id))
                  ? { ...row, status: 'approved', display_status: 'HR Approved', actor_can_approve: false, actor_can_reject: false }
                  : row
              )
        )
      } else if (!bulkSelection.selectAllMatching) {
        const selectedIds = new Set([...bulkSelection.selectedIds].map((id) => String(id)))
        setAllItems((rows) =>
          allStatus === 'pending'
            ? rows.filter((row) => !selectedIds.has(String(row?.id)))
            : rows.map((row) =>
                selectedIds.has(String(row?.id))
                  ? { ...row, status: 'approved', display_status: 'HR Approved', actor_can_approve: false, actor_can_reject: false }
                  : row
              )
        )
      }
    } catch (e) {
      toast({ title: 'Bulk approval failed', description: e.message, variant: 'error' })
    } finally {
      if (progressTimer) window.clearInterval(progressTimer)
      setBulkApproving(false)
    }
  }

  async function submitReject() {
    if (!actionRow || !actionRemarks.trim()) return
    setActionSubmitting(true)
    try {
      const res = await updateAdminOvertimeStatus(actionRow.id, 'rejected', actionRemarks)
      toast({ title: 'Request rejected', variant: 'success' })
      setRejectOpen(false)
      setViewOpen(false)
      setDetail(null)
      updateOvertimeRowAfterAction(actionRow.id, {
        status: res.status ?? 'rejected',
        approval_stage: res.approval_stage ?? 'rejected',
        rejection_note: actionRemarks,
      })
      notifyPendingApprovalsChanged()
    } catch (e) {
      toast({ title: 'Failed', description: e.message, variant: 'error' })
    } finally {
      setActionSubmitting(false)
    }
  }

  async function handleExportCsv() {
    setExportingCsv(true)
    try {
      const blob = await exportAdminOvertimeCsv({
        from_date: allFrom || undefined,
        to_date: allTo || undefined,
        status: allStatus !== 'all' ? allStatus : undefined,
      })
      const url = URL.createObjectURL(blob)
      const a = document.createElement('a')
      a.href = url
      a.download = `overtime-${allFrom || ''}-${allTo || ''}.csv`
      document.body.appendChild(a)
      a.click()
      document.body.removeChild(a)
      URL.revokeObjectURL(url)
    } catch (e) {
      toast({ title: 'Export failed', description: e.message, variant: 'error' })
    } finally {
      setExportingCsv(false)
    }
  }

  function canEditPendingOvertime(row) {
    if (!row || row.status !== 'pending') return false
    const stage = row.approval_stage
    return !stage || stage === 'pending_first'
  }

  async function openEdit(row) {
    if (!canEditPendingOvertime(row)) return
    setEditId(row.id)
    setEditStartTime(toTimeInputValue(row.start_time || row.schedule_end))
    setEditEndTime(toTimeInputValue(row.end_time || row.expected_end_time))
    setEditCategory(row.ot_type || 'regular')
    setEditReason(row.reason || '')
    setEditPhOtRule(row.ph_ot_rule || 'ORD')
    setEditFileAttachments([])
    setEditError(null)
    setEditOpen(true)
    try {
      const ctx = await getMyOvertimeRequestContext(row.date)
      const opts = Array.isArray(ctx.ph_ot_rule_options) ? ctx.ph_ot_rule_options : []
      setEditPhRuleOptions(opts)
      const valid = opts.some((o) => o.code === row.ph_ot_rule)
      if (row.ph_ot_rule && valid) {
        setEditPhOtRule(row.ph_ot_rule)
      } else if (ctx.default_ph_ot_rule) {
        setEditPhOtRule(String(ctx.default_ph_ot_rule))
      }
    } catch {
      setEditPhRuleOptions([])
    }
  }

  async function handleEditSubmit(e) {
    e.preventDefault()
    if (!editId || editReason.trim().length < 10) return
    setEditSubmitting(true)
    setEditError(null)
    try {
      await updateMyOvertimeRequest(editId, {
        start_time: editStartTime,
        end_time: editEndTime,
        category: editCategory,
        ph_ot_rule: editPhOtRule,
        reason: editReason.trim(),
        attachments: editFileAttachments.filter((f) => f instanceof File),
      })
      setEditOpen(false)
      await loadMine()
      if (tab === 'all') await loadAll()
    } catch (err) {
      setEditError(err.message)
    } finally {
      setEditSubmitting(false)
    }
  }

  async function handleDelete() {
    const row = deleteDialog.row
    if (!row?.id) return
    if (!row.actor_can_delete) return
    setDeleteSubmitting(true)
    try {
      if (tab === 'all' && canSeeAllTab) {
        await deleteAdminOvertimeRequest(row.id)
      } else {
        await cancelMyOvertimeRequest(row.id)
      }
      toast({ title: 'Deleted', description: 'The overtime request was deleted.', variant: 'success' })
      setDeleteDialog({ open: false, row: null })
      if (detail?.id && Number(detail.id) === Number(row.id)) {
        setViewOpen(false)
        setDetail(null)
      }
      await loadMine()
      if (tab === 'all') await loadAll()
    } catch (e) {
      toast({ title: 'Failed', description: e.message, variant: 'error' })
    } finally {
      setDeleteSubmitting(false)
    }
  }

  const title = isHr ? 'Overtime' : 'Overtime Requests'
  const subtitle = isHr
    ? 'File, track, and approve overtime requests with the same multi-step flow as correction requests.'
    : 'File advance or post-shift overtime. Requests route through your line manager then Admin (HR) for final approval.'

  return (
    <Motion.div
      className="min-h-[calc(100vh-6rem)] min-w-0 max-w-full space-y-6 overflow-x-hidden px-1 py-4 @sm:px-0 @sm:py-6"
      initial={{ opacity: 0, y: 10 }}
      animate={{ opacity: 1, y: 0 }}
      transition={{ duration: 0.25, ease: [0.23, 1, 0.32, 1] }}
    >
      <div className="mx-auto w-full max-w-full space-y-8 px-1 @sm:px-0">
        <header className="flex flex-col gap-6 border-b border-border/70 pb-8 @lg:flex-row @lg:items-end @lg:justify-between">
          <div className="max-w-2xl space-y-3">
            <p className="text-[11px] font-bold uppercase tracking-[0.18em] text-brand">
              {isHr ? 'HR' : 'My workspace'}
            </p>
            <h1 className="text-2xl font-bold tracking-tight text-foreground @sm:text-3xl @md:text-4xl">{title}</h1>
            <p className="max-w-2xl text-[15px] leading-relaxed text-muted-foreground">{subtitle}</p>
            <Button
              type="button"
              variant="ghost"
              size="sm"
              className="h-8 w-fit gap-2 px-0 text-sm font-semibold text-muted-foreground hover:bg-transparent hover:text-brand"
              onClick={() => setApprovalInfoOpen(true)}
              aria-label="View approval chain information"
            >
              <Info className="size-4 text-brand" />
              Approval chain info
              <ChevronRight className="size-4" />
            </Button>
          </div>
          <div className="flex w-full flex-wrap items-center gap-3 @lg:w-auto @lg:justify-end">
            {!isHr && (
              <div className="flex h-11 w-full items-center justify-center overflow-hidden rounded-lg border border-border/80 bg-card shadow-sm @lg:w-auto">
                <Button
                  type="button"
                  variant="ghost"
                  size="icon"
                  className="size-11 shrink-0 rounded-none border-r border-border/70 hover:bg-brand/10 hover:text-brand"
                  onClick={goPrevMonth}
                  aria-label="Previous month"
                >
                  <ChevronLeft className="size-4" />
                </Button>
                <button
                  type="button"
                  onClick={goThisMonth}
                  className="inline-flex h-11 min-w-0 flex-1 items-center justify-center gap-2 truncate px-4 text-center text-sm font-semibold tabular-nums tracking-tight text-foreground transition-colors hover:bg-brand/10 hover:text-brand @lg:w-[13rem]"
                  aria-label="Jump to current month"
                >
                  <Calendar className="size-4 shrink-0" />
                  {new Date(`${monthFrom}T12:00:00`).toLocaleDateString('en-PH', { month: 'long', year: 'numeric' })}
                </button>
                <Button
                  type="button"
                  variant="ghost"
                  size="icon"
                  className="size-11 shrink-0 rounded-none border-l border-border/70 hover:bg-brand/10 hover:text-brand"
                  onClick={goNextMonth}
                  aria-label="Next month"
                >
                  <ChevronRight className="size-4" />
                </Button>
              </div>
            )}
            <Button
              type="button"
              variant="outline"
              className={cn(employeeOvertimeOutlineButtonClass, 'flex-1 @lg:flex-initial')}
              onClick={() => loadMine()}
              disabled={loadingMine}
            >
              {loadingMine ? <Loader2 className="size-4 animate-spin" /> : <RefreshCw className="size-4" />}
              Refresh
            </Button>
            <Button
              type="button"
              className={cn(employeeOvertimePrimaryButtonClass, 'flex-1 @lg:flex-initial')}
              onClick={() => openFile()}
            >
              <Plus className="size-4" />
              File New Overtime
            </Button>
          </div>
        </header>

        {!isHr && tab === 'mine' && (
          <Card className={cn(employeeOvertimeCardClass, 'w-full min-w-0 overflow-hidden')}>
            <CardHeader className="px-4 py-5 @sm:px-5 md:px-6">
              <div className="flex flex-col gap-4 @lg:flex-row @lg:items-start @lg:justify-between">
                <div className="flex items-start gap-3">
                  <span className="flex size-10 shrink-0 items-center justify-center rounded-full bg-brand/10 text-brand dark:bg-brand/15">
                    <Timer className="size-5" aria-hidden />
                  </span>
                  <div className="min-w-0 space-y-2">
                    <div className="flex flex-wrap items-center gap-2">
                      <CardTitle className="text-xl font-semibold tracking-tight text-foreground">Unfiled OT (clock)</CardTitle>
                      {unfiledRows.some((row) => row.isNew) ? (
                        <Badge className="rounded-full border border-emerald-500/20 bg-emerald-100 px-2.5 py-0.5 text-[11px] font-black uppercase tracking-wide text-emerald-700 shadow-none dark:bg-emerald-950/45 dark:text-emerald-200">
                          NEW
                        </Badge>
                      ) : null}
                    </div>
                    <CardDescription className="space-y-1 text-sm leading-relaxed text-muted-foreground">
                      <span className="block">Detected from your clock logs for the current month.</span>
                      <span className="block">Shows 4 items per page in a 2-column layout.</span>
                    </CardDescription>
                  </div>
                </div>
                {unfiledRows.length > 0 ? (
                  <div className="flex shrink-0 items-center gap-2 text-xs font-semibold text-muted-foreground">
                    <span className="tabular-nums">
                      {unfiledRows.length} item{unfiledRows.length === 1 ? '' : 's'}
                    </span>
                    {totalUnfiledPages > 1 ? (
                      <span className="tabular-nums">• Page {unfiledPage} of {totalUnfiledPages}</span>
                    ) : null}
                  </div>
                ) : null}
              </div>
            </CardHeader>
            <CardContent className="space-y-3 px-4 pb-5 @sm:px-5 md:px-6">
              {unfiledLoading ? (
                <div className="flex items-center gap-2 text-sm text-muted-foreground">
                  <Loader2 className="size-4 animate-spin" />
                  Detecting unfiled OT…
                </div>
              ) : unfiledRows.length === 0 ? (
                  <div className="rounded-xl border border-border/60 bg-muted/20 px-4 py-3 text-sm text-muted-foreground">
                    No unfiled clock OT detected for this month.
                  </div>
                ) : (
                <>
                <div className="grid gap-3 @lg:grid-cols-2">
                  {visibleUnfiledRows.map((r) => {
                    const segments = []
                    const rowDate = normalizeAttendanceDateYmd(r.date) || String(r.date ?? '').trim().slice(0, 10)
                    const preMerged = r.pre ? { ...r.pre, key: 'pre_shift' } : null
                    const postMerged = r.post ? { ...r.post, key: 'post_shift' } : null
                    if (preMerged) {
                      const b = resolveOtClockSegmentBounds(preMerged)
                      if (b.start && b.end && b.key === 'pre_shift') {
                        segments.push({
                          key: 'pre_shift',
                          start_time: b.start,
                          end_time: b.end,
                          minutes: Number(r.pre?.minutes ?? 0) || 0,
                          hours: typeof r.pre?.hours === 'number' ? r.pre.hours : roundHours1((Number(r.pre?.minutes) || 0) / 60),
                          label: 'Pre-shift',
                        })
                      }
                    }
                    if (postMerged) {
                      const b = resolveOtClockSegmentBounds(postMerged)
                      if (b.start && b.end && b.key === 'post_shift') {
                        segments.push({
                          key: 'post_shift',
                          start_time: b.start,
                          end_time: b.end,
                          minutes: Number(r.post?.minutes ?? 0) || 0,
                          hours:
                            typeof r.post?.hours === 'number' ? r.post.hours : roundHours1((Number(r.post?.minutes) || 0) / 60),
                          label: 'Post-shift',
                        })
                      }
                    }
                    const preferred = segments.find((s) => s.key === 'post_shift') || segments[0] || null
                    const startPrefill = preferred?.start_time || ''
                    const endPrefill = preferred?.end_time || ''
                    const totalHours = roundHours1(
                      segments.reduce((sum, seg) => sum + (Number(seg.hours) || 0), 0)
                    )
                    return (
                      <div key={rowDate} className="rounded-xl border border-border/70 bg-card p-4 shadow-sm dark:border-white/10">
                        <div className="flex items-start justify-between gap-3">
                          <div className="min-w-0">
                            <div className="flex flex-wrap items-center gap-2">
                              <p className="text-base font-semibold tracking-tight text-foreground">
                                {formatDateShort(`${rowDate}T12:00:00`)}
                              </p>
                              {r.isNew ? (
                                <Badge className="rounded-full border border-emerald-500/20 bg-emerald-100 px-2 py-0 text-[10px] font-black uppercase tracking-wide text-emerald-700 shadow-none dark:bg-emerald-950/45 dark:text-emerald-200">
                                  NEW
                                </Badge>
                              ) : null}
                            </div>
                            <p className="mt-0.5 text-xs uppercase tracking-wide text-muted-foreground">
                              Unfiled OT (clock)
                            </p>
                          </div>
                          <Badge className="shrink-0 rounded-lg border border-brand/15 bg-brand/10 px-2.5 py-1 text-xs font-semibold text-brand shadow-none dark:bg-brand/15">
                            {totalHours}h total
                          </Badge>
                        </div>

                        <div className="mt-3 space-y-2">
                          {segments.map((seg) => {
                            const range = formatOtRange12h(seg.start_time, seg.end_time) || `${seg.start_time} - ${seg.end_time}`
                            return (
                              <div
                                key={`${rowDate}-${seg.key}`}
                                className="flex items-center justify-between rounded-lg border border-border/60 bg-background/70 px-3 py-2 shadow-sm dark:bg-background/35"
                              >
                                <div className="min-w-0">
                                  <p className="text-sm font-medium text-foreground">{segmentUiLabel(seg.key)}</p>
                                  <p className="text-xs tabular-nums text-muted-foreground">{range}</p>
                                </div>
                                <span className="shrink-0 text-sm font-semibold tabular-nums text-foreground">{seg.hours}h</span>
                              </div>
                            )
                          })}
                        </div>

                        <div className="mt-4 flex flex-wrap gap-3">
                          {segments.length === 1 && (
                            <Button
                              type="button"
                              size="sm"
                              variant="outline"
                              className="h-10 flex-1 rounded-lg border-border/80 bg-card font-semibold text-foreground hover:bg-brand/10 hover:text-brand"
                              onClick={() =>
                                openFile({
                                  date: rowDate,
                                  start_time: startPrefill,
                                  end_time: endPrefill,
                                  segments,
                                })
                              }
                            >
                              Open form
                            </Button>
                          )}
                          {segments.map((seg) => (
                            <Button
                              key={`${rowDate}-file-${seg.key}`}
                              type="button"
                              size="sm"
                              variant={seg.key === 'pre_shift' ? 'outline' : 'default'}
                              className={cn(
                                'h-10 flex-1 rounded-lg font-semibold',
                                seg.key === 'pre_shift'
                                  ? 'border-brand/25 bg-brand/10 text-brand hover:bg-brand/15 dark:bg-brand/15'
                                  : 'bg-brand text-brand-foreground hover:bg-brand-strong'
                              )}
                              onClick={() =>
                                openFile({
                                  date: rowDate,
                                  start_time: seg.start_time,
                                  end_time: seg.end_time,
                                  segments: [seg],
                                })
                              }
                            >
                              {seg.key === 'pre_shift' ? 'File pre-shift' : 'File post-shift'}
                            </Button>
                          ))}
                        </div>
                      </div>
                    )
                  })}
                </div>
                {totalUnfiledPages > 1 ? (
                  <div className="mt-4 flex items-center justify-center gap-2 border-t border-border/50 pt-4">
                    <Button
                      type="button"
                      variant="outline"
                      size="icon"
                      className="size-9 rounded-lg"
                      disabled={unfiledPage <= 1}
                      onClick={() => setUnfiledPage((page) => Math.max(1, page - 1))}
                    >
                      <ChevronLeft className="size-4" aria-hidden />
                    </Button>
                    <span className="flex h-9 min-w-9 items-center justify-center rounded-lg bg-brand px-3 text-sm font-bold tabular-nums text-brand-foreground shadow-sm">
                      {unfiledPage}
                    </span>
                    <Button
                      type="button"
                      variant="outline"
                      size="icon"
                      className="size-9 rounded-lg"
                      disabled={unfiledPage >= totalUnfiledPages}
                      onClick={() => setUnfiledPage((page) => Math.min(totalUnfiledPages, page + 1))}
                    >
                      <ChevronRight className="size-4" aria-hidden />
                    </Button>
                  </div>
                ) : null}
                </>
              )}
            </CardContent>
          </Card>
        )}

        {canSeeAllTab && (
          <div className="flex flex-wrap gap-2">
            <div
              className="inline-flex min-w-0 flex-wrap gap-2 rounded-2xl border border-border/70 bg-muted/30 p-1 shadow-inner"
              role="tablist"
              aria-label="Overtime views"
            >
              {!isAdminHr ? (
                <>
                  <button
                    type="button"
                    role="tab"
                    aria-selected={tab === 'mine'}
                    onClick={() => setTab('mine')}
                    className={cn(
                      'rounded-xl px-5 py-2.5 text-sm font-semibold transition-all',
                      tab === 'mine'
                        ? 'bg-card text-foreground shadow-sm ring-1 ring-border/70'
                        : 'text-muted-foreground hover:bg-background hover:text-foreground'
                    )}
                  >
                    My Filings
                  </button>
                  <button
                    type="button"
                    role="tab"
                    aria-selected={tab === 'all'}
                    onClick={() => {
                      setTab('all')
                      setAllPage(1)
                    }}
                    className={cn(
                      'rounded-xl px-5 py-2.5 text-sm font-semibold transition-all',
                      tab === 'all'
                        ? 'bg-card text-foreground shadow-sm ring-1 ring-border/70'
                        : 'text-muted-foreground hover:bg-background hover:text-foreground'
                    )}
                  >
                    <span className="inline-flex items-center">
                      {allOvertimeTabLabel}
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
                    onClick={() => {
                      setTab('all')
                      setAllPage(1)
                    }}
                    className={cn(
                      'rounded-xl px-5 py-2.5 text-sm font-semibold transition-all',
                      tab === 'all'
                        ? 'bg-card text-foreground shadow-sm ring-1 ring-border/70'
                        : 'text-muted-foreground hover:bg-background hover:text-foreground'
                    )}
                  >
                    <span className="inline-flex items-center">
                      {allOvertimeTabLabel}
                      <ApprovalQueueTabBadge count={approvalQueueBadgeCount} />
                    </span>
                  </button>
                  <button
                    type="button"
                    role="tab"
                    aria-selected={tab === 'mine'}
                    onClick={() => setTab('mine')}
                    className={cn(
                      'rounded-xl px-5 py-2.5 text-sm font-semibold transition-all',
                      tab === 'mine'
                        ? 'bg-card text-foreground shadow-sm ring-1 ring-border/70'
                        : 'text-muted-foreground hover:bg-background hover:text-foreground'
                    )}
                  >
                    My Filings
                  </button>
                </>
              )}
            </div>
          </div>
        )}

        <Card className={cn(employeeOvertimeCardClass, 'w-full min-w-0 overflow-hidden')}>
          <CardHeader className="px-4 py-5 @sm:px-5 md:px-6">
            <div className="flex items-start gap-3">
              <span className="flex size-10 shrink-0 items-center justify-center rounded-full bg-brand/10 text-brand dark:bg-brand/15">
                <CalendarDays className="size-5" aria-hidden />
              </span>
              <div className="min-w-0 space-y-2">
                <CardTitle className="text-xl font-semibold tracking-tight text-foreground">Requests</CardTitle>
                <CardDescription className="text-sm leading-relaxed text-muted-foreground">
                  {tab === 'mine'
                    ? 'Your overtime filings and their current stage in the approval chain.'
                    : isAdminHr
                      ? 'All overtime filings. Approve or reject when you are the current approver.'
                      : 'Overtime filings in your approval scope. Approve or reject when you are the current approver.'}
                </CardDescription>
              </div>
            </div>
          </CardHeader>
          <CardContent className="p-0">
            {tab === 'all' && canSeeAllTab && (
              <div className="flex flex-col gap-5 border-b border-border/40 px-4 py-5 @sm:px-6 md:px-8">
                <div
                  className="inline-flex min-w-0 flex-wrap gap-2 rounded-2xl border border-slate-200/80 bg-white p-1 shadow-inner dark:border-slate-700 dark:bg-slate-900/40"
                  role="group"
                  aria-label="Filter by status"
                >
                  {STATUS_CHIPS.map(({ value, label }) => (
                    <button
                      key={value}
                      type="button"
                      onClick={() => {
                        setAllStatus(value)
                        setAllPage(1)
                      }}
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
                <BulkApproveToolbar
                  idPrefix="ot-bulk"
                  className="w-full"
                  dateFrom={allFrom}
                  dateTo={allTo}
                  onDateFromChange={setAllFrom}
                  onDateToChange={setAllTo}
                  onApplyFilters={() => {
                    setAllPage(1)
                    loadAll()
                  }}
                  applyingFilters={loadingAll}
                  onExportCsv={canExport ? handleExportCsv : undefined}
                  exportingCsv={exportingCsv}
                  exportDisabled={allItems.length === 0}
                  showBulkActions={canApproveOvertime}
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
              </div>
            )}

            {tab === 'mine' && (
              <div className="flex flex-col gap-4 border-b border-border/40 px-4 py-5 @sm:px-6 md:px-8">
                <div className="flex flex-col gap-3 @lg:flex-row @lg:items-center @lg:justify-between">
                  <div
                    className="inline-flex min-w-0 flex-wrap gap-2 rounded-2xl border border-slate-200/80 bg-white p-1 shadow-inner dark:border-slate-700 dark:bg-slate-900/40"
                    role="group"
                    aria-label="Filter my overtime requests by status"
                  >
                    {STATUS_CHIPS.map(({ value, label }) => (
                      <button
                        key={value}
                        type="button"
                        onClick={() => {
                          setMineStatus(value)
                          setMinePage(1)
                        }}
                        className={cn(
                          'rounded-xl px-4 py-2.5 text-sm font-semibold transition-all',
                          mineStatus === value
                            ? 'bg-slate-900 text-white shadow-md dark:bg-white dark:text-slate-900'
                            : 'text-muted-foreground hover:bg-slate-50 hover:text-foreground dark:hover:bg-slate-800/80'
                        )}
                      >
                        {label}
                        {mineCounts && value !== 'all' ? (
                          <span className="ml-2 rounded-full bg-black/10 px-1.5 py-0.5 text-[11px] dark:bg-white/15">
                            {mineCounts[value] ?? 0}
                          </span>
                        ) : null}
                      </button>
                    ))}
                  </div>
                  {loadingMine && mineItems.length > 0 ? (
                    <span className="inline-flex items-center gap-2 text-xs font-semibold text-muted-foreground">
                      <Loader2 className="size-3.5 animate-spin" />
                      Updating
                    </span>
                  ) : null}
                </div>

                <div className="grid gap-3 @lg:grid-cols-[minmax(15rem,1fr)_13rem_9rem]">
                  <div className="relative">
                    <Input
                      value={mineSearchInput}
                      onChange={(event) => setMineSearchInput(event.target.value)}
                      placeholder="Search reason or category..."
                      className="h-11 rounded-xl border-border/80 bg-background pl-10 text-sm font-medium shadow-sm dark:bg-background/40"
                    />
                    <Info className="pointer-events-none absolute left-3 top-1/2 size-4 -translate-y-1/2 text-muted-foreground/70" aria-hidden />
                  </div>
                  <Select
                    value={mineDateFilter}
                    onValueChange={(value) => {
                      setMineDateFilter(value)
                      setMinePage(1)
                    }}
                  >
                    <SelectTrigger className="h-11 rounded-xl border-border/80 bg-background text-sm font-semibold shadow-sm dark:bg-background/40">
                      <SelectValue />
                    </SelectTrigger>
                    <SelectContent>
                      {EMPLOYEE_OT_DATE_FILTERS.map((item) => (
                        <SelectItem key={item.value} value={item.value}>
                          {item.label}
                        </SelectItem>
                      ))}
                    </SelectContent>
                  </Select>
                  <Select
                    value={String(minePerPage)}
                    onValueChange={(value) => {
                      setMinePerPage(Number(value))
                      setMinePage(1)
                    }}
                  >
                    <SelectTrigger className="h-11 rounded-xl border-border/80 bg-background text-sm font-semibold shadow-sm dark:bg-background/40">
                      <SelectValue />
                    </SelectTrigger>
                    <SelectContent>
                      {EMPLOYEE_OT_PAGE_SIZES.map((size) => (
                        <SelectItem key={size} value={String(size)}>
                          {size} rows
                        </SelectItem>
                      ))}
                    </SelectContent>
                  </Select>
                </div>
                <div className="flex flex-wrap items-center gap-2 text-xs text-muted-foreground">
                  <span className="font-semibold tabular-nums">{minePagination?.total ?? mineCounts?.total ?? 0}</span>
                  <span>matching request{(minePagination?.total ?? mineCounts?.total ?? 0) === 1 ? '' : 's'}</span>
                  {mineSearchInput.trim().length === 1 ? <span>• Type at least 2 characters to search.</span> : null}
                </div>
              </div>
            )}

            {loading && activeItems.length === 0 ? (
              <div className="flex items-center justify-center py-24 text-muted-foreground">
                <Loader2 className="size-8 animate-spin" />
              </div>
            ) : activeItems.length === 0 ? (
              <div className="flex flex-col items-center justify-center px-6 py-20 text-center">
                <Motion.div
                  initial={{ scale: 0.92, opacity: 0 }}
                  animate={{ scale: 1, opacity: 1 }}
                  transition={{ type: 'spring', stiffness: 260, damping: 22 }}
                  className="mb-6 flex size-24 items-center justify-center rounded-3xl border border-dashed border-slate-300/90 bg-gradient-to-br from-slate-50 to-white shadow-inner dark:border-slate-600 dark:from-slate-900/50 dark:to-slate-950/30"
                >
                  <Inbox className="size-11 text-slate-400 dark:text-slate-500" aria-hidden />
                </Motion.div>
                <div className="flex items-center gap-2 text-xl font-semibold tracking-tight text-slate-900 dark:text-slate-50">
                  <Sparkles className="size-6 text-amber-500" aria-hidden />
                  No overtime requests
                </div>
                <p className="mt-3 max-w-md text-sm leading-relaxed text-slate-600 dark:text-slate-400">
                  {tab === 'mine'
                    ? 'You have not filed overtime yet. Use File New Overtime to submit one.'
                    : 'Adjust filters or date range to see records.'}
                </p>
              </div>
            ) : (
              <AnimatedSection delay={0.05}>
                <div className="w-full min-w-0 max-w-full overflow-hidden px-4 pb-8 pt-2 @sm:px-5 md:px-6">
                  <div className="space-y-3 p-1 md:hidden @sm:p-2">
                    {activeItems.map((row) => {
                      const profileTo =
                        canViewEmployeeProfile && (row.requested_by_id || row.employee_id)
                          ? hrPanelPath(hrBase, `employees/${row.requested_by_id || row.employee_id}`)
                          : null
                      return (
                        <OvertimeRequestMobileCard
                          key={row.id}
                          row={row}
                          tab={tab}
                          showRequesterColumn={showRequesterColumn}
                          showBulkCheckbox={showBulkCheckbox}
                          bulkSelection={bulkSelection}
                          bulkApproving={bulkApproving}
                          profileTo={profileTo}
                          canViewEmployeeProfile={canViewEmployeeProfile}
                          canEdit={canEditPendingOvertime(row)}
                          canAct={showOvertimeActions(row, canApproveOvertime)}
                          onView={() => openView(row)}
                          onEdit={() => openEdit(row)}
                          onDelete={() => setDeleteDialog({ open: true, row })}
                          onApprove={() => openApprove(row)}
                          onReject={() => openReject(row)}
                          loadDocuments={loadOvertimeDocuments}
                        />
                      )
                    })}
                  </div>
                  <div
                    className={cn(
                      'hidden w-full min-w-0 max-w-full rounded-2xl border border-border/70 bg-card shadow-sm dark:border-white/10 md:block',
                      showRequesterColumn ? requestModuleOtAdminTableScrollClass : requestModuleTableScrollWrapClass,
                    )}
                  >
                  <Table className={overtimeTableClass}>
                    <colgroup>
                      {showBulkCheckbox ? <col className="w-10" /> : null}
                      <col className="w-[4.5rem]" />
                      {showRequesterColumn ? <col className="min-w-[9.5rem]" /> : null}
                      <col className={requestModuleOtDateColClass} />
                      <col className={requestModuleOtTimeRangeColClass} />
                      <col className="w-[4.75rem]" />
                      <col className="w-[6rem]" />
                      {!showRequesterColumn ? <col className="min-w-[9rem]" /> : null}
                      <col className="min-w-[5.5rem]" />
                      <col className="min-w-[10rem]" />
                      <col className={requestModuleOtStatusColClass} />
                      <col className={requestModuleApproverColClass} />
                      <col className={requestModuleDateFiledColClass} />
                      <col className={requestModuleActionsColClass} />
                    </colgroup>
                    <TableHeader>
                      <TableRow className={cn(requestModuleHeadRowClass, 'sticky top-0 z-10 backdrop-blur supports-backdrop-filter:bg-muted/80 dark:supports-backdrop-filter:bg-card/90')}>
                        {showBulkCheckbox ? (
                          <TableHead className={cn(requestModuleThClass, 'w-10 px-3')}>
                            <Checkbox
                              checked={
                                bulkSelection.headerCheckboxIndeterminate
                                  ? 'indeterminate'
                                  : bulkSelection.headerCheckboxChecked
                              }
                              disabled={pageBulkRows.length === 0 || bulkApproving}
                              onCheckedChange={bulkSelection.togglePageSelectAll}
                              aria-label="Select all pending overtime requests on this page"
                            />
                          </TableHead>
                        ) : null}
                        <TableHead className={requestModuleThClass}>ID</TableHead>
                        {showRequesterColumn ? (
                          <TableHead className={requestModuleThClass}>Requester</TableHead>
                        ) : null}
                        <TableHead className={cn(requestModuleThClass, requestModuleOtDateColClass, 'whitespace-nowrap')}>
                          Date
                        </TableHead>
                        <TableHead className={cn(requestModuleThClass, requestModuleOtTimeRangeColClass, 'whitespace-nowrap')}>
                          Time range
                        </TableHead>
                        <TableHead className={requestModuleThClass}>OT hours</TableHead>
                        <TableHead
                          className={cn(
                            requestModuleThClass,
                            showRequesterColumn && requestModuleOtAdminOptionalColClass,
                          )}
                        >
                          Category
                        </TableHead>
                        {!showRequesterColumn ? (
                          <TableHead className={requestModuleThClass}>PH pay rule</TableHead>
                        ) : null}
                        <TableHead className={requestModuleThClass}>Preview</TableHead>
                        <TableHead className={requestModuleThClass}>Reason / remarks</TableHead>
                        <TableHead className={cn(requestModuleThClass, requestModuleOtStatusColClass, 'whitespace-nowrap')}>
                          Status
                        </TableHead>
                        <TableHead className={requestModuleApproverThPlainClass}>Approver</TableHead>
                        <TableHead className={requestModuleDateFiledThPlainClass}>Date requested</TableHead>
                        <TableHead
                          className={showRequesterColumn ? requestModuleActionsThClass : requestModuleActionsThPlainClass}
                        >
                          Actions
                        </TableHead>
                      </TableRow>
                    </TableHeader>
                    <TableBody>
                      {activeItems.map((row, rowIdx) => {
                        const profileTo =
                          canViewEmployeeProfile && (row.requested_by_id || row.employee_id)
                            ? hrPanelPath(hrBase, `employees/${row.requested_by_id || row.employee_id}`)
                            : null
                        const filed = row.filed_at || row.created_at
                        return (
                          <TableRow
                            key={row.id}
                            className={requestModuleRowClass(rowIdx, 'text-sm leading-relaxed')}
                          >
                            {showBulkCheckbox ? (
                              <TableCell className={cn(requestModuleTdClass, 'w-10 px-3')}>
                                <Checkbox
                                  checked={bulkSelection.isRowSelected(row)}
                                  disabled={row.status !== 'pending' || !row.actor_can_approve || bulkApproving}
                                  onCheckedChange={() => bulkSelection.toggleRow(row)}
                                  aria-label={`Select overtime request #${row.id}`}
                                />
                              </TableCell>
                            ) : null}
                            <TableCell className={cn(requestModuleTdClass, 'font-mono font-semibold tabular-nums')}>
                              #{row.id}
                            </TableCell>
                            {showRequesterColumn ? (
                              <TableCell className={requestModuleTdClass}>
                                <RequesterCell
                                  item={row}
                                  profileTo={profileTo}
                                  avatarLinkable={Boolean(profileTo)}
                                  compact
                                />
                              </TableCell>
                            ) : null}
                            <TableCell className={requestModuleOtDateCellClass}>
                              {row.date ? formatTableDate(`${row.date}T12:00:00`) : '—'}
                            </TableCell>
                            <TableCell className={requestModuleOtTimeRangeCellClass}>
                              {formatOvertimeTimeRange(row)}
                            </TableCell>
                            <TableCell className={cn(requestModuleTdMutedClass, 'font-mono text-base font-semibold text-foreground')}>
                              {formatOtHoursDisplay(row)}
                            </TableCell>
                            <TableCell
                              className={cn(
                                requestModuleTdClass,
                                'text-muted-foreground',
                                showRequesterColumn && requestModuleOtAdminOptionalColClass,
                              )}
                            >
                              {otTypeLabel(row.ot_type)}
                            </TableCell>
                            {!showRequesterColumn ? (
                              <TableCell className={cn(requestModuleTdMutedClass, 'text-[13px] leading-snug')}>
                                {formatPhPayRule(row)}
                              </TableCell>
                            ) : null}
                            <TableCell className={requestModuleTdClass} onClick={(e) => e.stopPropagation()}>
                              <CorrectionReasonPreviewCell
                                item={overtimePreviewRow(row)}
                                loadDocuments={loadOvertimeDocuments}
                              />
                            </TableCell>
                            <TableCell className={requestModuleTdClass}>
                              <RemarksPreviewCell text={row.reason} />
                            </TableCell>
                            <TableCell className={requestModuleOtStatusCellClass}>
                              <OvertimeStatusCell row={row} showApprover={false} compact />
                            </TableCell>
                            <TableCell className={requestModuleApproverTdPlainClass}>
                              <ApproverAvatarNameCell {...approverFromRequestRow(row)} />
                            </TableCell>
                            <TableCell className={requestModuleDateFiledTdPlainClass}>
                              {filed ? formatTableDate(filed) : '—'}
                            </TableCell>
                            <TableCell
                              className={showRequesterColumn ? requestModuleActionsTdClass : requestModuleActionsTdPlainClass}
                            >
                              <OvertimeRowActions
                                row={row}
                                tab={tab}
                                canEdit={canEditPendingOvertime(row)}
                                canAct={showOvertimeActions(row, canApproveOvertime)}
                                onView={() => openView(row)}
                                onEdit={() => openEdit(row)}
                                onDelete={() => setDeleteDialog({ open: true, row })}
                                onApprove={() => openApprove(row)}
                                onReject={() => openReject(row)}
                              />
                            </TableCell>
                          </TableRow>
                        )
                      })}
                    </TableBody>
                  </Table>
                  </div>
                </div>
                {tab === 'all' && totalAllPages > 1 && (
                  <div className="flex items-center justify-between border-t border-border/40 px-4 pb-6 pt-5 @sm:px-6 md:px-8">
                    <div className="text-sm tabular-nums text-muted-foreground">
                      Page {allPagination?.current_page || 1} of {totalAllPages}
                    </div>
                    <div className="flex gap-2">
                      <Button
                        type="button"
                        variant="outline"
                        size="sm"
                        className="rounded-lg"
                        onClick={() => setAllPage((p) => Math.max(1, p - 1))}
                        disabled={allPage <= 1}
                      >
                        Previous
                      </Button>
                      <Button
                        type="button"
                        variant="outline"
                        size="sm"
                        className="rounded-lg"
                        onClick={() => setAllPage((p) => Math.min(totalAllPages, p + 1))}
                        disabled={allPage >= totalAllPages}
                      >
                        Next
                      </Button>
                    </div>
                  </div>
                )}
                {tab === 'mine' && activeItems.length > 0 && (
                  <div className="flex flex-col gap-3 border-t border-border/50 px-4 pb-6 pt-5 @sm:flex-row @sm:items-center @sm:justify-between @sm:px-6 md:px-8">
                    <div className="text-sm tabular-nums text-muted-foreground">
                      Page {minePagination?.current_page || minePage} of {totalMinePages}
                      {minePagination?.total != null ? ` • ${minePagination.total} total` : ''}
                    </div>
                    <div className="flex items-center justify-center gap-2">
                      <Button
                        type="button"
                        variant="outline"
                        size="icon"
                        className="size-9 rounded-lg"
                        disabled={minePage <= 1 || loadingMine}
                        onClick={() => setMinePage((p) => Math.max(1, p - 1))}
                      >
                        <ChevronLeft className="size-4" aria-hidden />
                      </Button>
                      <span className="flex size-9 items-center justify-center rounded-lg bg-brand text-sm font-bold tabular-nums text-brand-foreground shadow-sm">
                        {minePagination?.current_page || minePage}
                      </span>
                      <Button
                        type="button"
                        variant="outline"
                        size="icon"
                        className="size-9 rounded-lg"
                        disabled={minePage >= totalMinePages || loadingMine}
                        onClick={() => setMinePage((p) => Math.min(totalMinePages, p + 1))}
                      >
                        <ChevronRight className="size-4" aria-hidden />
                      </Button>
                    </div>
                  </div>
                )}
              </AnimatedSection>
            )}
          </CardContent>
        </Card>
      </div>

      {/* File new — shell matches EmployeeLeave "File new leave" dialog */}
      <Dialog
        open={fileOpen}
        onOpenChange={(o) => {
          setFileOpen(o)
          if (!o) fileModalClockPrefillRef.current = { start: '', end: '' }
        }}
      >
        <DialogContent
          showCloseButton
          overlayClassName="bg-black/55 backdrop-blur-sm dark:bg-black/70"
          closeButtonClassName={otFileModalCloseClass}
          className={otFileModalShellClass}
          innerClassName={otFileModalInnerClass}
          aria-describedby="ot-file-desc"
        >
          <div className="min-h-0 flex-1 overflow-y-auto overscroll-contain">
            <DialogHeader className="relative overflow-hidden border-b border-border/70 bg-linear-to-br from-card via-card to-brand/5 px-4 pb-4 pt-4 text-left dark:to-brand/10 sm:px-7 sm:pb-5 sm:pt-7">
              <AgcBrandLogo className="mb-4 h-8 sm:mb-6 sm:h-9" />
              <div className="relative z-10 max-w-[43rem] space-y-2 pr-10 sm:space-y-3 sm:pr-12">
                <p className="text-[10px] font-black uppercase tracking-[0.18em] text-brand sm:text-[11px]">Overtime request</p>
                <DialogTitle className="text-xl font-bold tracking-tight text-foreground sm:text-2xl">
                  File New Overtime
                </DialogTitle>
                <DialogDescription id="ot-file-desc" className="max-w-[42rem] text-sm leading-relaxed text-muted-foreground">
                  Flexible OT filing before, during, or after your shift. Example format:
                  <span className="block">
                    6:00 AM - 8:00 AM -&gt; FOR OT, 5:00 PM - 12:00 MIDNIGHT -&gt; FOR OT.
                  </span>
                </DialogDescription>
              </div>
              <OvertimeModalHeaderArt />
            </DialogHeader>

            <div className="px-4 py-4 sm:px-7 sm:py-6">
              {submitError && (
                <div className="mb-5 rounded-xl border border-destructive/30 bg-destructive/10 px-4 py-3 text-sm font-medium text-destructive dark:bg-destructive/15">
                  {submitError}
                </div>
              )}
              {contextLoading && (
                <div className="mb-5 flex items-center gap-3 rounded-xl border border-border/60 bg-muted/25 px-4 py-2.5 text-sm text-muted-foreground">
                  <Loader2 className="size-4 animate-spin" />
                  Loading schedule...
                </div>
              )}
              {contextError && (
                <div className="mb-5 rounded-xl border border-destructive/30 bg-destructive/10 px-4 py-3 text-sm font-medium text-destructive dark:bg-destructive/15">
                  {contextError}
                </div>
              )}

              <form id="ot-file-form" onSubmit={handleFileSubmit} className="space-y-5 sm:space-y-6">
                <div className="flex items-start gap-3 rounded-xl border border-brand/20 bg-brand/5 px-3 py-3 text-sm leading-relaxed text-foreground shadow-sm dark:border-brand/25 dark:bg-brand/10 sm:gap-4 sm:px-4 sm:py-4 sm:text-base">
                  <span className="mt-0.5 flex size-7 shrink-0 items-center justify-center rounded-full bg-brand text-brand-foreground">
                    <Info className="size-4" strokeWidth={2.4} aria-hidden />
                  </span>
                  <p>
                    You can file OT anytime (before, during, or after the date), including rest day, holiday, and night
                    shift.
                  </p>
                </div>

                {(selectedAssignmentContext || assignmentContextsLoading) && (
                  <div className="rounded-xl border border-border/80 bg-muted/20 px-4 py-3">
                    <p className="text-xs font-bold uppercase tracking-wide text-muted-foreground">Organization Context</p>
                    {assignmentContextsLoading ? (
                      <p className="mt-1 text-sm text-muted-foreground">Loading context...</p>
                    ) : (
                      <>
                        <p className="mt-1 text-sm font-semibold text-foreground">
                          {selectedAssignmentContext?.org_path || selectedAssignmentContext?.organization_unit_name || 'Organization'}
                        </p>
                        <p className="mt-0.5 text-xs capitalize text-muted-foreground">
                          Assignment Type: {selectedAssignmentContext?.is_primary ? 'Primary' : (selectedAssignmentContext?.assignment_type || 'Shared')}
                        </p>
                      </>
                    )}
                  </div>
                )}

                <div className="space-y-2 sm:space-y-3">
                  <Label htmlFor="otm-date" className={otModalLabelClass}>
                    Date
                  </Label>
                  <Input
                    id="otm-date"
                    type="date"
                    value={date}
                    onChange={(e) => {
                      setDate(e.target.value)
                      setSeedSegments([])
                      setSelectedSegments([])
                    }}
                    className={cn(otModalFieldClass, '[color-scheme:light] dark:[color-scheme:dark]')}
                    required
                  />
                </div>

                <div className="grid grid-cols-1 gap-4 sm:grid-cols-2 sm:gap-6">
                  <div className="space-y-2 sm:space-y-3">
                    <Label htmlFor="otm-start" className={otModalLabelClass}>
                      Start time
                    </Label>
                    <Input
                      id="otm-start"
                      type="time"
                      step={60}
                      value={startTime}
                      onChange={(e) => setStartTime(e.target.value)}
                      className={cn(otModalFieldClass, '[color-scheme:light] dark:[color-scheme:dark]')}
                      required={selectedSegments.length === 0}
                    />
                  </div>
                  <div className="space-y-2 sm:space-y-3">
                    <Label htmlFor="otm-end" className={otModalLabelClass}>
                      End time
                    </Label>
                    <Input
                      id="otm-end"
                      type="time"
                      step={60}
                      value={endTime}
                      onChange={(e) => setEndTime(e.target.value)}
                      className={cn(otModalFieldClass, '[color-scheme:light] dark:[color-scheme:dark]')}
                      required={selectedSegments.length === 0}
                    />
                  </div>
                </div>

                <div className="space-y-2 sm:space-y-3">
                  <Label className={otModalLabelClass}>PH pay condition</Label>
                  <Select value={phOtRule} onValueChange={handlePhOtRuleChange}>
                    <SelectTrigger className={cn(otModalSelectClass, 'justify-between [&>svg]:size-5 [&>svg]:text-foreground')}>
                      <div className="flex min-w-0 items-center gap-3 sm:gap-4">
                        <CalendarDays className="size-5 shrink-0 text-brand" aria-hidden />
                        <SelectValue />
                      </div>
                    </SelectTrigger>
                    <SelectContent
                      position="popper"
                      align="start"
                      className="z-[80] rounded-xl border-border/80 bg-popover p-1 text-popover-foreground shadow-xl dark:border-white/10"
                    >
                      {phRuleSelectOptions.map((opt) => (
                        <SelectItem
                          key={opt.code}
                          value={String(opt.code)}
                          className="rounded-lg px-4 py-3 text-base focus:bg-brand/10 focus:text-foreground"
                        >
                          {formatPhRuleOption(opt)}
                        </SelectItem>
                      ))}
                    </SelectContent>
                  </Select>
                </div>

                <div className="space-y-2 sm:space-y-3">
                  <Label htmlFor="otm-reason" className={otModalLabelClass}>
                    Reason (required)
                  </Label>
                  <div className="relative">
                    <Textarea
                      id="otm-reason"
                      value={reason}
                      onChange={(e) => setReason(e.target.value)}
                      rows={4}
                      maxLength={500}
                      required
                      minLength={2}
                      placeholder="Enter reason for filing overtime..."
                      className="min-h-24 resize-none rounded-xl border-border/80 bg-background px-3 pb-8 pt-3 text-base shadow-sm placeholder:text-muted-foreground focus-visible:border-brand focus-visible:ring-brand/25 sm:min-h-28 sm:px-4 sm:pb-9 sm:pt-4 dark:border-white/12 dark:bg-background/40"
                    />
                    <span className="pointer-events-none absolute bottom-3 right-3 text-xs tabular-nums text-muted-foreground sm:bottom-4 sm:right-4 sm:text-sm">
                      {reason.length} / 500
                    </span>
                  </div>
                  <p className="text-[13px] leading-relaxed text-muted-foreground">Example: FOR OT</p>
                </div>

                <div id="otm-supporting-docs">
                  <PresenceFilingSupportingDocumentsField
                    attachments={otFileAttachments}
                    onAttachmentsChange={setOtFileAttachments}
                    required
                    maxFiles={MAX_OT_SUPPORTING_FILES}
                    accept=".pdf,.jpg,.jpeg,.png"
                    hintFileTypes="PDF, PNG, JPG up to 5MB each (max 5 files)"
                  />
                </div>

                <div className="flex items-start gap-3 rounded-xl border border-dashed border-brand/55 bg-brand/5 px-3 py-3 text-sm dark:bg-brand/10 sm:gap-4 sm:px-5 sm:py-4 sm:text-base">
                  <FileText className="mt-1 size-5 shrink-0 text-brand" aria-hidden />
                  <div>
                    <p className="font-bold text-foreground">Format preview:</p>
                    <p className="mt-1.5 font-medium text-muted-foreground">
                      {formatOtRange12h(startTime, endTime) ||
                        `${formatHHmmTo12h(toHhMm(startTime)) || '—'} - ${formatHHmmTo12h(toHhMm(endTime)) || '—'}`}{' '}
                      -&gt; {reason.trim() || 'FOR OT'}
                    </p>
                  </div>
                </div>
              </form>
            </div>
          </div>

          <DialogFooter className="mt-auto flex shrink-0 flex-col-reverse gap-2 border-t border-border/70 bg-card px-4 py-4 sm:flex-row sm:justify-end sm:gap-3 sm:px-7 sm:py-5">
            <Button
              type="button"
              variant="outline"
              className="h-11 w-full rounded-xl border-border/80 bg-card px-6 text-base font-semibold text-foreground hover:bg-muted sm:h-12 sm:w-auto dark:border-white/10"
              onClick={() => setFileOpen(false)}
              disabled={submitting}
            >
              Cancel
            </Button>
            <Button
              type="submit"
              form="ot-file-form"
              className="h-11 w-full gap-3 rounded-xl bg-brand px-6 text-base font-semibold text-brand-foreground shadow-[0_14px_28px_-18px_rgba(234,88,12,0.95)] hover:bg-brand-strong sm:h-12 sm:w-auto sm:min-w-52 dark:shadow-[0_14px_30px_-20px_rgba(251,146,60,0.8)]"
              disabled={!canSubmitFile}
            >
              {submitting && <Loader2 className="size-4 animate-spin" />}
              Submit request
              {!submitting && <ArrowRight className="size-5" aria-hidden />}
            </Button>
          </DialogFooter>
        </DialogContent>
      </Dialog>

      {/* Details - employee-style viewer shared by employee and admin overtime modules */}
      <Dialog
        open={viewOpen}
        onOpenChange={(o) => {
          setViewOpen(o)
          if (!o) {
            detailAbortRef.current?.abort()
            setDetail(null)
            setDetailLoading(false)
            clearRequestReviewSearchParams(setSearchParams)
          }
        }}
      >
        <DialogContent
          showCloseButton
          overlayClassName="bg-black/55 backdrop-blur-sm dark:bg-black/70"
          closeButtonClassName="right-3 top-3 size-9 rounded-xl border-border/80 bg-background/90 text-foreground shadow-sm hover:bg-muted sm:right-5 sm:top-5 sm:size-11 dark:border-white/10 dark:bg-card/90"
          className="flex max-h-[min(90dvh,calc(100dvh-2.5rem))] w-[calc(100vw-1.5rem)] max-w-[min(100vw-1.5rem,58rem)] min-h-0 flex-col overflow-hidden rounded-2xl border-border/80 bg-card shadow-[0_24px_80px_-24px_rgba(0,0,0,0.5)] sm:max-h-[min(90vh,calc(100dvh-2.5rem))] sm:w-[calc(100vw-2rem)] dark:border-white/10 dark:bg-card"
          innerClassName="flex min-h-0 flex-1 flex-col gap-0 overflow-hidden p-0"
          aria-describedby="ot-detail-desc"
        >
          {detailLoading && !detail ? (
            <div className="flex min-h-80 flex-col items-center justify-center gap-3 text-center">
              <Loader2 className="size-8 animate-spin text-muted-foreground" />
              <p className="text-sm font-medium text-muted-foreground">Loading request details…</p>
            </div>
          ) : null}

          {detail ? (
            <>
              <DialogHeader className="relative shrink-0 overflow-hidden border-b border-border/70 px-4 pb-4 pt-4 text-left dark:border-white/10 sm:px-6 sm:pb-5 sm:pt-7 md:px-8 md:pb-6">
                <p className="text-[10px] font-black uppercase tracking-[0.18em] text-brand sm:text-[11px] sm:tracking-[0.22em]">Overtime request</p>
                <div className="mt-3 flex flex-wrap items-center gap-2.5 pr-10 sm:mt-4 sm:gap-4 sm:pr-12">
                  <DialogTitle className="font-mono text-2xl font-black leading-none tracking-tight text-foreground sm:text-4xl">
                    #{detail.id}
                  </DialogTitle>
                  <OvertimeStatusPill row={detail} />
                  {detailLoading ? <Loader2 className="size-4 animate-spin text-muted-foreground sm:size-5" aria-hidden /> : null}
                </div>
                <DialogDescription id="ot-detail-desc" className="mt-3 max-w-2xl text-xs leading-relaxed text-muted-foreground sm:mt-4 sm:text-sm md:text-base">
                  Review request information, overtime details, approval chain, and request history below.
                </DialogDescription>
                <div className="pointer-events-none absolute bottom-0 right-10 hidden overflow-hidden text-brand/10 opacity-70 dark:text-brand/15 lg:block" aria-hidden>
                  <Timer className="size-36" strokeWidth={1.1} />
                </div>
              </DialogHeader>

              <div className="min-h-0 flex-1 overflow-y-auto overflow-x-hidden overscroll-contain px-4 py-4 sm:px-6 sm:py-6 md:px-8 [scrollbar-gutter:stable]">
                <div className="space-y-6">
                  <div className="space-y-6">
                    <DetailSection title="Summary">
                      {(detail.requested_by_name || detail.employee_name) ? (
                        <div className="mb-5">
                          <RequesterCell
                            item={detail}
                            profileTo={
                              canViewEmployeeProfile && (detail.requested_by_id || detail.employee_id)
                                ? hrPanelPath(hrBase, `employees/${detail.requested_by_id || detail.employee_id}`)
                                : null
                            }
                            avatarLinkable={Boolean(canViewEmployeeProfile && (detail.requested_by_id || detail.employee_id))}
                          />
                        </div>
                      ) : null}
                      <dl className="grid grid-cols-1 gap-y-3 text-sm sm:grid-cols-[minmax(0,10rem)_minmax(0,1fr)] sm:gap-x-6">
                        <dt className="text-xs font-semibold uppercase tracking-wide text-muted-foreground sm:text-sm sm:font-normal sm:normal-case sm:tracking-normal">Filed</dt>
                        <dd className="min-w-0 break-words font-medium tabular-nums text-foreground">
                          {detail.filed_at || detail.created_at ? formatDateTime(detail.filed_at || detail.created_at) : '—'}
                        </dd>
                        <dt className="text-xs font-semibold uppercase tracking-wide text-muted-foreground sm:text-sm sm:font-normal sm:normal-case sm:tracking-normal">Request ID</dt>
                        <dd className="min-w-0 break-words font-mono font-bold tabular-nums text-foreground">#{detail.id}</dd>
                        <dt className="text-xs font-semibold uppercase tracking-wide text-muted-foreground sm:text-sm sm:font-normal sm:normal-case sm:tracking-normal">Category</dt>
                        <dd className="min-w-0 break-words font-medium text-foreground">{otTypeLabel(detail.ot_type)}</dd>
                        <dt className="text-xs font-semibold uppercase tracking-wide text-muted-foreground sm:text-sm sm:font-normal sm:normal-case sm:tracking-normal">PH pay rule</dt>
                        <dd className="min-w-0 break-words font-medium text-foreground">
                          {detail.ph_ot_rule_label || detail.ph_ot_rule || '—'}
                          {detail.ot_multiplier != null && detail.first_8_multiplier != null ? (
                            <span className="text-muted-foreground">
                              {' '}1st 8h x{detail.first_8_multiplier} / OT x{detail.ot_multiplier}
                            </span>
                          ) : null}
                        </dd>
                      </dl>
                      {detail.has_attachment && detail.attachment_url ? (
                        <div className="mt-5 border-t border-border/70 pt-4 dark:border-white/10">
                          <p className="mb-2 text-xs font-bold uppercase tracking-wide text-muted-foreground">Attachment</p>
                          <a
                            href={detail.attachment_url}
                            target="_blank"
                            rel="noreferrer"
                            className="inline-flex items-center gap-2 text-sm font-bold text-brand hover:underline"
                          >
                            <ExternalLink className="size-4" />
                            {detail.attachment_filename || 'Open attachment'}
                          </a>
                        </div>
                      ) : null}
                    </DetailSection>

                    <DetailSection title="Overtime details">
                      <div className="space-y-5">
                        <div className="grid gap-3 sm:grid-cols-2">
                          <div className="rounded-xl border border-border/70 bg-background/70 p-4 dark:border-white/10 dark:bg-background/35">
                            <div className="flex items-center gap-3">
                              <div className="flex size-10 shrink-0 items-center justify-center rounded-lg bg-brand/10 text-brand ring-1 ring-brand/15 dark:bg-brand/15 dark:ring-brand/25">
                                <CalendarDays className="size-5" aria-hidden />
                              </div>
                              <div>
                                <p className="text-xs font-bold uppercase tracking-wide text-muted-foreground">Date</p>
                                <p className="mt-1 text-lg font-black tabular-nums text-foreground">
                                  {detail.date ? formatDateShort(`${detail.date}T12:00:00`) : '—'}
                                </p>
                              </div>
                            </div>
                          </div>
                          <div className="rounded-xl border border-border/70 bg-background/70 p-4 dark:border-white/10 dark:bg-background/35">
                            <div className="flex items-center gap-3">
                              <div className="flex size-10 shrink-0 items-center justify-center rounded-lg bg-brand/10 text-brand ring-1 ring-brand/15 dark:bg-brand/15 dark:ring-brand/25">
                                <Timer className="size-5" aria-hidden />
                              </div>
                              <div>
                                <p className="text-xs font-bold uppercase tracking-wide text-muted-foreground">Hours</p>
                                <p className="mt-1 font-mono text-lg font-black tabular-nums text-foreground">{formatOtHoursDisplay(detail)}</p>
                              </div>
                            </div>
                          </div>
                        </div>

                        <div className="divide-y divide-border/70 rounded-xl border border-border/70 bg-background/70 dark:divide-white/10 dark:border-white/10 dark:bg-background/35">
                          <div className="flex min-h-14 items-center justify-between gap-4 px-4 py-3">
                            <p className="text-[15px] font-bold text-foreground">Start time</p>
                            <p className="font-mono text-xl font-black tabular-nums tracking-tight text-foreground">
                              {formatTimeHm(detail.start_time || detail.schedule_end)}
                            </p>
                          </div>
                          <div className="flex min-h-14 items-center justify-between gap-4 px-4 py-3">
                            <p className="text-[15px] font-bold text-foreground">End time</p>
                            <p className="font-mono text-xl font-black tabular-nums tracking-tight text-foreground">
                              {formatTimeHm(detail.end_time || detail.expected_end_time)}
                            </p>
                          </div>
                        </div>

                        {detail.status === 'approved' && (detail.end_time || detail.expected_end_time) ? (
                          <div className="rounded-xl border border-emerald-500/30 bg-emerald-50/70 px-4 py-3 dark:bg-emerald-950/20">
                            <p className="text-xs font-black uppercase tracking-wider text-emerald-700 dark:text-emerald-300">
                              Approved OT range
                            </p>
                            <p className="mt-1 text-sm leading-relaxed text-emerald-900 dark:text-emerald-100">
                              Approved from <span className="font-mono font-bold">{formatTimeHm(detail.start_time || detail.schedule_end)}</span> to{' '}
                              <span className="font-mono font-bold">{formatTimeHm(detail.end_time || detail.expected_end_time)}</span>.
                            </p>
                          </div>
                        ) : null}
                      </div>
                    </DetailSection>

                    <DetailSection title="Reason">
                      <p className="whitespace-pre-wrap text-sm leading-relaxed text-foreground">
                        {detail.reason && String(detail.reason).trim() !== '' ? detail.reason : '—'}
                      </p>
                    </DetailSection>

                    {(detail.remarks && String(detail.remarks).trim() !== '') ||
                    (detail.status === 'rejected' && detail.rejection_note && String(detail.rejection_note).trim() !== '') ? (
                      <DetailSection title="Full remarks">
                        <div className="space-y-4 text-sm">
                          {detail.remarks && String(detail.remarks).trim() !== '' ? (
                            <div>
                              <p className="text-xs font-bold uppercase tracking-wide text-muted-foreground">Approver / HR</p>
                              <p className="mt-2 whitespace-pre-wrap rounded-xl border border-border/70 bg-background/70 p-4 leading-relaxed text-foreground dark:border-white/10 dark:bg-background/35">
                                {detail.remarks}
                              </p>
                            </div>
                          ) : null}
                          {detail.status === 'rejected' && detail.rejection_note && String(detail.rejection_note).trim() !== '' ? (
                            <div>
                              <p className="text-xs font-bold uppercase tracking-wide text-destructive">Rejection</p>
                              <p className="mt-2 whitespace-pre-wrap rounded-xl border border-destructive/25 bg-destructive/5 p-4 leading-relaxed text-foreground">
                                {detail.rejection_note}
                              </p>
                            </div>
                          ) : null}
                        </div>
                      </DetailSection>
                    ) : null}
                  </div>

                  <div className="space-y-6">
                    <DetailSection title="Approval chain">
                      <OvertimeApprovalChain steps={detail.approval_progress || []} />
                    </DetailSection>
                    {Array.isArray(detail.approval_history) && detail.approval_history.length > 0 ? (
                      <DetailSection title="Approval history">
                        <OvertimeHistoryTimeline history={detail.approval_history} />
                      </DetailSection>
                    ) : null}
                  </div>
                </div>
              </div>
            </>
          ) : null}

          {!detailLoading && !detail ? (
            <p className="px-6 py-8 text-center text-sm text-muted-foreground">No request data to display.</p>
          ) : null}

          <DialogFooter className="mt-auto flex shrink-0 flex-col-reverse gap-2 border-t border-border/70 bg-card px-4 py-4 dark:border-white/10 sm:flex-row sm:flex-wrap sm:items-center sm:justify-end sm:gap-3 sm:px-6 sm:py-5 md:px-8">
            {detail && !detailLoading && detail.actor_can_delete ? (
              <Button
                type="button"
                variant="destructive"
                className="h-11 w-full min-w-0 rounded-xl px-5 text-base font-semibold sm:h-12 sm:w-auto sm:min-w-[110px]"
                onClick={() => setDeleteDialog({ open: true, row: detail })}
              >
                <Trash2 className="size-4" />
                Delete
              </Button>
            ) : null}
            {detail && !detailLoading && showOvertimeActions(detail, canApproveOvertime) ? (
              <div className="flex w-full flex-col gap-2 sm:w-auto sm:flex-row sm:justify-end">
                <Button
                  type="button"
                  variant="outline"
                  className="h-11 w-full min-w-0 rounded-full border-rose-300 bg-rose-50 px-5 text-base font-bold text-rose-700 shadow-sm hover:bg-rose-100 sm:h-12 sm:w-auto sm:min-w-[110px] dark:border-rose-800/80 dark:bg-rose-950/25 dark:text-rose-200 dark:hover:bg-rose-950/45"
                  onClick={() => openReject(detail)}
                >
                  <XCircle className="size-4" />
                  Reject
                </Button>
                <Button
                  type="button"
                  className="h-11 w-full min-w-0 rounded-full bg-emerald-600 px-5 text-base font-bold text-white shadow-[0_14px_26px_-14px_rgba(5,150,105,0.9)] hover:bg-emerald-700 sm:h-12 sm:w-auto sm:min-w-[110px] dark:bg-emerald-500 dark:text-emerald-950 dark:hover:bg-emerald-400"
                  onClick={() => openApprove(detail)}
                >
                  <CheckCircle2 className="size-4" />
                  Approve
                </Button>
              </div>
            ) : null}
            <Button type="button" variant="outline" className="h-11 w-full min-w-0 rounded-xl px-5 text-base font-semibold sm:h-12 sm:w-auto sm:min-w-[110px]" onClick={() => setViewOpen(false)}>
              Close
            </Button>
          </DialogFooter>
        </DialogContent>
      </Dialog>

      {/* Approve */}
      <Dialog open={approvalInfoOpen} onOpenChange={setApprovalInfoOpen}>
        <DialogContent className={adminFormDialogContentClass('max-w-xl')}>
          <DialogHeader>
            <DialogTitle>Approval Chain</DialogTitle>
            <DialogDescription className="leading-relaxed text-muted-foreground">{APPROVAL_INFO}</DialogDescription>
          </DialogHeader>
          <DialogFooter>
            <Button type="button" onClick={() => setApprovalInfoOpen(false)}>
              Close
            </Button>
          </DialogFooter>
        </DialogContent>
      </Dialog>

      {/* Approve */}
      <Dialog open={approveOpen} onOpenChange={setApproveOpen}>
        <DialogContent className={adminFormDialogContentClass('max-w-md')}>
          <DialogHeader>
            <DialogTitle>Approve overtime</DialogTitle>
            <DialogDescription>Optional remarks are stored in the audit trail.</DialogDescription>
          </DialogHeader>
          <div className="space-y-2">
            <Label htmlFor="appr-notes">Remarks (optional)</Label>
            <Textarea id="appr-notes" value={actionRemarks} onChange={(e) => setActionRemarks(e.target.value)} rows={3} />
          </div>
          <DialogFooter>
            <Button type="button" variant="outline" onClick={() => setApproveOpen(false)} disabled={actionSubmitting}>
              Cancel
            </Button>
            <Button type="button" onClick={submitApprove} disabled={actionSubmitting}>
              {actionSubmitting ? <Loader2 className="size-4 animate-spin" /> : null}
              Confirm approve
            </Button>
          </DialogFooter>
        </DialogContent>
      </Dialog>

      {/* Reject */}
      <Dialog open={rejectOpen} onOpenChange={setRejectOpen}>
        <DialogContent className={adminFormDialogContentClass('max-w-md')}>
          <DialogHeader>
            <DialogTitle>Reject overtime</DialogTitle>
            <DialogDescription>Provide a reason for the employee.</DialogDescription>
          </DialogHeader>
          <div className="space-y-2">
            <Label htmlFor="rej-notes">Remarks (required)</Label>
            <Textarea id="rej-notes" value={actionRemarks} onChange={(e) => setActionRemarks(e.target.value)} rows={3} required />
          </div>
          <DialogFooter>
            <Button type="button" variant="outline" onClick={() => setRejectOpen(false)} disabled={actionSubmitting}>
              Cancel
            </Button>
            <Button
              type="button"
              variant="destructive"
              onClick={submitReject}
              disabled={actionSubmitting || !actionRemarks.trim()}
            >
              {actionSubmitting ? <Loader2 className="size-4 animate-spin" /> : null}
              Confirm reject
            </Button>
          </DialogFooter>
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
        entityLabel="overtime requests"
      />

      <BulkApprovalSummaryDialog
        open={bulkSummaryOpen}
        onOpenChange={setBulkSummaryOpen}
        title="Bulk overtime approval"
        summary={bulkSummary}
      />

      <Dialog open={deleteDialog.open} onOpenChange={(open) => !open && setDeleteDialog({ open: false, row: null })}>
        <DialogContent className={adminFormDialogContentClass('max-w-md')}>
          <DialogHeader>
            <DialogTitle>Delete overtime request</DialogTitle>
            <DialogDescription>Are you sure you want to delete this request?</DialogDescription>
          </DialogHeader>
          <DialogFooter>
            <Button type="button" variant="outline" onClick={() => setDeleteDialog({ open: false, row: null })} disabled={deleteSubmitting}>
              Cancel
            </Button>
            <Button type="button" variant="destructive" onClick={handleDelete} disabled={deleteSubmitting}>
              {deleteSubmitting ? <Loader2 className="size-4 animate-spin" /> : <Trash2 className="size-4" />}
              Delete
            </Button>
          </DialogFooter>
        </DialogContent>
      </Dialog>

      {/* Edit (mine pending first) */}
      <Dialog
        open={editOpen}
        onOpenChange={(o) => {
          setEditOpen(o)
          if (!o) {
            setEditId(null)
            setEditError(null)
            setEditFileAttachments([])
          }
        }}
      >
        <DialogContent showCloseButton className={adminFormDialogContentClass(ADMIN_FORM_DIALOG_MAX_W_LG)} aria-describedby="ot-edit-desc">
          <div className={ADMIN_FORM_DIALOG_HEADER_WRAP_CLASS}>
            <DialogHeader className={ADMIN_FORM_DIALOG_HEADER_INNER_CLASS}>
              <DialogTitle className={ADMIN_FORM_DIALOG_TITLE_CLASS}>Edit pending request</DialogTitle>
              <p id="ot-edit-desc" className={ADMIN_FORM_DIALOG_DESC_CLASS}>
                Update expected end time, category, PH rule, or reason. Only before first-level approval.
              </p>
            </DialogHeader>
          </div>
          <form onSubmit={handleEditSubmit} className="flex min-h-0 flex-1 flex-col">
            <div className={cn(ADMIN_FORM_DIALOG_BODY_CLASS, 'space-y-4')}>
              {editError && (
                <div className="rounded-md border border-destructive/50 bg-destructive/10 px-3 py-2 text-sm text-destructive">
                  {editError}
                </div>
              )}
              <div className="grid gap-4 @md:grid-cols-2">
                <div className="space-y-2">
                  <Label htmlFor="ed-st">Start time</Label>
                  <Input
                    id="ed-st"
                    type="time"
                    value={editStartTime}
                    onChange={(e) => setEditStartTime(e.target.value)}
                    className="h-10"
                    required
                  />
                </div>
                <div className="space-y-2">
                  <Label htmlFor="ed-et">End time</Label>
                  <Input
                    id="ed-et"
                    type="time"
                    value={editEndTime}
                    onChange={(e) => setEditEndTime(e.target.value)}
                    className="h-10"
                    required
                  />
                </div>
                <div className="space-y-2 @md:col-span-2">
                  <Label>PH pay condition</Label>
                  <Select value={editPhOtRule} onValueChange={setEditPhOtRule}>
                    <SelectTrigger className="h-10">
                      <SelectValue />
                    </SelectTrigger>
                    <SelectContent>
                      {(editPhRuleOptions.length > 0
                        ? editPhRuleOptions
                        : [{ code: 'ORD', day_type_label: 'Ordinary Day', ot_multiplier: 1.25, first_8_multiplier: 1 }]
                      ).map((opt) => (
                        <SelectItem key={opt.code} value={opt.code}>
                          {opt.day_type_label} — 1st 8h ×{opt.first_8_multiplier} · OT ×{opt.ot_multiplier}
                        </SelectItem>
                      ))}
                    </SelectContent>
                  </Select>
                </div>
                <div className="space-y-2 @md:col-span-2">
                  <Label htmlFor="ed-r">Reason</Label>
                  <Textarea
                    id="ed-r"
                    rows={3}
                    value={editReason}
                    onChange={(e) => setEditReason(e.target.value)}
                    className="min-h-[80px] resize-none"
                    required
                    minLength={10}
                  />
                </div>
                <PresenceFilingSupportingDocumentsField
                  attachments={editFileAttachments}
                  onAttachmentsChange={setEditFileAttachments}
                  required={false}
                  maxFiles={MAX_OT_SUPPORTING_FILES}
                  accept=".pdf,.jpg,.jpeg,.png"
                  hintFileTypes="PDF, PNG, JPG up to 5MB each. Leave empty to keep existing files; uploading replaces all."
                />
              </div>
            </div>
            <DialogFooter className={ADMIN_FORM_DIALOG_FOOTER_CLASS}>
              <Button type="button" variant="outline" onClick={() => setEditOpen(false)} disabled={editSubmitting}>
                Close
              </Button>
              <Button
                type="submit"
                className={ADMIN_FORM_DIALOG_PRIMARY_BUTTON_CLASS}
                disabled={editSubmitting || editReason.trim().length < 10}
              >
                {editSubmitting && <Loader2 className="size-4 animate-spin" />}
                Save changes
              </Button>
            </DialogFooter>
          </form>
        </DialogContent>
      </Dialog>
    </Motion.div>
  )
}

