import { useCallback, useEffect, useMemo, useState } from 'react'
import {
  CheckCircle2,
  CircleDot,
  ClipboardList,
  Database,
  History,
  Info,
  Layers,
  Loader2,
  Lock,
  Pencil,
  Plus,
  RefreshCw,
  Search,
  Settings2,
  GitCompareArrows,
  Trash2,
  X,
} from 'lucide-react'
import {
  clearAccountingMapping,
  compareAccountingEntry,
  createAccountingComponent,
  deleteAccountingComponent,
  getAccountingComponents,
  getAccountingFinalizedRuns,
  getAccountingMappingHistory,
  getCompanies,
  getPayrollVariables,
  saveAccountingMapping,
  updateAccountingEntryType,
} from '@/api'
import { AgcBrandLogo } from '@/components/AgcBrandLogo'
import { useAuth } from '@/contexts/AuthContext'
import { Button } from '@/components/ui/button'
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card'
import {
  Dialog,
  DialogContent,
  DialogDescription,
  DialogFooter,
  DialogHeader,
  DialogTitle,
} from '@/components/ui/dialog'
import { Input } from '@/components/ui/input'
import { useToast } from '@/components/ui/use-toast'
import { cn } from '@/lib/utils'

const PAGE_SHELL = 'w-full min-w-0 bg-background px-3 py-4 text-foreground sm:px-4 md:px-6 lg:px-8'
const CARD_SHELL = 'rounded-[1.35rem] border border-border/70 bg-card text-card-foreground shadow-[0_14px_40px_rgba(15,23,42,0.06)] dark:shadow-black/25'
const MODAL_SHELL =
  'flex max-h-[min(94dvh,calc(100dvh-1.5rem))] w-[calc(100vw-1.5rem)] max-w-[calc(100vw-1.5rem)] flex-col overflow-hidden rounded-2xl border border-border/80 bg-card p-0 text-card-foreground shadow-[0_24px_80px_-28px_rgba(0,0,0,0.55)] sm:max-h-[min(94vh,calc(100dvh-1.5rem))] sm:w-[min(calc(100vw-2rem),88rem)] sm:max-w-[min(calc(100vw-2rem),88rem)] dark:border-white/10 dark:bg-card'
const HISTORY_MODAL_SHELL =
  'flex max-h-[min(94dvh,calc(100dvh-1.5rem))] w-[calc(100vw-1.5rem)] max-w-2xl flex-col overflow-hidden rounded-2xl border border-border/80 bg-card p-0 text-card-foreground shadow-[0_24px_80px_-28px_rgba(0,0,0,0.55)] sm:w-[min(calc(100vw-2rem),42rem)] dark:border-white/10 dark:bg-card'
const MODAL_INNER = 'flex min-h-0 flex-1 flex-col gap-0 overflow-hidden p-0'
const MODAL_CLOSE =
  'right-3 top-3 size-9 rounded-lg border-border/80 bg-card/95 text-foreground shadow-md hover:bg-muted sm:right-4 sm:top-4 sm:size-10 dark:border-white/10 dark:bg-card'
const MODAL_HEADER =
  'relative overflow-hidden border-b border-border/70 bg-linear-to-br from-card via-card to-brand/5 px-4 pb-4 pt-4 text-left dark:to-brand/10 sm:px-7 sm:pb-5 sm:pt-7'
const MODAL_FOOTER =
  'mt-auto flex shrink-0 flex-col-reverse gap-2 border-t border-border/70 bg-card px-4 py-4 sm:flex-row sm:items-center sm:justify-between sm:gap-3 sm:px-7 sm:py-5'
const HINT = 'text-[13px] leading-relaxed text-muted-foreground'
const ROW_BUTTON = 'h-8 shrink-0 gap-1.5 rounded-lg px-2.5 text-xs font-semibold shadow-sm'
const ICON_BUTTON = 'size-7 shrink-0 gap-0 rounded-md p-0 shadow-sm'
const TABLE_HEAD_ROW = 'border-b border-border/70 bg-[#fff8f1] dark:bg-input/25'
const TH = 'px-4 py-3 text-left text-[11px] font-extrabold uppercase tracking-[0.04em] text-muted-foreground whitespace-nowrap'
const TD = 'px-4 py-3.5 align-middle'

const STATUS_FILTERS = [
  { value: 'all', label: 'All' },
  { value: 'Configured', label: 'Configured' },
  { value: 'Not Configured', label: 'Not Configured' },
]

const ACTION_BADGE_CLASS = {
  created: 'bg-emerald-100 text-emerald-800 dark:bg-emerald-500/15 dark:text-emerald-300',
  updated: 'bg-blue-100 text-blue-800 dark:bg-blue-500/15 dark:text-blue-300',
  cleared: 'bg-red-100 text-red-800 dark:bg-red-500/15 dark:text-red-300',
}

function formatDateTime(value) {
  if (!value) return '—'
  try {
    return new Intl.DateTimeFormat(undefined, {
      month: 'short', day: 'numeric', year: 'numeric', hour: 'numeric', minute: '2-digit',
    }).format(new Date(value))
  } catch {
    return value
  }
}

function StatusBadge({ status }) {
  const configured = status === 'Configured'
  return (
    <span
      className={cn(
        'inline-flex items-center gap-1 rounded-full px-2 py-0.5 text-xs font-semibold',
        configured
          ? 'bg-emerald-100 text-emerald-800 dark:bg-emerald-500/15 dark:text-emerald-300'
          : 'bg-secondary text-secondary-foreground',
      )}
    >
      {configured ? <CheckCircle2 className="size-3" aria-hidden /> : <CircleDot className="size-3" aria-hidden />}
      {status}
    </span>
  )
}

function EntryTypeBadge({ type }) {
  const isDebit = type === 'debit'
  return (
    <span
      className={cn(
        'inline-flex items-center gap-1 rounded-md px-2 py-0.5 text-[11px] font-extrabold uppercase tracking-wide',
        isDebit
          ? 'bg-blue-100 text-blue-800 dark:bg-blue-500/15 dark:text-blue-300'
          : 'bg-violet-100 text-violet-800 dark:bg-violet-500/15 dark:text-violet-300',
      )}
    >
      {isDebit ? 'DR' : 'CR'}
    </span>
  )
}

function StatCard({ icon, value, label, tone = 'text-brand' }) {
  return (
    <Card className={cn(CARD_SHELL, 'overflow-hidden')}>
      <CardContent className="flex items-center justify-between gap-3 p-4">
        <div>
          <p className="text-xs font-bold uppercase tracking-[0.04em] text-muted-foreground">{label}</p>
          <p className="mt-1 text-2xl font-extrabold tabular-nums text-foreground">{value ?? 0}</p>
        </div>
        <div className={cn('flex size-11 items-center justify-center rounded-xl border border-border/70 bg-background/80', tone)}>
          {icon}
        </div>
      </CardContent>
    </Card>
  )
}

