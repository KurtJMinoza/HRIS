<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\DeductionType;
use App\Models\PayComponent;
use App\Models\PayrollBatchRun;
use App\Models\PayrollEmployee;
use App\Models\PayrollLine;
use App\Models\Payslip;
use App\Models\User;
use App\Services\DeductionAlphalistService;
use App\Services\PayrollLinePersistService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\TestCase;

class DeductionAlphalistReportTest extends TestCase
{
    use RefreshDatabase;

    private int $runSequence = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
    }

    public function test_it_uses_actual_finalized_transactions_and_aggregates_each_employee_once(): void
    {
        $companyA = Company::query()->create(['name' => 'Company A']);
        $companyB = Company::query()->create(['name' => 'Company B']);
        $cruz = $this->employee($companyA, 'Juan', 'David', 'Cruz');
        $delaCruz = $this->employee($companyB, 'Maria', 'Santos', 'Dela Cruz', false);

        $this->finalizedLine($cruz, $companyA, 'FAMES_EVERY_15', 1500.00);
        $this->finalizedLine($cruz, $companyA, 'FAMES_EVERY_30', 500.00);
        $this->finalizedLine($cruz, $companyA, 'FAMES_EVERY_15', -100.00, ['transaction_status' => 'reversed']);
        $this->finalizedLine($cruz, $companyA, 'LENDING_SALARY_DEDUCTION_EVERY_15', 900.00);
        $this->finalizedLine($delaCruz, $companyB, 'FAMES_EVERY_15', 2500.00);
        $this->finalizedLine($delaCruz, $companyB, 'FAMES_EVERY_30', 700.00, [], Payslip::STATUS_VOIDED);

        $report = app(DeductionAlphalistService::class)->report('FAMES', '2026-11-16', '2026-11-30');

        $this->assertSame(2, $report['employee_count']);
        $this->assertSame(3, $report['loan_count']);
        $this->assertSame('4400.00', $report['grand_total']);
        $this->assertSame('Cruz, Juan D.', $report['employees'][0]['full_name']);
        $this->assertSame('FAMES EVERY 15', $report['employees'][0]['loan_name']);
        $this->assertSame('1400.00', $report['employees'][0]['total_deduction']);
        $this->assertSame('Company A', $report['employees'][0]['company_name']);
        $this->assertSame('FAMES EVERY 30', $report['employees'][1]['loan_name']);
        $this->assertSame('500.00', $report['employees'][1]['total_deduction']);
        $this->assertSame('Dela Cruz, Maria S.', $report['employees'][2]['full_name']);
        $this->assertSame('2500.00', $report['employees'][2]['total_deduction']);

        $cutoffs = app(DeductionAlphalistService::class)->listFinalizedCutoffs();
        $this->assertSame([
            [
                'key' => '2026-11-16|2026-11-30',
                'from_date' => '2026-11-16',
                'to_date' => '2026-11-30',
                'company_count' => 2,
            ],
        ], $cutoffs);
    }

    public function test_it_resolves_category_from_existing_deduction_configuration_and_exports_one_sheet(): void
    {
        $company = Company::query()->create(['name' => 'Company A']);
        $employee = $this->employee($company, 'Mark', 'Pedro', 'Garcia');
        $component = PayComponent::query()->create([
            'name' => 'AWIC Deduction',
            'code' => 'AWIC_DEDUCTION_EVERY_15',
            'type' => PayComponent::TYPE_DEDUCTION,
            'category' => 'loan',
            'calculation_type' => PayComponent::CALC_FIXED,
            'default_value' => 0,
            'is_taxable' => false,
            'is_active' => true,
        ]);
        $deductionType = DeductionType::query()->create([
            'name' => 'AWIC Loan',
            'slug' => 'awic-loan',
            'type' => DeductionType::TYPE_LOAN,
            'pay_component_id' => $component->id,
            'is_active' => true,
        ]);

        $this->finalizedLine(
            $employee,
            $company,
            'EMP_DED_'.$deductionType->id,
            1200.00,
            ['deduction_type_id' => $deductionType->id],
            Payslip::STATUS_FINALIZED,
            'deduction',
        );
        $this->finalizedLine($employee, $company, 'LENDING_SALARY_DEDUCTION_EVERY_30', 999.00);

        $service = app(DeductionAlphalistService::class);
        $report = $service->report('AWIC', '2026-11-16', '2026-11-30');
        $export = $service->xlsx('AWIC', '2026-11-16', '2026-11-30');

        $this->assertSame(1, $report['employee_count']);
        $this->assertSame(1, $report['loan_count']);
        $this->assertSame('1200.00', $report['grand_total']);
        $this->assertSame('AWIC_ALPHALIST_2026-11-16_2026-11-30.xlsx', $export['filename']);

        ob_start();
        ($export['write'])();
        $content = (string) ob_get_clean();
        $path = tempnam(sys_get_temp_dir(), 'deduction-alphalist-');
        file_put_contents($path, $content);

        try {
            $spreadsheet = IOFactory::load($path);
            $sheet = $spreadsheet->getActiveSheet();

            $this->assertSame(1, $spreadsheet->getSheetCount());
            $this->assertSame('AWIC DEDUCTION ALPHALIST', $sheet->getCell('A1')->getValue());
            $this->assertSame('November 16–30, 2026', $sheet->getCell('A2')->getValue());
            $this->assertSame('Full Name', $sheet->getCell('A4')->getValue());
            $this->assertSame('Company', $sheet->getCell('B4')->getValue());
            $this->assertSame('Loan', $sheet->getCell('C4')->getValue());
            $this->assertSame('Total AWIC', $sheet->getCell('D4')->getValue());
            $this->assertSame('Garcia, Mark P.', $sheet->getCell('A5')->getValue());
            $this->assertSame('AWIC Loan', $sheet->getCell('C5')->getValue());
            $this->assertSame('=SUM(D5:D5)', $sheet->getCell('D6')->getValue());
            $this->assertSame('Total employees: 1 | Loan entries: 1', $sheet->getCell('A8')->getValue());
        } finally {
            if (is_file($path)) {
                unlink($path);
            }
        }
    }

    public function test_finalized_payroll_line_cache_is_invalidated_after_line_persistence(): void
    {
        $company = Company::query()->create(['name' => 'Company A']);
        $employee = $this->employee($company, 'Carlo', 'Manuel', 'Reyes');
        $service = app(DeductionAlphalistService::class);

        $this->assertSame('0.00', $service->report('LENDING', '2026-11-16', '2026-11-30')['grand_total']);
        $line = $this->finalizedLine($employee, $company, 'LENDING_SALARY_DEDUCTION_EVERY_30', 1000.00);

        $this->assertSame('0.00', $service->report('LENDING', '2026-11-16', '2026-11-30')['grand_total']);
        app(PayrollLinePersistService::class)->clearPayrollCaches(Payslip::query()->findOrFail($line->payslip_id));

        $this->assertSame('1000.00', $service->report('LENDING', '2026-11-16', '2026-11-30')['grand_total']);
    }

    public function test_it_keeps_each_loan_component_on_a_separate_employee_row(): void
    {
        $company = Company::query()->create(['name' => 'MCHISI LPG']);
        $employee = $this->employee($company, 'Carmelo', 'Ramos', 'Calipayan');

        $this->finalizedLine($employee, $company, 'LENDING_APPLIANCE_LOAN_EVERY_15_AND_30', 542.50);
        $this->finalizedLine($employee, $company, 'LENDING_EMERGENCY_DEDUCTION_15_AND_30', 850.00);
        $this->finalizedLine($employee, $company, 'LENDING_SALARY_DEDUCTION_EVERY_15_AND_30', 850.00);

        $report = app(DeductionAlphalistService::class)->report('LENDING', '2026-11-16', '2026-11-30');

        $this->assertSame(1, $report['employee_count']);
        $this->assertSame(3, $report['loan_count']);
        $this->assertSame('2242.50', $report['grand_total']);
        $this->assertSame('Calipayan, Carmelo R.', $report['employees'][0]['full_name']);
        $this->assertSame('MCHISI LPG', $report['employees'][0]['company_name']);
        $this->assertSame('LENDING APPLIANCE LOAN EVERY 15 AND 30', $report['employees'][0]['loan_name']);
        $this->assertSame('542.50', $report['employees'][0]['total_deduction']);
        $this->assertSame('LENDING EMERGENCY DEDUCTION 15 AND 30', $report['employees'][1]['loan_name']);
        $this->assertSame('850.00', $report['employees'][1]['total_deduction']);
        $this->assertSame('LENDING SALARY DEDUCTION EVERY 15 AND 30', $report['employees'][2]['loan_name']);
        $this->assertSame('850.00', $report['employees'][2]['total_deduction']);
    }

    public function test_it_includes_historical_draft_lines_when_the_parent_payroll_snapshot_is_finalized(): void
    {
        $company = Company::query()->create(['name' => 'Company A']);
        $employee = $this->employee($company, 'Ana', 'Maria', 'Santos');

        $this->finalizedLine(
            $employee,
            $company,
            'AWIC_DEDUCTION_EVERY_15_AND_30',
            750.00,
            [],
            Payslip::STATUS_FINALIZED,
            'pay_component',
            PayrollLine::STATUS_DRAFT,
            PayrollEmployee::STATUS_DRAFT,
        );

        $report = app(DeductionAlphalistService::class)->report('AWIC', '2026-11-16', '2026-11-30');

        $this->assertSame(1, $report['employee_count']);
        $this->assertSame('750.00', $report['grand_total']);
        $this->assertSame('Santos, Ana M.', $report['employees'][0]['full_name']);
    }

    public function test_it_rejects_unauthorized_and_invalid_category_requests(): void
    {
        $employee = User::factory()->create(['role' => User::ROLE_EMPLOYEE]);
        $this->actingAs($employee)
            ->getJson('/api/reports/deduction-alphalist/cutoffs')
            ->assertForbidden();

        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $this->actingAs($admin)
            ->getJson('/api/reports/deduction-alphalist?category=OTHER&from_date=2026-11-16&to_date=2026-11-30')
            ->assertUnprocessable()
            ->assertJsonValidationErrors('category');
    }

    private function employee(Company $company, string $firstName, string $middleName, string $lastName, bool $active = true): User
    {
        return User::factory()->create([
            'company_id' => $company->id,
            'first_name' => $firstName,
            'middle_name' => $middleName,
            'last_name' => $lastName,
            'role' => User::ROLE_EMPLOYEE,
            'is_active' => $active,
        ]);
    }

    /** @param array<string, mixed> $metadata */
    private function finalizedLine(
        User $employee,
        Company $company,
        string $componentCode,
        float $amount,
        array $metadata = [],
        string $payslipStatus = Payslip::STATUS_FINALIZED,
        string $sourceType = 'pay_component',
        string $lineStatus = PayrollLine::STATUS_FINALIZED,
        string $payrollEmployeeStatus = PayrollEmployee::STATUS_FINALIZED,
    ): PayrollLine {
        $batch = PayrollBatchRun::query()->create([
            'payroll_module' => PayrollBatchRun::MODULE_STANDARD,
            'batch_key' => 'deduction-alphalist-'.$this->runSequence++,
            'company_id' => $company->id,
            'pay_period_start' => '2026-11-16',
            'pay_period_end' => '2026-11-30',
            'status' => PayrollBatchRun::STATUS_FINALIZED,
            'employee_count' => 1,
        ]);
        $payslip = Payslip::query()->create([
            'payroll_module' => Payslip::MODULE_STANDARD,
            'user_id' => $employee->id,
            'payroll_batch_run_id' => $batch->id,
            'company_id' => $company->id,
            'pay_period_start' => '2026-11-16',
            'pay_period_end' => '2026-11-30',
            'period_slot' => $this->runSequence,
            'status' => $payslipStatus,
        ]);
        $payrollEmployee = PayrollEmployee::query()->create([
            'payroll_module' => PayrollEmployee::MODULE_STANDARD,
            'payslip_id' => $payslip->id,
            'payroll_batch_run_id' => $batch->id,
            'user_id' => $employee->id,
            'company_id' => $company->id,
            'pay_period_start' => '2026-11-16',
            'pay_period_end' => '2026-11-30',
            'status' => $payrollEmployeeStatus,
        ]);

        return PayrollLine::query()->create([
            'payroll_employee_id' => $payrollEmployee->id,
            'payslip_id' => $payslip->id,
            'line_key' => $componentCode,
            'component_code' => $componentCode,
            'component_name' => str_replace('_', ' ', $componentCode),
            'type' => PayrollLine::TYPE_DEDUCTION,
            'amount' => $amount,
            'source_type' => $sourceType,
            'metadata' => $metadata,
            'status' => $lineStatus,
        ]);
    }
}
