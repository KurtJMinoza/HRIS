<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $this->fixSssEcInStatutoryContributionsJson();

        if (! Schema::hasTable('sss_brackets') || ! Schema::hasColumn('sss_brackets', 'msc')) {
            return;
        }

        foreach (DB::table('sss_brackets')->get() as $row) {
            $msc = (float) ($row->msc ?? 0);
            if ($msc <= 0) {
                continue;
            }
            $ec = $msc >= 15000.0 ? 30.0 : 10.0;
            $employee = round($msc * 0.05, 2);
            $employer = isset($row->employer_ss) ? (float) $row->employer_ss : round($msc * 0.10, 2);
            if (isset($row->employee_ss) && (float) $row->employee_ss > 0) {
                $employee = (float) $row->employee_ss;
            }
            if (isset($row->er_share) && (float) $row->er_share > 0 && ! isset($row->employer_ss)) {
                $employer = (float) $row->er_share;
            }
            $employerTotal = round($employer + $ec, 2);
            $overall = round($employee + $employerTotal, 2);

            $payload = [
                'ec_amount' => $ec,
                'employer_ec' => $ec,
                'employer_total' => $employerTotal,
                'overall_total' => $overall,
                'total' => $overall,
            ];
            if (Schema::hasColumn('sss_brackets', 'employee_total')) {
                $payload['employee_total'] = $employee;
            }

            DB::table('sss_brackets')->where('id', $row->id)->update($payload);
        }
    }

    public function down(): void
    {
        // ponytail: no down — prior EC values may have been wrong flat ₱30
    }

    private function fixSssEcInStatutoryContributionsJson(): void
    {
        if (! Schema::hasTable('statutory_contributions') || ! Schema::hasColumn('statutory_contributions', 'brackets')) {
            return;
        }

        $rows = DB::table('statutory_contributions')->where('code', 'SSS')->get();
        foreach ($rows as $row) {
            $brackets = json_decode((string) ($row->brackets ?? ''), true);
            if (! is_array($brackets) || $brackets === []) {
                continue;
            }
            $changed = false;
            foreach ($brackets as $index => $bracket) {
                if (! is_array($bracket)) {
                    continue;
                }
                $msc = (float) ($bracket['msc'] ?? 0);
                if ($msc <= 0) {
                    continue;
                }
                $ec = $msc >= 15000.0 ? 30.0 : 10.0;
                $employee = round((float) ($bracket['employee_ss'] ?? $bracket['ee_share'] ?? $msc * 0.05), 2);
                $employer = round((float) ($bracket['employer_ss'] ?? $bracket['er_share'] ?? $msc * 0.10), 2);
                $employerTotal = round($employer + $ec, 2);
                $overall = round($employee + $employerTotal, 2);

                $brackets[$index]['ec_amount'] = $ec;
                $brackets[$index]['employer_ec'] = $ec;
                $brackets[$index]['employer_total'] = $employerTotal;
                $brackets[$index]['overall_total'] = $overall;
                $brackets[$index]['total'] = $overall;
                $changed = true;
            }
            if ($changed) {
                DB::table('statutory_contributions')->where('id', $row->id)->update([
                    'brackets' => json_encode($brackets),
                ]);
            }
        }
    }
};