function FormSection({ step, title, description, aside, children, className }) {
  return (
    <section className={cn('flex min-h-0 flex-col rounded-2xl border border-border/70 bg-muted/15 p-4 shadow-sm dark:bg-muted/10 sm:p-5', className)}>
      <div className="mb-4 flex items-start justify-between gap-3">
        <div className="flex items-start gap-3">
          {step != null && (
            <span className="flex size-8 shrink-0 items-center justify-center rounded-full bg-brand text-sm font-black text-brand-foreground shadow-sm">
              {step}
            </span>
          )}
          <div className="min-w-0">
            <h3 className="text-base font-bold tracking-tight text-foreground sm:text-lg">{title}</h3>
            {description ? <p className={cn('mt-1', HINT)}>{description}</p> : null}
          </div>
        </div>
        {aside}
      </div>
      <div className="min-h-0 flex-1">{children}</div>
    </section>
  )
}

function ModalHeader({ eyebrow, title, description, descriptionId }) {
  return (
    <DialogHeader className={MODAL_HEADER}>
      <AgcBrandLogo className="mb-4 h-8 sm:mb-6 sm:h-9" />
      <div className="relative z-10 space-y-2 pr-10 sm:space-y-3 sm:pr-12">
        <p className="text-[10px] font-black uppercase tracking-[0.18em] text-brand sm:text-[11px]">{eyebrow}</p>
        <DialogTitle className="text-xl font-bold tracking-tight text-foreground sm:text-2xl">{title}</DialogTitle>
        <DialogDescription id={descriptionId} className="max-w-3xl text-sm leading-relaxed text-muted-foreground">
          {description}
        </DialogDescription>
      </div>
      <div
        className="pointer-events-none absolute bottom-0 right-6 hidden h-36 w-36 items-center justify-center text-brand opacity-20 dark:opacity-25 xl:flex"
        aria-hidden
      >
        <Settings2 className="size-32" strokeWidth={1.1} />
      </div>
    </DialogHeader>
  )
}

function VariableMeta({ variable }) {
  if (!variable) return null
  return (
    <div className="mt-1 flex flex-wrap items-center gap-1.5 text-[10px] text-muted-foreground">
      <span className="rounded bg-muted px-1.5 py-0.5 font-semibold">{variable.source}</span>
      <span className="rounded bg-muted px-1.5 py-0.5 font-mono">{variable.data_type}</span>
      {variable.shareable ? (
        <span className="rounded bg-sky-100 px-1.5 py-0.5 font-semibold text-sky-800 dark:bg-sky-500/15 dark:text-sky-300">
          Shareable — can be used in multiple components
        </span>
      ) : null}
      {variable.suggested_accounting_component_label ? (
        <span
          className="rounded bg-emerald-100 px-1.5 py-0.5 font-semibold text-emerald-900 dark:bg-emerald-500/15 dark:text-emerald-200"
          title={
            variable.suggested_accounting_component_slug
              ? `Suggested component: ${variable.suggested_accounting_component_slug}`
              : undefined
          }
        >
          Suggested — {variable.suggested_accounting_component_label}
        </span>
      ) : null}
    </div>
  )
}

function ComponentsTable({ items, varByCode, canManage, onEdit, onHistory, onDelete }) {
  if (!items.length) {
    return (
      <div className="flex flex-col items-center justify-center gap-2 py-16 text-center">
        <span className="flex size-12 items-center justify-center rounded-2xl border border-border/70 bg-muted/40">
          <ClipboardList className="size-6 text-muted-foreground" aria-hidden />
        </span>
        <p className="text-sm font-semibold text-foreground">No accounting components found</p>
        <p className="text-xs text-muted-foreground">Try a different search or status filter.</p>
      </div>
    )
  }

  return (
    <div className="overflow-x-auto">
      <table className="w-full min-w-[64rem] border-collapse text-sm">
        <thead>
          <tr className={TABLE_HEAD_ROW}>
            <th className={cn(TH, 'w-16 text-center')}>No.</th>
            <th className={cn(TH, 'w-[20rem]')}>Accounting Component</th>
            <th className={cn(TH, 'w-16 text-center')}>Type</th>
            <th className={TH}>Selected HRIS Variables</th>
            <th className={cn(TH, 'w-20 text-center')}>Count</th>
            <th className={cn(TH, 'w-40')}>Mapping Status</th>
            <th className={cn(TH, 'w-44')}>Last Updated</th>
            <th className={cn(TH, 'w-52 text-right')}>Actions</th>
          </tr>
        </thead>
        <tbody>
          {items.map((comp) => {
            const configured = comp.mapping_status === 'Configured'
            return (
              <tr
                key={comp.id}
                className={cn(
                  'group border-b border-border/55 transition-colors last:border-b-0 hover:bg-brand/[0.035] dark:hover:bg-white/[0.03]',
                  configured && 'bg-emerald-50/40 dark:bg-emerald-500/[0.04]',
                )}
              >
                <td className={cn(TD, 'text-center')}>
                  <span
                    className={cn(
                      'inline-flex size-8 items-center justify-center rounded-lg text-xs font-extrabold tabular-nums',
                      configured
                        ? 'bg-brand text-brand-foreground shadow-sm shadow-brand/20'
                        : 'border border-border/70 bg-muted/50 text-muted-foreground',
                    )}
                  >
                    {comp.sort_order}
                  </span>
                </td>
                <td className={TD}>
                  <p className="font-bold leading-snug text-foreground">{comp.label}</p>
                  {comp.description ? <p className="mt-0.5 line-clamp-2 text-xs text-muted-foreground">{comp.description}</p> : null}
                </td>
                <td className={cn(TD, 'text-center')}><EntryTypeBadge type={comp.entry_type} /></td>
                <td className={TD}>
                  {comp.selected_variables?.length ? (
                    <div className="flex flex-wrap gap-1.5">
                      {comp.selected_variables.map((v) => {
                        const missing = !varByCode[v.variable_code]
                        return (
                          <span
                            key={v.variable_code}
                            title={missing ? 'Variable no longer available in HRIS payroll' : v.variable_code}
                            className={cn(
                              'inline-flex items-center gap-1 rounded-lg px-2 py-1 text-xs font-semibold',
                              missing
                                ? 'bg-red-100 text-red-800 line-through dark:bg-red-500/15 dark:text-red-300'
                                : 'border border-brand/25 bg-brand/10 text-foreground',
                            )}
                          >
                            <Database className={cn('size-3', missing ? '' : 'text-brand')} aria-hidden />
                            {varByCode[v.variable_code]?.label || v.variable_code}
                          </span>
                        )
                      })}
                    </div>
                  ) : (
                    <span className="inline-flex items-center gap-1.5 rounded-lg border border-dashed border-border/80 px-2 py-1 text-xs font-medium text-muted-foreground">
                      <CircleDot className="size-3" aria-hidden />
                      No variables mapped
                    </span>
                  )}
                </td>
                <td className={cn(TD, 'text-center')}>
                  <span
                    className={cn(
                      'inline-flex h-7 min-w-7 items-center justify-center rounded-full px-2 text-xs font-extrabold tabular-nums',
                      comp.variable_count > 0 ? 'bg-brand/10 text-brand' : 'bg-muted text-muted-foreground',
                    )}
                  >
                    {comp.variable_count}
                  </span>
                </td>
                <td className={TD}><StatusBadge status={comp.mapping_status} /></td>
                <td className={cn(TD, 'whitespace-nowrap text-xs tabular-nums text-muted-foreground')}>
                  {configured ? formatDateTime(comp.updated_at) : '—'}
                </td>
                <td className={cn(TD, 'text-right')}>
                  <div className="flex flex-nowrap items-center justify-end gap-1.5" role="group" aria-label="Row actions">
                    {canManage && (
                      <Button
                        type="button"
                        size="sm"
                        className={cn(
                          ROW_BUTTON,
                          configured
                            ? 'border border-border/80 bg-background text-foreground hover:bg-muted/70'
                            : 'bg-brand text-brand-foreground shadow-brand/20 hover:bg-brand-strong',
                        )}
                        onClick={() => onEdit(comp)}
                        title={configured ? 'Edit mapping' : 'Configure mapping'}
                        aria-label={configured ? 'Edit mapping' : 'Configure mapping'}
                      >
                        {configured ? <Pencil className="size-3.5" aria-hidden /> : <Settings2 className="size-3.5" aria-hidden />}
                        <span className="hidden sm:inline">{configured ? 'Edit' : 'Configure'}</span>
                      </Button>
                    )}
                    <Button
                      type="button"
                      size="sm"
                      variant="outline"
                      className={cn(ROW_BUTTON, 'border-border/80 bg-background hover:bg-muted/70')}
                      onClick={() => onHistory(comp)}
                      title="Mapping history"
                      aria-label="Mapping history"
                    >
                      <History className="size-3.5" aria-hidden />
                      <span className="hidden sm:inline">History</span>
                    </Button>
                    {canManage && onDelete && (
                      <Button
                        type="button"
                        size="sm"
                        variant="outline"
                        className={cn(ROW_BUTTON, 'border-destructive/40 text-destructive hover:bg-destructive/10')}
                        onClick={() => { if (window.confirm(`Delete "${comp.label}"? This removes all its mappings and history.`)) onDelete(comp) }}
                        title="Delete component"
                        aria-label="Delete component"
                      >
                        <Trash2 className="size-3.5" aria-hidden />
                      </Button>
                    )}
                  </div>
                </td>
              </tr>
            )
          })}
        </tbody>
      </table>
    </div>
  )
}

