<?php

namespace Database\Seeders;

use App\Models\Desk;
use App\Models\Permission;
use App\Models\Role;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    use WithoutModelEvents;

    /**
     * Seed the application's database.
     */
    public function run(): void
    {
        $rolesAndPermissionsSeededAt = ['created_at' => '2026-09-15 16:49:22', 'updated_at' => '2026-09-15 16:49:22'];
        $desksSeededAt = ['created_at' => '2026-09-15 16:49:23', 'updated_at' => '2026-09-15 16:49:23'];
        $permissionNames = ['manage-users', 'manage-masters', 'create-tokens', 'edit-tokens', 'edit-protected-tokens', 'manage-workers', 'manage-documents', 'view-reports', 'view-audit'];
        foreach ($permissionNames as $name) {
            Permission::firstOrCreate(['name' => $name], ['label' => ucwords(str_replace('-', ' ', $name))] + $rolesAndPermissionsSeededAt);
        }
        $roles = [];
        foreach (['super-admin' => 'Super Administrator', 'administrator' => 'Administrator', 'data-entry' => 'Data Entry Operator', 'viewer' => 'Viewer / Auditor', 'agency' => 'Agency', 'company' => 'Company'] as $name => $label) {
            $roles[$name] = Role::firstOrCreate(['name' => $name], ['label' => $label] + $rolesAndPermissionsSeededAt);
        }
        $roles['super-admin']->permissions()->sync(Permission::pluck('id'));
        $roles['administrator']->permissions()->sync(Permission::whereIn('name', ['manage-masters', 'create-tokens', 'edit-tokens', 'manage-workers', 'manage-documents', 'view-reports'])->pluck('id'));
        $roles['data-entry']->permissions()->sync(Permission::whereIn('name', ['manage-workers', 'manage-documents'])->pluck('id'));
        $roles['viewer']->permissions()->sync(Permission::whereIn('name', ['view-reports', 'view-audit'])->pluck('id'));
        foreach ([['Reception Desk', 'REC'], ['Visa Wing', 'VISA'], ['Labour Wing', 'LAB'], ['Consular Approval', 'CONS']] as [$name, $code]) {
            Desk::firstOrCreate(['code' => $code], ['name' => $name, 'is_active' => true] + $desksSeededAt);
        }

        $this->call([
            UserSeeder::class,
            TokenCategorySeeder::class,
            DocumentRequirementSeeder::class,
            CompanySeeder::class,
            AgencySeeder::class,
            AgencyPortalUserSeeder::class,
            TokenSeeder::class,
            WorkerSeeder::class,
            HistorySeeder::class,
        ]);
    }
}
