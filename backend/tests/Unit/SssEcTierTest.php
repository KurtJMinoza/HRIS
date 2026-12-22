<?php

namespace Tests\Unit;

use App\Services\PayrollCalculatorService;
use Tests\TestCase;

class SssEcTierTest extends TestCase
{
    public function test_sss_ec_is_ten_for_msc_below_fifteen_thousand(): void
    {
        $calc = app(PayrollCalculatorService::class);
        $sss = $calc->calculateSSS(14744.0);

        $this->assertSame(14500.0, (float) $sss['msc_used']);
        $this->assertEqualsWithDelta(10.0, (float) $sss['ec_amount'], 0.01);
        $this->assertEqualsWithDelta(1460.0, (float) $sss['employer_amount'] + (float) $sss['ec_amount'], 0.01);
    }

    public function test_sss_ec_is_thirty_for_msc_at_or_above_fifteen_thousand(): void
    {
        $calc = app(PayrollCalculatorService::class);
        $sss = $calc->calculateSSS(18000.0);

        $this->assertSame(18000.0, (float) $sss['msc_used']);
        $this->assertEqualsWithDelta(30.0, (float) $sss['ec_amount'], 0.01);
    }
}