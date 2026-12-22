<?php

namespace Tests\Unit;

use App\Models\PayrollBatchRun;
use App\Models\RefundRequest;
use App\Models\User;
use App\Services\PayrollAccountingEntryService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionClass;
use Tests\TestCase;

class PayrollAccountingEntryRefundCutoffTest extends TestCase
{
    use RefreshDatabase;

    public function test_adjustment_refund_uses_selected_cutoff_not_settlement_batch(): void
    {
        $employee = User::factory()->create();
        $run = PayrollBatchRun::query()->create([
            'batch_key' => 'ut-refund-cutoff-1103',
            'payroll_module' => PayrollBatchRun::MODULE_STANDARD,
            'pay_period_start' => '2026-11-26',
            'pay_period_end' => '2026-12-10',
            'status' => PayrollBatchRun::STATUS_FINALIZED,
        ]);

        $refund = RefundRequest::query()->create([
            'refund_number' => 'RF-UT-CUTOFF-1',
            'employee_id' => $employee->id,
            'direction' => RefundRequest::DIRECTION_UNDERPAYMENT,
            'category' => RefundRequest::CATEGORY_OTHER,
            'reason' => RefundRequest::REASON_OTHER,
            'affected_date' => '2026-10-30',
            'cutoff_start_date' => '2026-10-26',
            'cutoff_end_date' => '2026-11-10',
            'processed_batch_run_id' => $run->id,
            'refund_amount' => 200,
            'original_amount' => 0,
            'corrected_amount' => 200,
            'status' => RefundRequest::STATUS_PROCESSED,
        ]);

        $service = app(PayrollAccountingEntryService::class);
        $match = (new ReflectionClass($service))->getMethod('refundLineMatchesPayrollRun');
        $match->setAccessible(true);

        $line = ['metadata' => ['refund_request_id' => $refund->id]];

        $this->assertFalse($match->invoke($service, $line, $run));
    }
}