function MappingDialog({ component, components, variables, varByCode, open, onOpenChange, onSaved }) {
  const { toast } = useToast()
  const [selected, setSelected] = useState([])
  const [entryType, setEntryType] = useState('debit')
  const [query, setQuery] = useState('')
  const [saving, setSaving] = useState(false)

  useEffect(() => {
    if (!open || !component) return
    setSelected((component.selected_variables || []).map((v) => v.variable_code))
    setEntryType(component.entry_type || 'debit')
    setQuery('')
  }, [open, component])

  const available = useMemo(() => {
    const q = query.trim().toLowerCase()
    return variables.filter(
      (v) =>
        !selected.includes(v.code) &&
        (!q || v.code.toLowerCase().includes(q) || v.label.toLowerCase().includes(q) || v.category.toLowerCase().includes(q)),
    )
  }, [variables, selected, query])

  const grouped = useMemo(() => {
    const map = new Map()
    for (const v of available) {
      if (!map.has(v.category)) map.set(v.category, [])
      map.get(v.category).push(v)
    }
    return [...map.entries()].sort(([a], [b]) => a.localeCompare(b))
  }, [available])

  const usedBy = useMemo(() => {
    const map = {}
    for (const c of components) {
      if (c.id === component?.id) continue
      for (const v of c.selected_variables || []) {
        if (!varByCode[v.variable_code]?.shareable) map[v.variable_code] = `#${c.sort_order} ${c.label}`
      }
    }
    return map
  }, [components, component, varByCode])

  const add = (code) => {
    if (usedBy[code]) return
    setSelected((prev) => (prev.includes(code) ? prev : [...prev, code]))
  }
  const remove = (code) => setSelected((prev) => prev.filter((c) => c !== code))

  const run = async (fn, successTitle) => {
    setSaving(true)
    try {
      await fn()
      toast({ title: successTitle })
      onOpenChange(false)
      onSaved()
    } catch (e) {
      toast({ title: 'Action failed', description: e.message, variant: 'destructive' })
    } finally {
      setSaving(false)
    }
  }

  const save = () => {
    const entryTypeChanged = entryType !== (component.entry_type || 'debit')
    const updateType = entryTypeChanged ? updateAccountingEntryType(component.id, entryType) : Promise.resolve()
    if (selected.length === 0) {
      return run(() => updateType.then(() => clearAccountingMapping(component.id)), 'Mapping cleared')
    }
    return run(
      () => updateType.then(() => saveAccountingMapping(component.id, selected.map((code) => ({ variable_code: code, aggregation_method: 'sum' })))),
      'Mapping saved',
    )
  }
  const clear = () => run(() => clearAccountingMapping(component.id), 'Mapping cleared')

  const hadMapping = (component?.selected_variables || []).length > 0

  return (
    <Dialog open={open} onOpenChange={onOpenChange}>
      <DialogContent
        showCloseButton
        overlayClassName="bg-black/55 backdrop-blur-sm dark:bg-black/70"
        closeButtonClassName={MODAL_CLOSE}
        className={MODAL_SHELL}
        innerClassName={MODAL_INNER}
        aria-describedby="payroll-accounting-mapping-desc"
      >
        <div className="min-h-0 flex-1 overflow-y-auto overscroll-contain">
          <ModalHeader
            eyebrow="Payroll accounting"
            title={hadMapping ? 'Edit Variable Mapping' : 'Configure Variable Mapping'}
            description="Choose which existing HRIS payroll variables supply the amount for this accounting component. Values are read from finalized payslips; payroll computation is never changed."
            descriptionId="payroll-accounting-mapping-desc"
          />

          <div className="space-y-5 px-4 py-4 sm:space-y-6 sm:px-7 sm:py-6">
            <div className="flex items-start gap-3 rounded-xl border border-brand/20 bg-brand/5 px-3 py-3 text-sm leading-relaxed text-foreground shadow-sm dark:border-brand/25 dark:bg-brand/10 sm:gap-4 sm:px-4 sm:py-4">
              <span className="mt-0.5 flex size-7 shrink-0 items-center justify-center rounded-full bg-brand text-brand-foreground">
                <Info className="size-4" strokeWidth={2.4} aria-hidden />
              </span>
              <div className="min-w-0">
                <p className="text-[11px] font-black uppercase tracking-[0.14em] text-brand">Target accounting component</p>
                <p className="mt-0.5 text-base font-bold text-foreground">
                  <span className="mr-2 font-mono text-muted-foreground">#{component?.sort_order}</span>
                  {component?.label}
                </p>
                <div className="mt-2.5 flex items-center gap-2">
                  <span className="text-xs font-semibold text-muted-foreground">Entry type:</span>
                  <div className="inline-flex rounded-lg border border-border/70 bg-background p-0.5 shadow-sm">
                    <button
                      type="button"
                      onClick={() => setEntryType('debit')}
                      className={cn(
                        'rounded-md px-3 py-1 text-xs font-extrabold uppercase tracking-wide transition-all',
                        entryType === 'debit'
                          ? 'bg-blue-600 text-white shadow-sm'
                          : 'text-muted-foreground hover:text-foreground',
                      )}
                    >
                      DR — Debit
                    </button>
                    <button
                      type="button"
                      onClick={() => setEntryType('credit')}
                      className={cn(
                        'rounded-md px-3 py-1 text-xs font-extrabold uppercase tracking-wide transition-all',
                        entryType === 'credit'
                          ? 'bg-violet-600 text-white shadow-sm'
                          : 'text-muted-foreground hover:text-foreground',
                      )}
                    >
                      CR — Credit
                    </button>
                  </div>
                </div>
                <p className={cn('mt-2', HINT)}>
                  Multiple variables are combined with <span className="font-semibold text-foreground">SUM</span>. Avoid pairing a total
                  (e.g. Gross Pay) with its own parts (e.g. Overtime Pay) to prevent double-counting.
                </p>
              </div>
            </div>

            <div className="grid gap-5 lg:grid-cols-2">
              <FormSection
                step={1}
                title="Available HRIS variables"
                description="Discovered from the existing payroll module. Click to add."
                aside={<span className="rounded-full bg-muted px-2 py-0.5 text-xs font-bold tabular-nums text-muted-foreground">{available.length}</span>}
              >
                <div className="relative mb-3">
                  <Search className="pointer-events-none absolute left-3 top-1/2 size-4 -translate-y-1/2 text-muted-foreground" />
                  <Input
                    className="h-11 rounded-xl border-border/80 bg-background pl-9 shadow-sm dark:bg-input/45"
                    placeholder="Search by name, code, or category…"
                    value={query}
                    onChange={(e) => setQuery(e.target.value)}
                  />
                </div>
                <div className="max-h-[min(30rem,50vh)] overflow-y-auto rounded-xl border border-border/70 bg-background">
                  {grouped.length === 0 ? (
                    <p className="py-10 text-center text-xs text-muted-foreground">No matching variables.</p>
                  ) : grouped.map(([category, vars]) => (
                    <div key={category}>
                      <p className="sticky top-0 z-[1] border-b border-border/60 bg-[#fff8f1] px-3 py-1.5 text-[10px] font-extrabold uppercase tracking-[0.06em] text-muted-foreground dark:bg-input/40">
                        {category}
                      </p>
                      {vars.map((v) => {
                        const owner = usedBy[v.code]
                        return (
                          <button
                            key={v.code}
                            type="button"
                            onClick={() => add(v.code)}
                            disabled={!!owner}
                            title={owner ? `Already mapped to ${owner}` : undefined}
                            className={cn(
                              'group flex w-full items-start justify-between gap-3 border-b border-border/40 px-3 py-2.5 text-left transition-colors last:border-b-0',
                              owner ? 'cursor-not-allowed bg-muted/30' : 'hover:bg-brand/5',
                            )}
                          >
                            <div className={cn('min-w-0', owner && 'opacity-60')}>
                              <p className="text-sm font-semibold text-foreground">{v.label}</p>
                              <p className="font-mono text-[11px] text-muted-foreground">{v.code}</p>
                              <p className="mt-0.5 text-xs text-muted-foreground">{v.description}</p>
                              <VariableMeta variable={v} />
                              {owner ? (
                                <p className="mt-1.5 inline-flex items-center gap-1 rounded-md bg-amber-100 px-1.5 py-0.5 text-[10px] font-bold text-amber-900 dark:bg-amber-500/20 dark:text-amber-200">
                                  <Lock className="size-3" aria-hidden />
                                  Used in {owner}
                                </p>
                              ) : null}
                            </div>
                            <span
                              className={cn(
                                'mt-0.5 flex size-7 shrink-0 items-center justify-center rounded-lg border border-border/70 bg-card text-muted-foreground transition-colors',
                                !owner && 'group-hover:border-brand group-hover:bg-brand group-hover:text-brand-foreground',
                              )}
                            >
                              {owner ? <Lock className="size-3.5" aria-hidden /> : <Plus className="size-3.5" aria-hidden />}
                            </span>
                          </button>
                        )
                      })}
                    </div>
                  ))}
                </div>
              </FormSection>

              <FormSection
                step={2}
                title="Selected variables"
                description="These variables will supply this component's amount."
                aside={<span className="rounded-full bg-brand px-2 py-0.5 text-xs font-bold tabular-nums text-brand-foreground">{selected.length}</span>}
              >
                <div className="max-h-[calc(min(30rem,50vh)+3.75rem)] space-y-2 overflow-y-auto">
                  {selected.length === 0 ? (
                    <div className="flex flex-col items-center justify-center gap-2 rounded-xl border border-dashed border-border/80 bg-background py-14 text-center">
                      <Layers className="size-7 text-muted-foreground/60" aria-hidden />
                      <p className="text-sm font-semibold text-foreground">No variables selected</p>
                      <p className="text-xs text-muted-foreground">Pick variables from the list to build this mapping.</p>
                    </div>
                  ) : selected.map((code) => {
                    const meta = varByCode[code]
                    return (
                      <div
                        key={code}
                        className={cn(
                          'flex items-start gap-3 rounded-xl border bg-background px-3 py-2.5 shadow-sm',
                          meta ? 'border-brand/25' : 'border-red-300 dark:border-red-500/40',
                        )}
                      >
                        <div className="min-w-0 flex-1">
                          <p className="text-sm font-semibold text-foreground">{meta?.label || code}</p>
                          <p className="font-mono text-[11px] text-muted-foreground">{code}</p>
                          {meta ? (
                            <>
                              <p className="mt-0.5 text-xs text-muted-foreground">{meta.description}</p>
                              <VariableMeta variable={meta} />
                            </>
                          ) : (
                            <p className="mt-0.5 text-xs font-semibold text-red-600 dark:text-red-400">Variable unavailable — remove or replace it.</p>
                          )}
                        </div>
                        <span className="mt-0.5 shrink-0 rounded-md bg-muted px-1.5 py-0.5 text-[10px] font-bold text-muted-foreground">SUM</span>
                        <Button
                          type="button"
                          size="sm"
                          variant="outline"
                          className={cn(ICON_BUTTON, 'border-border/80 bg-card hover:border-destructive hover:text-destructive')}
                          onClick={() => remove(code)}
                          title="Remove variable"
                          aria-label="Remove variable"
                        >
                          <X className="size-3.5" aria-hidden />
                        </Button>
                      </div>
                    )
                  })}
                </div>
              </FormSection>
            </div>
          </div>
        </div>

        <DialogFooter className={MODAL_FOOTER}>
          <div className="flex items-center gap-3">
            {hadMapping ? (
              <Button
                type="button"
                variant="outline"
                className="h-11 rounded-xl border-destructive/40 px-4 text-sm font-semibold text-destructive hover:bg-destructive/10 hover:text-destructive"
                onClick={clear}
                disabled={saving}
              >
                <Trash2 className="mr-2 size-4" aria-hidden />
                Clear Mapping
              </Button>
            ) : (
              <p className="hidden text-xs text-muted-foreground sm:block">Select one or more variables, then save the mapping.</p>
            )}
          </div>
          <div className="flex flex-col-reverse gap-2 sm:flex-row sm:items-center">
            <Button
              type="button"
              variant="outline"
              className="h-11 rounded-xl border-border/80 bg-background px-5 text-sm font-semibold"
              onClick={() => onOpenChange(false)}
              disabled={saving}
            >
              Cancel
            </Button>
            <Button
              type="button"
              className="h-11 rounded-xl bg-black px-5 text-sm font-bold text-white hover:bg-neutral-900 dark:bg-black dark:hover:bg-neutral-900"
              onClick={save}
              disabled={saving || (selected.length === 0 && !hadMapping)}
            >
              {saving ? <Loader2 className="mr-2 size-4 animate-spin" /> : null}
              Save Mapping
            </Button>
          </div>
        </DialogFooter>
      </DialogContent>
    </Dialog>
  )
}

