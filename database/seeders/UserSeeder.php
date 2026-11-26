<?php

namespace Database\Seeders;

use App\Models\Role;
use App\Models\User;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;
use LogicException;

class UserSeeder extends Seeder
{
    use WithoutModelEvents;

    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        $roleIds = Role::pluck('id', 'name');

        foreach ($this->records() as $record) {
            $roleId = $record['role'] === null
                ? null
                : ($roleIds[$record['role']] ?? throw new LogicException('Seed the ['.$record['role'].'] role before seeding users.'));

            if (password_get_info($record['password'])['algoName'] !== 'bcrypt') {
                throw new LogicException('Invalid imported password hash for '.$record['email'].'.');
            }

            $user = User::firstOrNew(['email' => $record['email']]);
            $user->forceFill([
                'name' => $record['name'],
                'email' => $record['email'],
                'email_verified_at' => $record['email_verified_at'],
                'role_id' => $roleId,
                'is_active' => $record['is_active'],
                'last_login_at' => $record['last_login_at'],
                'remember_token' => null,
                'created_at' => $record['created_at'],
                'updated_at' => $record['updated_at'],
            ]);
            $user->setRawAttributes(array_merge($user->getAttributes(), ['password' => $record['password']]));
            $user->timestamps = false;
            $user->save();
        }
    }

    /**
     * @return array<int, array{
     *     name: string,
     *     email: string,
     *     email_verified_at: ?string,
     *     password: string,
     *     role: ?string,
     *     is_active: bool,
     *     last_login_at: ?string,
     *     created_at: ?string,
     *     updated_at: ?string
     * }>
     */
    private function records(): array
    {
        return [
            [
                'name' => 'Admin User',
                'email' => 'mission.bandarseribegawan@mofa.gov.bd',
                'email_verified_at' => '2025-10-18 20:47:38',
                'password' => '$2y$12$Ij8Nfa60B3X8WVB96kGuGuDKxRhKQC.EnxZyju41YV.zVIFaev3i.',
                'role' => 'administrator',
                'is_active' => true,
                'last_login_at' => '2026-11-15 12:11:02',
                'created_at' => '2025-10-18 20:47:38',
                'updated_at' => '2026-11-15 12:11:02',
            ],
            [
                'name' => 'BoeselAdmins User',
                'email' => 'boeseladmin@gmail.com',
                'email_verified_at' => '2025-10-18 20:47:39',
                'password' => '$2y$12$j8ETpvFiGPlT87yPOdixhuIFCMEtIMPjWFwsK5jV.i3gE.pQygP8C',
                'role' => 'data-entry',
                'is_active' => false,
                'last_login_at' => null,
                'created_at' => '2025-10-18 20:47:39',
                'updated_at' => '2026-10-14 13:24:51',
            ],
            [
                'name' => 'Super Admin User',
                'email' => 'superadmin@gmail.com',
                'email_verified_at' => '2025-10-18 20:47:39',
                'password' => '$2y$12$CB1W2OfdNXjXihazki8a2ebPxlw0vnU8FsDrmeJehIQ.IvoqY3jWe',
                'role' => 'super-admin',
                'is_active' => true,
                'last_login_at' => '2026-11-26 22:50:54',
                'created_at' => '2025-10-18 20:47:39',
                'updated_at' => '2026-11-26 22:50:54',
            ],
            [
                'name' => 'BRHC Admin User',
                'email' => 'brhcadmin@gmail.com',
                'email_verified_at' => '2025-10-18 20:47:39',
                'password' => '$2y$12$Kg4k2V9Uuq7TCadodP9K.e.z/qi3CXIy9twV0bb3BD2/EsmpgRanO',
                'role' => 'administrator',
                'is_active' => false,
                'last_login_at' => null,
                'created_at' => '2025-10-18 20:47:39',
                'updated_at' => '2026-10-14 13:24:33',
            ],
            [
                'name' => 'Khairul Arefin',
                'email' => 'khairularifinsabir@gmail.com',
                'email_verified_at' => '2025-10-18 20:47:39',
                'password' => '$2y$12$Ij8Nfa60B3X8WVB96kGuGuDKxRhKQC.EnxZyju41YV.zVIFaev3i.',
                'role' => 'administrator',
                'is_active' => false,
                'last_login_at' => null,
                'created_at' => '2025-10-18 20:47:39',
                'updated_at' => '2026-09-22 16:46:47',
            ],
            [
                'name' => 'Ms Fateema Bareeza',
                'email' => 'fateema.labourwing@gmail.com',
                'email_verified_at' => '2025-10-18 20:47:39',
                'password' => '$2y$12$NfbMoOufPVQR3zN19N7k3.3os0m7fn63fNiD8FQxlm6Mb/To.BXU2',
                'role' => 'administrator',
                'is_active' => true,
                'last_login_at' => '2026-10-09 16:26:35',
                'created_at' => '2025-10-22 06:29:25',
                'updated_at' => '2026-10-14 13:25:57',
            ],
            [
                'name' => 'Joynal Abedin',
                'email' => 'Bhcgov9@gmail.com',
                'email_verified_at' => '2025-10-18 20:47:39',
                'password' => '$2y$12$Ij8Nfa60B3X8WVB96kGuGuDKxRhKQC.EnxZyju41YV.zVIFaev3i.',
                'role' => 'administrator',
                'is_active' => false,
                'last_login_at' => null,
                'created_at' => null,
                'updated_at' => '2026-09-22 16:46:44',
            ],
            [
                'name' => 'Rashama Karmakar',
                'email' => 'rashama2010@gmail.com',
                'email_verified_at' => '2025-10-18 20:47:39',
                'password' => '$2y$12$Ij8Nfa60B3X8WVB96kGuGuDKxRhKQC.EnxZyju41YV.zVIFaev3i.',
                'role' => 'administrator',
                'is_active' => false,
                'last_login_at' => null,
                'created_at' => null,
                'updated_at' => '2026-09-22 16:46:55',
            ],
            [
                'name' => 'High Commissioner',
                'email' => 'hc.bandarseribegawan@mofa.gov.bd',
                'email_verified_at' => '2025-10-18 20:47:39',
                'password' => '$2y$12$ApOjNYcTSWJXLT8TtJ7diesXMcOYYY.nMY0O3TV7XVG7yT7EO8cea',
                'role' => 'administrator',
                'is_active' => true,
                'last_login_at' => '2026-09-22 10:52:40',
                'created_at' => null,
                'updated_at' => '2026-09-22 10:52:40',
            ],
            [
                'name' => 'Md Abu Bakkar Siddique',
                'email' => 'labourwingbrunei@gmail.com',
                'email_verified_at' => null,
                'password' => '$2y$12$ywltDMeVsHWeD8LTtgFCt.wBOs4h6mAmbhQcfYPIdqgSaOCScu7Q2',
                'role' => 'administrator',
                'is_active' => false,
                'last_login_at' => null,
                'created_at' => '2025-11-24 01:34:22',
                'updated_at' => '2026-09-22 16:46:49',
            ],
            [
                'name' => 'Md Ekhlas Uddin',
                'email' => 'eklassd@gmail.com',
                'email_verified_at' => null,
                'password' => '$2y$12$ApOjNYcTSWJXLT8TtJ7diesXMcOYYY.nMY0O3TV7XVG7yT7EO8cea',
                'role' => 'administrator',
                'is_active' => true,
                'last_login_at' => '2026-11-25 14:49:50',
                'created_at' => '2025-12-05 00:03:20',
                'updated_at' => '2026-11-25 14:49:50',
            ],
            [
                'name' => 'Naureen Tabassum',
                'email' => 'naureentabassum12@gmail.com',
                'email_verified_at' => null,
                'password' => '$2y$12$POR1zw581c8lzJQW/4oy8Ot4ywGVL0/zqZlzi3sBzHeaig4RrP3Em',
                'role' => 'administrator',
                'is_active' => true,
                'last_login_at' => '2026-11-26 19:01:59',
                'created_at' => '2026-05-13 00:07:48',
                'updated_at' => '2026-11-26 19:01:59',
            ],
            [
                'name' => 'Md Kamrul Hasan Sagar',
                'email' => 'sagor@bd2bn.com',
                'email_verified_at' => null,
                'password' => '$2y$12$UUZTVo6XXAe237CxwqTABOneqmuKWdJNadJQepPdjfFBmtkGpEvN6',
                'role' => 'administrator',
                'is_active' => true,
                'last_login_at' => '2026-09-17 08:59:28',
                'created_at' => '2026-07-20 10:10:31',
                'updated_at' => '2026-10-14 13:23:11',
            ],
            [
                'name' => 'aman',
                'email' => 'aman@gmail.com',
                'email_verified_at' => null,
                'password' => '$2y$12$UdtLZMNkIwIvDcgaXTharO9kqxeW.r6R0iLiVLaKXdp1NCEu2AzKO',
                'role' => 'administrator',
                'is_active' => false,
                'last_login_at' => null,
                'created_at' => '2026-07-31 08:20:37',
                'updated_at' => '2026-09-22 16:46:37',
            ],
            [
                'name' => 'Applicant Entry Sync (system)',
                'email' => 'applicant-entry-sync@system.invalid',
                'email_verified_at' => null,
                'password' => '$2y$12$KgBL1g30i84btbqvpBbJpO2DENMXW1CBzF8YFrI2CmrYc8Jwr/POy',
                'role' => null,
                'is_active' => false,
                'last_login_at' => null,
                'created_at' => '2026-11-15 12:12:59',
                'updated_at' => '2026-11-15 12:12:59',
            ],
        ];
    }
}
