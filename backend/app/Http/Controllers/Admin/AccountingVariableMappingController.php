<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AccountingComponent;
use App\Models\Company;
use App\Models\Payslip;
use App\Models\PayrollBatchRun;
use App\Services\PayrollAccountingEntryService;
use App\Services\PayrollAccountingVariableService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AccountingVariableMappingController extends Controller
{
    public function __construct(
        private readonly PayrollAccountingVariableService $service,
    ) {}

    /**
     * GET /api/admin/payroll-accounting/components
     * List all 28 accounting components with their current variable mappings.
     */
    public function index(): JsonResponse
    {
        $components = $this->service->listComponentsWithMappings();

        return response()->json([
            'data' => $components->map(fn (AccountingComponent $c) => [
                'id' => $c->id,
                'sort_order' => $c->sort_order,
                'slug' => $c->slug,
                'label' => $c->label,
                'description' => $c->description,
                'entry_type' => $c->entry_type ?? 'debit',
                'is_active' => $c->is_active,
                'variable_count' => $c->variableMappings->count(),
                'mapping_status' => $c->variableMappings->isEmpty() ? 'Not Configured' : 'Configured',
                'selected_variables' => $c->variableMappings->map(fn ($m) => [
                    'id' => $m->id,
                    'variable_code' => $m->variable_code,
                    'aggregation_method' => $m->aggregation_method,
                    'is_active' => $m->is_active,
                ])->values(),
                'updated_at' => $c->updated_at?->toIso8601String(),
            ])->values(),
        ]);
    }

    /**
     * GET /api/admin/payroll-accounting/variables
     * Discover all available HRIS payroll variables.
     */
    public function variables(): JsonResponse
    {
        return response()->json([
            'data' => $this->service->discoverVariablesUnique(),
        ]);
    }

    /**
     * POST /api/admin/payroll-accounting/components
     * Create a new accounting component.
     */
    public function store(Request $request): JsonResponse
    {
        $request->validate([
            'label' => 'required|string|max:120',
            'entry_type' => 'required|string|in:debit,credit',
            'description' => 'nullable|string|max:255',
        ]);

        $label = trim($request->input('label'));
        if (AccountingComponent::query()->where('slug', 'accounts_receivables')->exists()
            && preg_match('/accounts?\s*receivable/i', $label)) {
            return response()->json([
                'message' => 'Use the existing ACCOUNTS RECEIVABLES component — it is labeled per SBU (e.g. ACCOUNTS RECEIVABLES (AWIC)) on each company entry.',
            ], 422);
        }

        $maxSort = (int) AccountingComponent::query()->max('sort_order');
        $slug = \Illuminate\Support\Str::slug($request->input('label'), '_');
        $baseSlug = $slug ?: 'custom_component';
        $counter = 0;
        while (AccountingComponent::query()->where('slug', $slug ?: $baseSlug)->exists()) {
            $counter++;
            $slug = $baseSlug.'_'.$counter;
        }

        $component = AccountingComponent::create([
            'sort_order' => $maxSort + 1,
            'slug' => $slug ?: $baseSlug,
            'label' => $label,
            'description' => trim($request->input('description', '')),
            'entry_type' => $request->input('entry_type'),
            'is_active' => true,
        ]);

        return response()->json([
            'message' => 'Component created.',
            'component' => [
                'id' => $component->id,
                'sort_order' => $component->sort_order,
                'slug' => $component->slug,
                'label' => $component->label,
                'entry_type' => $component->entry_type,
            ],
        ], 201);
    }

    /**
     * DELETE /api/admin/payroll-accounting/components/{id}
     * Delete a custom accounting component (and its mappings + history).
     */
    public function destroy(int $id): JsonResponse
    {
        $component = AccountingComponent::findOrFail($id);

        $component->delete();

        return response()->json(['message' => 'Component deleted.']);
    }

    /**
     * PUT /api/admin/payroll-accounting/components/{id}/mapping
     * Save variable mapping for one accounting component.
     */
    public function saveMapping(Request $request, int $id): JsonResponse
    {
        $component = AccountingComponent::findOrFail($id);

        $request->validate([
            'variables' => 'present|array',
            'variables.*.variable_code' => 'required|string|max:100',
            'variables.*.aggregation_method' => 'nullable|string|in:sum',
        ]);

        $this->service->saveMapping(
            $component,
            $request->input('variables', []),
            $request->user(),
        );

        $component->load('variableMappings');

        return response()->json([
            'message' => 'Mapping saved.',
            'component' => [
                'id' => $component->id,
                'slug' => $component->slug,
                'label' => $component->label,
                'entry_type' => $component->entry_type ?? 'debit',
                'variable_count' => $component->variableMappings->count(),
                'mapping_status' => $component->variableMappings->isEmpty() ? 'Not Configured' : 'Configured',
                'selected_variables' => $component->variableMappings->map(fn ($m) => [
                    'id' => $m->id,
                    'variable_code' => $m->variable_code,
                    'aggregation_method' => $m->aggregation_method,
                    'is_active' => $m->is_active,
                ])->values(),
            ],
        ]);
    }

    /**
     * DELETE /api/admin/payroll-accounting/components/{id}/mapping
     * Clear all variable mappings for one accounting component.
     */
    public function clearMapping(Request $request, int $id): JsonResponse
    {
        $component = AccountingComponent::findOrFail($id);

        $this->service->clearMapping($component, $request->user());

        return response()->json(['message' => 'Mapping cleared.']);
    }

    /**
     * PATCH /api/admin/payroll-accounting/components/{id}/entry-type
     * Update the debit/credit side of one accounting component.
     */
    public function updateEntryType(Request $request, int $id): JsonResponse
    {
        $component = AccountingComponent::findOrFail($id);

        $request->validate([
            'entry_type' => 'required|string|in:debit,credit',
        ]);

        $component->update(['entry_type' => $request->input('entry_type')]);

        return response()->json([
            'message' => 'Entry type updated.',
            'component' => [
                'id' => $component->id,
                'entry_type' => $component->entry_type,
            ],
        ]);
    }

    /**
     * GET /api/admin/payroll-accounting/finalized-runs?company_id=…
     * List finalized payroll runs that have payslips for a company (most recent first, limit 30).
     */
    public function finalizedRuns(Request $request): JsonResponse
    {
        $companyId = (int) $request->input('company_id', 0);
        if ($companyId <= 0) {
            return response()->json(['data' => []]);
        }

        $runs = PayrollBatchRun::query()
            ->where('status', PayrollBatchRun::STATUS_FINALIZED)
            ->whereIn('id', fn ($q) => $q->select('payroll_batch_run_id')->from('payslips')
                ->where('company_id', $companyId)->whereIn('status', Payslip::lockingStatuses()))
            ->orderByDesc('pay_period_end')
            ->limit(30)
            ->get(['id', 'pay_period_start', 'pay_period_end', 'payroll_module', 'reference_date']);

        return response()->json([
            'data' => $runs->map(fn (PayrollBatchRun $r) => [
                'id' => $r->id,
                'pay_period_start' => $r->pay_period_start?->toDateString(),
                'pay_period_end' => $r->pay_period_end?->toDateString(),
                'payroll_module' => $r->payroll_module,
                'label' => ($r->pay_period_start?->format('M j') ?? '?').' – '.($r->pay_period_end?->format('M j, Y') ?? '?')
                    .($r->payroll_module && $r->payroll_module !== 'standard' ? ' ('.ucfirst($r->payroll_module).')' : ''),
            ])->values(),
        ]);
    }

    /**
     * GET /api/admin/payroll-accounting/compare/{runId}/{companyId}
     * Side-by-side comparison: hardcoded entry vs mapping-based entry.
     */
    public function compare(Request $request, int $runId, int $companyId): JsonResponse
    {
        $run = PayrollBatchRun::findOrFail($runId);
        $company = Company::findOrFail($companyId);
        $actor = $request->user();

        try {
            $hardcoded = app(PayrollAccountingEntryService::class)->hardcodedEntryRows($run, $company, $actor);
        } catch (\RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        $mappingBased = $this->service->mappingBasedEntry($run, $company, $actor);

        $hardcodedDebitTotal = round(array_sum(array_column($hardcoded, 'debit')), 2);
        $hardcodedCreditTotal = round(array_sum(array_column($hardcoded, 'credit')), 2);
        $mappingDebitTotal = round(array_sum(array_column($mappingBased, 'debit')), 2);
        $mappingCreditTotal = round(array_sum(array_column($mappingBased, 'credit')), 2);

        return response()->json([
            'run' => [
                'id' => $run->id,
                'pay_period_start' => $run->pay_period_start?->toDateString(),
                'pay_period_end' => $run->pay_period_end?->toDateString(),
            ],
            'company' => ['id' => $company->id, 'name' => $company->name],
            'hardcoded' => [
                'rows' => $hardcoded,
                'debit_total' => $hardcodedDebitTotal,
                'credit_total' => $hardcodedCreditTotal,
            ],
            'mapping_based' => [
                'rows' => $mappingBased,
                'debit_total' => $mappingDebitTotal,
                'credit_total' => $mappingCreditTotal,
            ],
        ]);
    }

    /**
     * GET /api/admin/payroll-accounting/components/{id}/history
     * Mapping change audit trail.
     */
    public function history(int $id): JsonResponse
    {
        $component = AccountingComponent::findOrFail($id);
        $history = $this->service->mappingHistory($component);

        return response()->json([
            'data' => $history->map(fn ($h) => [
                'id' => $h->id,
                'action' => $h->action,
                'previous_variables' => $h->previous_variables,
                'new_variables' => $h->new_variables,
                'changed_by' => $h->changedByUser?->name ?? '—',
                'changed_at' => $h->changed_at?->toIso8601String(),
            ])->values(),
        ]);
    }
}