function HistoryDialog({ component, varByCode, open, onOpenChange }) {
  const { toast } = useToast()
  const [loaded, setLoaded] = useState({ id: null, items: [] })
  const loading = open && !!component && loaded.id !== component.id
  const items = loaded.items

  useEffect(() => {
    if (!open || !component) return
    let cancelled = false
    getAccountingMappingHistory(component.id)
      .then((res) => { if (!cancelled) setLoaded({ id: component.id, items: res.data || [] }) })
      .catch((e) => {
        if (cancelled) return
        setLoaded({ id: component.id, items: [] })
        toast({ title: 'Could not load history', description: e.message, variant: 'destructive' })
      })
    return () => { cancelled = true }
  }, [open, component, toast])

  const labelOf = (code) => varByCode[code]?.label || code

  return (
    <Dialog open={open} onOpenChange={onOpenChange}>
      <DialogContent
        showCloseButton
        overlayClassName="bg-black/55 backdrop-blur-sm dark:bg-black/70"
        closeButtonClassName={MODAL_CLOSE}
        className={HISTORY_MODAL_SHELL}
        innerClassName={MODAL_INNER}
        aria-describedby="payroll-accounting-history-desc"
      >
        <div className="min-h-0 flex-1 overflow-y-auto overscroll-contain">
          <ModalHeader
            eyebrow="Audit trail"
            title="Mapping History"
            description={component ? `#${component.sort_order} · ${component.label}` : ''}
            descriptionId="payroll-accounting-history-desc"
          />
          <div className="px-4 py-4 sm:px-7 sm:py-6">
            {loading ? (
              <div className="flex flex-col items-center justify-center gap-3 py-16">
                <Loader2 className="size-8 animate-spin text-brand" />
                <p className="text-sm font-medium text-muted-foreground">Loading history…</p>
              </div>
            ) : items.length === 0 ? (
              <div className="flex flex-col items-center justify-center gap-2 rounded-xl border border-dashed border-border/80 py-14 text-center">
                <History className="size-7 text-muted-foreground/60" aria-hidden />
                <p className="text-sm font-semibold text-foreground">No mapping changes yet</p>
                <p className="text-xs text-muted-foreground">Changes appear here after the mapping is saved or cleared.</p>
              </div>
            ) : (
              <ol className="space-y-3">
                {items.map((h) => (
                  <li key={h.id} className="rounded-2xl border border-border/70 bg-muted/15 p-4 shadow-sm dark:bg-muted/10">
                    <div className="flex flex-wrap items-center justify-between gap-2">
                      <span className={cn('inline-flex items-center rounded-full px-2 py-0.5 text-xs font-semibold capitalize', ACTION_BADGE_CLASS[h.action] || 'bg-secondary')}>
                        {h.action}
                      </span>
                      <span className="text-xs tabular-nums text-muted-foreground">{formatDateTime(h.changed_at)}</span>
                    </div>
                    <p className="mt-2 text-xs text-muted-foreground">
                      By <span className="font-semibold text-foreground">{h.changed_by}</span>
                    </p>
                    <div className="mt-3 grid gap-3 sm:grid-cols-2">
                      <div>
                        <p className="text-[10px] font-extrabold uppercase tracking-[0.06em] text-muted-foreground">Previous</p>
                        <p className="mt-1 text-xs text-foreground">{h.previous_variables?.length ? h.previous_variables.map(labelOf).join(', ') : '—'}</p>
                      </div>
                      <div>
                        <p className="text-[10px] font-extrabold uppercase tracking-[0.06em] text-muted-foreground">New</p>
                        <p className="mt-1 text-xs text-foreground">{h.new_variables?.length ? h.new_variables.map(labelOf).join(', ') : '—'}</p>
                      </div>
                    </div>
                  </li>
                ))}
              </ol>
            )}
          </div>
        </div>
        <DialogFooter className={MODAL_FOOTER}>
          <span />
          <Button
            type="button"
            variant="outline"
            className="h-11 rounded-xl border-border/80 bg-background px-5 text-sm font-semibold"
            onClick={() => onOpenChange(false)}
          >
            Close
          </Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>
  )
}

