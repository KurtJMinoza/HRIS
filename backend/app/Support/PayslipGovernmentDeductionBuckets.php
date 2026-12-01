<?php

namespace App\Support;

use App\Models\DeductionScheduleSetting;

/**
 * Classifies payslip deduction lines for payroll registers and reports.
 * Statutory government amounts must not include employee loans or other custom deductions
 * whose labels mention SSS, PhilHealth, Pag-IBIG, etc.
 */
class PayslipGovernmentDeductionBuckets
{
    public const BUCKET_SSS = 'sss';

    public const BUCKET_PHILHEALTH = 'philhealth';

    public const BUCKET_PAGIBIG = 'pagibig';

    public const BUCKET_WITHHOLDING = 'withholding_tax';

    /**
     * Government column for a payroll register row, or null when the line belongs in other deductions only.
     *
     * @param  array<string, mixed>  $line
     */
    public static function payrollReportBucket(array $line): ?string
    {
        if (self::isNonStatutoryEmployeeDeductionLine($line)) {
            return null;
        }

        $key = strtolower(trim((string) ($line['key'] ?? '')));
        $fromKey = self::bucketFromGovernmentKey($key);
        if ($fromKey !== null) {
            return $fromKey;
        }

        $text = self::lineSearchText($line);
        if (self::textLooksLikeLoan($text)) {
            return null;
        }

        if (str_contains($text, 'philhealth') || str_contains($text, 'phil health')) {
            return self::BUCKET_PHILHEALTH;
        }
        if (str_contains($text, 'pag-ibig') || str_contains($text, 'pagibig') || str_contains($text, 'hdmf')) {
            return self::BUCKET_PAGIBIG;
        }
        if (str_contains($text, 'withholding') || preg_match('/\bwht\b/', $text)) {
            return self::BUCKET_WITHHOLDING;
        }
        if (preg_match('/\bsss\b/', $text)) {
            return self::BUCKET_SSS;
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $line
     */
    public static function isStatutoryGovernmentDeductionLine(array $line): bool
    {
        return self::payrollReportBucket($line) !== null;
    }

    /**
     * @param  array<string, mixed>  $line
     */
    public static function isNonStatutoryEmployeeDeductionLine(array $line): bool
    {
        $key = strtolower(trim((string) ($line['key'] ?? '')));
        if (str_starts_with($key, 'pay_component:')
            || str_starts_with($key, 'deduction:')
            || str_starts_with($key, 'employee_deduction:')) {
            return true;
        }

        $category = strtolower(trim((string) ($line['category'] ?? '')));
        if (in_array($category, ['loan', 'cash_advance', 'deduction', 'other_deduction', 'custom_deduction'], true)) {
            return true;
        }

        $type = strtolower(trim((string) ($line['type'] ?? '')));
        if (in_array($type, ['loan', 'cash_advance'], true)) {
            return true;
        }

        $text = self::lineSearchText($line);
        if (self::textLooksLikeLoan($text)) {
            return true;
        }
        if (str_contains($text, 'cash advance') || str_contains($text, 'cash_advance')) {
            return true;
        }

        return false;
    }

    public static function textLooksLikeLoan(string $haystack): bool
    {
        $haystack = strtolower(trim($haystack));
        if ($haystack === '') {
            return false;
        }

        return str_contains($haystack, 'loan')
            || str_contains($haystack, 'salary loan')
            || str_contains($haystack, 'calamity loan')
            || str_contains($haystack, 'amortization');
    }

    /**
     * @param  array<string, mixed>  $line
     */
    public static function lineSearchText(array $line): string
    {
        return strtolower(trim(implode(' ', array_filter([
            (string) ($line['category'] ?? ''),
            (string) ($line['component'] ?? ''),
            (string) ($line['component_code'] ?? ''),
            (string) ($line['code'] ?? ''),
            (string) ($line['key'] ?? ''),
            (string) ($line['label'] ?? ''),
            (string) ($line['name'] ?? ''),
            (string) ($line['component_name'] ?? ''),
            (string) ($line['description'] ?? ''),
            (string) ($line['source_type'] ?? ''),
            (string) ($line['calculation_standard'] ?? ''),
            (string) ($line['type'] ?? ''),
        ]))));
    }

    private static function bucketFromGovernmentKey(string $key): ?string
    {
        return match ($key) {
            strtolower(DeductionScheduleSetting::GOV_SSS) => self::BUCKET_SSS,
            strtolower(DeductionScheduleSetting::GOV_PHILHEALTH) => self::BUCKET_PHILHEALTH,
            strtolower(DeductionScheduleSetting::GOV_PAGIBIG) => self::BUCKET_PAGIBIG,
            strtolower(DeductionScheduleSetting::GOV_WITHHOLDING) => self::BUCKET_WITHHOLDING,
            default => null,
        };
    }
}