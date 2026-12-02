<?php

namespace Tests\Feature;

use App\Models\Agency;
use App\Models\Company;
use App\Models\User;
use Database\Seeders\AgencyPortalUserSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class AgencyPortalUserSeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_agencies_with_a_usable_email_get_a_login_with_the_default_password(): void
    {
        $agency = Agency::create(['name' => 'Absyar Employment Agency', 'email' => 'absyar.ea@gmail.com', 'is_active' => true]);
        Company::create(['name' => 'Hj Ismail Agricultural Farm', 'email' => 'absyar.ea@gmail.com', 'is_active' => true]);
        $sharedA = Agency::create(['name' => 'Shared One', 'email' => 'shared@example.com', 'is_active' => true]);
        $sharedB = Agency::create(['name' => 'Shared Two', 'email' => 'SHARED@example.com', 'is_active' => true]);
        $noEmail = Agency::create(['name' => 'No Email Agency', 'is_active' => true]);

        $this->seed(AgencyPortalUserSeeder::class);

        $login = $agency->portalUser()->firstOrFail();
        $this->assertSame('absyar.ea@gmail.com', $login->email);
        $this->assertSame('agency', $login->role->name);
        $this->assertTrue(Hash::check('password', $login->getRawOriginal('password')));
        $this->assertTrue($login->canAccessPortal());
        foreach ([$sharedA, $sharedB, $noEmail] as $skipped) {
            $this->assertFalse($skipped->portalUser()->exists());
        }

        $this->post(route('login.attempt'), ['email' => 'absyar.ea@gmail.com', 'password' => 'password'])
            ->assertRedirect(route('portal.dashboard'));
    }

    public function test_reseeding_keeps_existing_logins_and_their_passwords(): void
    {
        $agency = Agency::create(['name' => 'Dhaka Agency', 'email' => 'dhaka@example.com', 'is_active' => true]);
        $this->seed(AgencyPortalUserSeeder::class);
        $login = $agency->portalUser()->firstOrFail();
        $login->forceFill(['password' => 'Changed password 123'])->save();
        $hash = $login->fresh()->getRawOriginal('password');

        $this->seed(AgencyPortalUserSeeder::class);

        $this->assertSame(1, User::where('agency_id', $agency->id)->count());
        $this->assertSame($hash, $login->fresh()->getRawOriginal('password'));
    }
}