function CreateComponentDialog({ open, onOpenChange, onCreated }) {
  const { toast } = useToast()
  const [label, setLabel] = useState('')
  const [entryType, setEntryType] = useState('debit')
  const [description, setDescription] = useState('')
  const [saving, setSaving] = useState(false)

  useEffect(() => {
    if (open) { setLabel(''); setEntryType('debit'); setDescription('') }
  }, [open])

  const save = async () => {
    if (!label.trim()) return
    setSaving(true)
    try {
      await createAccountingComponent({ label: label.trim(), entry_type: entryType, description: description.trim() })
      toast({ title: 'Component created' })
      onOpenChange(false)
      onCreated()
    } catch (e) {
      toast({ title: 'Failed to create', description: e.message, variant: 'destructive' })
    } finally {
      setSaving(false)
    }
  }

  return (
    <Dialog open={open} onOpenChange={onOpenChange}>
      <DialogContent
        showCloseButton
        overlayClassName="bg-black/55 backdrop-blur-sm dark:bg-black/70"
        closeButtonClassName={MODAL_CLOSE}
        className={HISTORY_MODAL_SHELL}
        innerClassName={MODAL_INNER}
        aria-describedby="create-component-desc"
      >
        <div className="min-h-0 flex-1 overflow-y-auto overscroll-contain">
          <ModalHeader
            eyebrow="Payroll accounting"
            title="New Accounting Component"
            description="Add a custom accounting component to the chart. You can configure its variable mapping after creation."
            descriptionId="create-component-desc"
          />
          <div className="space-y-5 px-4 py-4 sm:px-7 sm:py-6">
            <div>
              <label className="mb-1.5 block text-sm font-semibold text-foreground">Component Name</label>
              <Input
                className="h-11 rounded-xl border-border/80 bg-background shadow-sm dark:bg-input/45"
                placeholder="e.g. DUE TO EAZZYGAS"
                value={label}
                onChange={(e) => setLabel(e.target.value)}
                maxLength={120}
              />
            </div>
            <div>
              <label className="mb-1.5 block text-sm font-semibold text-foreground">Entry Type</label>
              <div className="inline-flex rounded-lg border border-border/70 bg-background p-0.5 shadow-sm">
                <button
                  type="button"
                  onClick={() => setEntryType('debit')}
                  className={cn(
                    'rounded-md px-4 py-2 text-sm font-extrabold uppercase tracking-wide transition-all',
                    entryType === 'debit' ? 'bg-blue-600 text-white shadow-sm' : 'text-muted-foreground hover:text-foreground',
                  )}
                >
                  DR — Debit
                </button>
                <button
                  type="button"
                  onClick={() => setEntryType('credit')}
                  className={cn(
                    'rounded-md px-4 py-2 text-sm font-extrabold uppercase tracking-wide transition-all',
                    entryType === 'credit' ? 'bg-violet-600 text-white shadow-sm' : 'text-muted-foreground hover:text-foreground',
                  )}
                >
                  CR — Credit
                </button>
              </div>
            </div>
            <div>
              <label className="mb-1.5 block text-sm font-semibold text-foreground">Description <span className="font-normal text-muted-foreground">(optional)</span></label>
              <Input
                className="h-11 rounded-xl border-border/80 bg-background shadow-sm dark:bg-input/45"
                placeholder="Short description"
                value={description}
                onChange={(e) => setDescription(e.target.value)}
                maxLength={255}
              />
            </div>
          </div>
        </div>
        <DialogFooter className={MODAL_FOOTER}>
          <span />
          <div className="flex flex-col-reverse gap-2 sm:flex-row sm:items-center">
            <Button
              type="button"
              variant="outline"
              className="h-11 rounded-xl border-border/80 bg-background px-5 text-sm font-semibold"
              onClick={() => onOpenChange(false)}
              disabled={saving}
            >
              Cancel
            </Button>
            <Button
              type="button"
              className="h-11 rounded-xl bg-black px-5 text-sm font-bold text-white hover:bg-neutral-900 dark:bg-black dark:hover:bg-neutral-900"
              onClick={save}
              disabled={saving || !label.trim()}
            >
              {saving ? <Loader2 className="mr-2 size-4 animate-spin" /> : <Plus className="mr-2 size-4" />}
              Create Component
            </Button>
          </div>
        </DialogFooter>
      </DialogContent>
    </Dialog>
  )
}

