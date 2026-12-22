<?php

namespace Tests\Unit;

use App\Models\RefundRequest;
use PHPUnit\Framework\TestCase;

class RefundRequestPayslipLabelTest extends TestCase
{
    public function test_other_reason_uses_first_line_of_reason_notes(): void
    {
        $refund = new RefundRequest([
            'reason' => RefundRequest::REASON_OTHER,
            'reason_notes' => "SSS refund Oct 30\nextra detail",
        ]);

        $this->assertSame('SSS refund Oct 30', $refund->payslipReasonDisplayLabel());
    }

    public function test_other_reason_without_notes_falls_back_to_other(): void
    {
        $refund = new RefundRequest([
            'reason' => RefundRequest::REASON_OTHER,
        ]);

        $this->assertSame('Other', $refund->payslipReasonDisplayLabel());
    }
}