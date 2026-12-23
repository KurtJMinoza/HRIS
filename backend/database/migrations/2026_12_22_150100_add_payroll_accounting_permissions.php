<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $perms = [
            ['slug' => 'payroll_accounting.view', 'module' => 'payroll_accounting', 'label' => 'View payroll accounting mappings', 'description' => 'Open the Payroll Accounting Variable Mapping page'],
            ['slug' => 'payroll_accounting.manage', 'module' => 'payroll_accounting', 'label' => 'Manage payroll accounting mappings', 'description' => 'Create, edit, and remove variable mappings for accounting components'],
        ];

        foreach ($perms as $perm) {
            if (! DB::table('permissions')->where('slug', $perm['slug'])->exists()) {
                DB::table('permissions')->insert(array_merge($perm, [
                    'created_at' => now(),
                    'updated_at' => now(),
                ]));
            }
        }

        $roleKeys = ['super_admin', 'admin', 'admin_hr', 'payroll_admin'];

        $permIds = DB::table('permissions')
            ->whereIn('slug', ['payroll_accounting.view', 'payroll_accounting.manage'])
            ->pluck('id');

        foreach ($roleKeys as $roleKey) {
            foreach ($permIds as $permId) {
                DB::table('role_permissions')->insertOrIgnore([
                    'role_key' => $roleKey,
                    'permission_id' => $permId,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        }
    }

    public function down(): void
    {
        $slugs = ['payroll_accounting.view', 'payroll_accounting.manage'];
        $permIds = DB::table('permissions')->whereIn('slug', $slugs)->pluck('id');

        DB::table('role_permissions')->whereIn('permission_id', $permIds)->delete();
        DB::table('permissions')->whereIn('slug', $slugs)->delete();
    }
};