const COMPARE_SHELL =
  'flex max-h-[min(94dvh,calc(100dvh-1.5rem))] w-[calc(100vw-1.5rem)] max-w-[calc(100vw-1.5rem)] flex-col overflow-hidden rounded-2xl border border-border/80 bg-card p-0 text-card-foreground shadow-[0_24px_80px_-28px_rgba(0,0,0,0.55)] sm:max-h-[min(94vh,calc(100dvh-1.5rem))] sm:w-[min(calc(100vw-2rem),96rem)] sm:max-w-[min(calc(100vw-2rem),96rem)] dark:border-white/10 dark:bg-card'

function formatPeso(v) {
  if (v == null) return ''
  return new Intl.NumberFormat('en-PH', { style: 'currency', currency: 'PHP' }).format(v)
}

function CompareDialog({ open, onOpenChange }) {
  const { toast } = useToast()
  const [companies, setCompanies] = useState([])
  const [companyId, setCompanyId] = useState('')
  const [runs, setRuns] = useState([])
  const [runId, setRunId] = useState('')
  const [loadingRuns, setLoadingRuns] = useState(false)
  const [loading, setLoading] = useState(false)
  const [data, setData] = useState(null)

  useEffect(() => {
    if (!open) return
    getCompanies({ lite: true }).then((res) => setCompanies(res.companies || res.data || [])).catch(() => {})
  }, [open])

  useEffect(() => {
    if (!companyId) { setRuns([]); setRunId(''); return }
    let cancelled = false
    setLoadingRuns(true)
    getAccountingFinalizedRuns(companyId)
      .then((res) => { if (!cancelled) { setRuns(res.data || []); setRunId('') } })
      .catch(() => { if (!cancelled) setRuns([]) })
      .finally(() => { if (!cancelled) setLoadingRuns(false) })
    return () => { cancelled = true }
  }, [companyId])

  const run = async () => {
    if (!runId || !companyId) return
    setLoading(true)
    try {
      const res = await compareAccountingEntry(runId, companyId)
      setData(res)
    } catch (e) {
      toast({ title: 'Comparison failed', description: e.message, variant: 'destructive' })
    } finally {
      setLoading(false)
    }
  }

  const merged = useMemo(() => {
    if (!data) return []
    const hardcoded = data.hardcoded.rows
    const mapping = data.mapping_based.rows
    const maxLen = Math.max(hardcoded.length, mapping.length)
    const rows = []
    for (let i = 0; i < maxLen; i++) {
      const h = hardcoded[i] || {}
      const m = mapping[i] || {}
      const hAmount = (h.debit ?? 0) + (h.credit ?? 0)
      const mAmount = (m.debit ?? 0) + (m.credit ?? 0)
      const diff = Math.round((mAmount - hAmount) * 100) / 100
      rows.push({ h, m, diff })
    }
    return rows
  }, [data])

  return (
    <Dialog open={open} onOpenChange={onOpenChange}>
      <DialogContent
        showCloseButton
        overlayClassName="bg-black/55 backdrop-blur-sm dark:bg-black/70"
        closeButtonClassName={MODAL_CLOSE}
        className={COMPARE_SHELL}
        innerClassName={MODAL_INNER}
        aria-describedby="payroll-compare-desc"
      >
        <div className="min-h-0 flex-1 overflow-y-auto overscroll-contain">
          <ModalHeader
            eyebrow="Comparison"
            title="Hardcoded vs Mapping-Based Entry"
            description="Compare the current hardcoded accounting entry with what the variable mappings would produce for the same payroll run."
            descriptionId="payroll-compare-desc"
          />

          <div className="space-y-5 px-4 py-4 sm:px-7 sm:py-6">
            <div className="flex flex-wrap items-end gap-3">
              <div className="min-w-0">
                <label className="mb-1 block text-xs font-semibold text-muted-foreground">Company</label>
                <select
                  value={companyId}
                  onChange={(e) => { setCompanyId(e.target.value); setData(null) }}
                  className="h-11 min-w-56 rounded-xl border border-border/80 bg-background px-3 text-sm font-medium shadow-sm outline-none focus:border-brand focus:ring-2 focus:ring-brand/25 dark:bg-input/45"
                >
                  <option value="">Select company…</option>
                  {companies.map((c) => <option key={c.id} value={c.id}>{c.name}</option>)}
                </select>
              </div>
              <div className="min-w-0">
                <label className="mb-1 block text-xs font-semibold text-muted-foreground">Pay Period (Cutoff)</label>
                <select
                  value={runId}
                  onChange={(e) => { setRunId(e.target.value); setData(null) }}
                  disabled={!companyId || loadingRuns}
                  className="h-11 min-w-64 rounded-xl border border-border/80 bg-background px-3 text-sm font-medium shadow-sm outline-none focus:border-brand focus:ring-2 focus:ring-brand/25 disabled:opacity-60 dark:bg-input/45"
                >
                  <option value="">{loadingRuns ? 'Loading cutoffs…' : runs.length ? 'Select cutoff…' : companyId ? 'No finalized runs' : 'Select company first'}</option>
                  {runs.map((r) => <option key={r.id} value={r.id}>{r.label}</option>)}
                </select>
              </div>
              <Button
                onClick={run}
                disabled={loading || !runId || !companyId}
                className="h-11 rounded-xl bg-black px-5 text-sm font-bold text-white hover:bg-neutral-900 dark:bg-black dark:hover:bg-neutral-900"
              >
                {loading ? <Loader2 className="mr-2 size-4 animate-spin" /> : <GitCompareArrows className="mr-2 size-4" />}
                Compare
              </Button>
            </div>

            {data ? (
              <>
                <div className="flex flex-wrap gap-4 text-xs text-muted-foreground">
                  <span>Run #{data.run.id}: {data.run.pay_period_start} → {data.run.pay_period_end}</span>
                  <span>Company: {data.company.name}</span>
                </div>
                <div className="overflow-x-auto rounded-2xl border border-border/70 bg-white dark:bg-input/15">
                  <table className="w-full min-w-[72rem] border-collapse text-sm">
                    <thead>
                      <tr className={TABLE_HEAD_ROW}>
                        <th className={cn(TH, 'w-10 text-center')}>#</th>
                        <th className={cn(TH, 'w-[18rem]')}>Hardcoded Label</th>
                        <th className={cn(TH, 'w-28 text-right')}>DR</th>
                        <th className={cn(TH, 'w-28 text-right')}>CR</th>
                        <th className={cn(TH, 'w-[18rem]')}>Mapping Label</th>
                        <th className={cn(TH, 'w-16 text-center')}>Type</th>
                        <th className={cn(TH, 'w-28 text-right')}>DR</th>
                        <th className={cn(TH, 'w-28 text-right')}>CR</th>
                        <th className={cn(TH, 'w-28 text-right')}>Difference</th>
                      </tr>
                    </thead>
                    <tbody>
                      {merged.map(({ h, m, diff }, i) => (
                        <tr
                          key={i}
                          className={cn(
                            'border-b border-border/55',
                            diff !== 0 && 'bg-amber-50/60 dark:bg-amber-500/[0.06]',
                          )}
                        >
                          <td className={cn(TD, 'text-center tabular-nums font-mono text-muted-foreground')}>{i + 1}</td>
                          <td className={cn(TD, 'font-medium')}>{h.label || '—'}</td>
                          <td className={cn(TD, 'text-right tabular-nums font-mono')}>{h.debit ? formatPeso(h.debit) : ''}</td>
                          <td className={cn(TD, 'text-right tabular-nums font-mono')}>{h.credit ? formatPeso(h.credit) : ''}</td>
                          <td className={cn(TD, 'font-medium')}>{m.label || '—'}</td>
                          <td className={cn(TD, 'text-center')}>{m.entry_type ? <EntryTypeBadge type={m.entry_type} /> : ''}</td>
                          <td className={cn(TD, 'text-right tabular-nums font-mono')}>{m.debit ? formatPeso(m.debit) : ''}</td>
                          <td className={cn(TD, 'text-right tabular-nums font-mono')}>{m.credit ? formatPeso(m.credit) : ''}</td>
                          <td className={cn(TD, 'text-right tabular-nums font-mono font-bold', diff > 0 && 'text-emerald-600', diff < 0 && 'text-red-600')}>
                            {diff !== 0 ? formatPeso(diff) : '—'}
                          </td>
                        </tr>
                      ))}
                    </tbody>
                    <tfoot>
                      <tr className="border-t-2 border-border bg-muted/30 font-bold">
                        <td className={TD} />
                        <td className={cn(TD, 'text-xs uppercase')}>Hardcoded totals</td>
                        <td className={cn(TD, 'text-right tabular-nums font-mono')}>{formatPeso(data.hardcoded.debit_total)}</td>
                        <td className={cn(TD, 'text-right tabular-nums font-mono')}>{formatPeso(data.hardcoded.credit_total)}</td>
                        <td className={cn(TD, 'text-xs uppercase')}>Mapping totals</td>
                        <td className={TD} />
                        <td className={cn(TD, 'text-right tabular-nums font-mono')}>{formatPeso(data.mapping_based.debit_total)}</td>
                        <td className={cn(TD, 'text-right tabular-nums font-mono')}>{formatPeso(data.mapping_based.credit_total)}</td>
                        <td className={TD} />
                      </tr>
                    </tfoot>
                  </table>
                </div>
              </>
            ) : !loading ? (
              <div className="flex flex-col items-center justify-center gap-2 rounded-xl border border-dashed border-border/80 bg-background py-14 text-center">
                <GitCompareArrows className="size-7 text-muted-foreground/60" aria-hidden />
                <p className="text-sm font-semibold text-foreground">Select a company and cutoff to compare</p>
                <p className="text-xs text-muted-foreground">Pick a finalized payroll run from the dropdowns above.</p>
              </div>
            ) : (
              <div className="flex flex-col items-center justify-center gap-3 py-16">
                <Loader2 className="size-8 animate-spin text-brand" />
                <p className="text-sm font-medium text-muted-foreground">Computing both entries…</p>
              </div>
            )}
          </div>
        </div>

        <DialogFooter className={MODAL_FOOTER}>
          <span />
          <Button
            type="button"
            variant="outline"
            className="h-11 rounded-xl border-border/80 bg-background px-5 text-sm font-semibold"
            onClick={() => onOpenChange(false)}
          >
            Close
          </Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>
  )
}

