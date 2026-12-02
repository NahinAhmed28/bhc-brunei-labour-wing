<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Artisan;

/**
 * Gives every agency with a usable saved email a portal login (password "password").
 *
 * It runs the portal:provision-accounts rules, so an email shared by several agencies or already
 * used by another user stays without a login, and existing logins and their passwords are kept on reruns.
 */
class AgencyPortalUserSeeder extends Seeder
{
    public function run(): void
    {
        Artisan::call('portal:provision-accounts');

        $this->command?->getOutput()->write(Artisan::output());
    }
}
