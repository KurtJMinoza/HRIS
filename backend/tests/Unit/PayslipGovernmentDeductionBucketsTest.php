<?php

namespace Tests\Unit;

use App\Models\DeductionScheduleSetting;
use App\Support\PayslipGovernmentDeductionBuckets;
use PHPUnit\Framework\TestCase;

class PayslipGovernmentDeductionBucketsTest extends TestCase
{
    public function test_sss_loan_stays_out_of_government_sss_column(): void
    {
        $statutory = [
            'key' => DeductionScheduleSetting::GOV_SSS,
            'label' => 'SSS (employee)',
            'amount' => 875.0,
        ];
        $loan = [
            'key' => 'pay_component:42',
            'label' => 'SSS Loan',
            'amount' => 500.0,
            'category' => 'loan',
        ];

        $this->assertSame('sss', PayslipGovernmentDeductionBuckets::payrollReportBucket($statutory));
        $this->assertNull(PayslipGovernmentDeductionBuckets::payrollReportBucket($loan));
        $this->assertTrue(PayslipGovernmentDeductionBuckets::isNonStatutoryEmployeeDeductionLine($loan));
    }

    public function test_pagibig_loan_stays_out_of_government_pagibig_column(): void
    {
        $loan = [
            'key' => 'pay_component:7',
            'label' => 'Pag-IBIG Salary Loan',
            'amount' => 300.0,
        ];

        $this->assertNull(PayslipGovernmentDeductionBuckets::payrollReportBucket($loan));
    }

    public function test_legacy_sss_label_without_pay_component_key_remains_statutory(): void
    {
        $line = [
            'key' => 'SSS',
            'label' => 'SSS',
            'amount' => 50.0,
        ];

        $this->assertSame('sss', PayslipGovernmentDeductionBuckets::payrollReportBucket($line));
    }
}