export default function AdminPayrollAccountingMappingPage() {
  const { user } = useAuth()
  const { toast } = useToast()
  const canManage = useMemo(() => new Set(user?.permissions ?? []).has('payroll_accounting.manage'), [user])

  const [components, setComponents] = useState([])
  const [variables, setVariables] = useState([])
  const [loading, setLoading] = useState(true)
  const [statusFilter, setStatusFilter] = useState('all')
  const [search, setSearch] = useState('')
  const [editing, setEditing] = useState(null)
  const [historyFor, setHistoryFor] = useState(null)
  const [compareOpen, setCompareOpen] = useState(false)
  const [createOpen, setCreateOpen] = useState(false)

  const load = useCallback(async () => {
    setLoading(true)
    try {
      const [compRes, varRes] = await Promise.all([getAccountingComponents(), getPayrollVariables()])
      setComponents(compRes.data || [])
      setVariables(varRes.data || [])
    } catch (e) {
      toast({ title: 'Could not load mappings', description: e.message, variant: 'destructive' })
    } finally {
      setLoading(false)
    }
  }, [toast])

  useEffect(() => { load() }, [load])

  const varByCode = useMemo(() => Object.fromEntries(variables.map((v) => [v.code, v])), [variables])

  const counts = useMemo(() => {
    const configured = components.filter((c) => c.mapping_status === 'Configured').length
    return { all: components.length, configured, notConfigured: components.length - configured }
  }, [components])

  const filtered = useMemo(() => {
    const q = search.trim().toLowerCase()
    return components.filter((c) => {
      if (statusFilter !== 'all' && c.mapping_status !== statusFilter) return false
      if (!q) return true
      return (
        c.label.toLowerCase().includes(q) ||
        (c.selected_variables || []).some((v) =>
          v.variable_code.toLowerCase().includes(q) || (varByCode[v.variable_code]?.label || '').toLowerCase().includes(q),
        )
      )
    })
  }, [components, statusFilter, search, varByCode])

  const countForFilter = (value) => (value === 'Configured' ? counts.configured : value === 'Not Configured' ? counts.notConfigured : counts.all)

  return (
    <div className={cn(PAGE_SHELL, 'space-y-5 md:space-y-6')}>
      <div className="space-y-2">
        <div className="flex items-start justify-between gap-3">
          <div className="flex min-w-0 items-start gap-3">
            <div className="mt-0.5 flex h-10 w-10 shrink-0 items-center justify-center rounded-xl border border-brand/20 bg-brand/10 text-brand shadow-sm">
              <Settings2 className="h-5 w-5" />
            </div>
            <h1 className="pt-0.5 text-[26px] font-extrabold tracking-tight text-foreground md:text-[30px]">
              Payroll Accounting
            </h1>
          </div>
          <div className="flex shrink-0 items-center gap-2">
            <Button
              onClick={() => setCompareOpen(true)}
              className="h-10 rounded-xl bg-black px-4 font-semibold text-white shadow-sm hover:bg-neutral-900 dark:bg-black dark:hover:bg-neutral-900"
            >
              <GitCompareArrows className="mr-2 size-4" />
              Compare Entry
            </Button>
            {canManage && (
              <Button
                onClick={() => setCreateOpen(true)}
                className="h-10 rounded-xl bg-brand px-4 font-semibold text-brand-foreground shadow-sm shadow-brand/20 hover:bg-brand-strong"
              >
                <Plus className="mr-2 size-4" />
                New Component
              </Button>
            )}
            <Button
              onClick={load}
              disabled={loading}
              variant="outline"
              className="h-10 rounded-xl border-border/80 bg-card px-4 font-semibold shadow-sm"
            >
              <RefreshCw className={cn('mr-2 size-4', loading ? 'animate-spin' : '')} />
              Refresh
            </Button>
          </div>
        </div>
        <p className="max-w-4xl pl-13 text-sm font-medium leading-6 text-muted-foreground">
          Map each accounting component to the existing HRIS payroll variables that supply its amount. Mappings read
          finalized payroll data only — payroll computation and finalized payslips are never modified.
        </p>
      </div>

      <div className="grid gap-3 sm:grid-cols-2 xl:grid-cols-4">
        <StatCard icon={<ClipboardList className="size-5" aria-hidden />} value={counts.all} label="Accounting Components" />
        <StatCard icon={<CheckCircle2 className="size-5" aria-hidden />} value={counts.configured} label="Configured" tone="text-emerald-600 dark:text-emerald-300" />
        <StatCard icon={<CircleDot className="size-5" aria-hidden />} value={counts.notConfigured} label="Not Configured" tone="text-muted-foreground" />
        <StatCard icon={<Database className="size-5" aria-hidden />} value={variables.length} label="HRIS Variables" tone="text-blue-600 dark:text-blue-300" />
      </div>

      <Card className={CARD_SHELL}>
        <CardHeader className="px-4 pb-3 pt-5 sm:px-5">
          <CardTitle className="text-[17px] font-extrabold">Variable mappings</CardTitle>
          <CardDescription className="text-sm">
            All accounting components and their assigned HRIS payroll variables. Filter by status or search by component or variable.
          </CardDescription>
        </CardHeader>
        <CardContent className="space-y-4 px-4 pb-5 sm:px-5">
          <div className="flex flex-col gap-4 border-b border-border/60 pb-4">
            <div
              className="inline-flex w-fit flex-wrap rounded-xl border border-border/60 bg-muted/40 p-1 shadow-inner dark:bg-muted/30"
              role="tablist"
              aria-label="Mapping status filter"
            >
              {STATUS_FILTERS.map(({ value, label }) => (
                <button
                  key={value}
                  type="button"
                  role="tab"
                  aria-selected={statusFilter === value}
                  onClick={() => setStatusFilter(value)}
                  className={cn(
                    'rounded-lg px-4 py-2.5 text-sm font-semibold transition-all',
                    statusFilter === value
                      ? 'bg-card text-foreground shadow-sm ring-1 ring-border/60'
                      : 'text-muted-foreground hover:text-foreground',
                  )}
                >
                  <span className="inline-flex items-center">
                    {label}
                    {value !== 'all' && countForFilter(value) > 0 ? (
                      <span className="ml-2 inline-flex h-5 min-w-5 items-center justify-center rounded-full bg-muted px-1.5 text-[11px] font-bold tabular-nums text-muted-foreground">
                        {countForFilter(value)}
                      </span>
                    ) : null}
                  </span>
                </button>
              ))}
            </div>

            <div className="relative max-w-md">
              <Search className="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-muted-foreground" />
              <Input
                className="h-11 rounded-xl border-border/80 bg-background pl-9 shadow-sm dark:bg-input/45"
                placeholder="Search component or variable…"
                value={search}
                onChange={(e) => setSearch(e.target.value)}
              />
            </div>
          </div>

          <div className="overflow-hidden rounded-2xl border border-border/70 bg-white dark:bg-input/15">
            {loading ? (
              <div className="flex flex-col items-center justify-center gap-3 py-16">
                <Loader2 className="size-8 animate-spin text-brand" />
                <p className="text-sm font-medium text-muted-foreground">Loading mappings…</p>
              </div>
            ) : (
              <ComponentsTable
                items={filtered}
                varByCode={varByCode}
                canManage={canManage}
                onEdit={setEditing}
                onHistory={setHistoryFor}
                onDelete={async (comp) => {
                  try {
                    await deleteAccountingComponent(comp.id)
                    toast({ title: `"${comp.label}" deleted` })
                    load()
                  } catch (e) {
                    toast({ title: 'Delete failed', description: e.message, variant: 'destructive' })
                  }
                }}
              />
            )}
          </div>
        </CardContent>
      </Card>

      <MappingDialog
        component={editing}
        components={components}
        variables={variables}
        varByCode={varByCode}
        open={!!editing}
        onOpenChange={(v) => { if (!v) setEditing(null) }}
        onSaved={load}
      />

      <HistoryDialog
        component={historyFor}
        varByCode={varByCode}
        open={!!historyFor}
        onOpenChange={(v) => { if (!v) setHistoryFor(null) }}
      />

      <CompareDialog
        open={compareOpen}
        onOpenChange={setCompareOpen}
      />

      <CreateComponentDialog
        open={createOpen}
        onOpenChange={setCreateOpen}
        onCreated={load}
      />
    </div>
  )
}
