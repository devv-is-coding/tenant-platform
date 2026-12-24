<?php

namespace Database\Seeders\Demo;

use App\Enums\Role;
use App\Models\User;
use Illuminate\Database\Seeder;

class SuperAdminSeeder extends Seeder
{
    /**
     * Create the platform's super admin, who belongs to no agency. An account
     * that already has the email is left alone, so running this again never
     * undoes a password changed since.
     */
    public function run(): void
    {
        $email = config()->string('demo.super_admin.email');

        if (User::withTrashed()->where('email', $email)->exists()) {
            return;
        }

        $superAdmin = User::create([
            'username' => 'superadmin',
            'email' => $email,
            'password' => DemoAgencies::passwordFor(Role::SuperAdmin),
            'first_name' => 'Super',
            'last_name' => 'Admin',
            'role' => Role::SuperAdmin,
            'tenant_id' => null,
            'is_active' => true,
        ]);

        $superAdmin->forceFill(['email_verified_at' => now()])->save();
    }
}
