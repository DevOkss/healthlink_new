<?php

namespace Database\Seeders;

use App\Models\Role;
use App\Models\User;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        $this->call([ReferenceSeeder::class, OrgSeeder::class]);

        $adminRole = Role::where('slug', 'admin')->first();
        User::firstOrCreate(['username' => 'admin'], [
            'name' => 'Admin',
            'email' => 'admin@healthlink.local',
            'password' => 'password',
            'role_id' => $adminRole?->id,
            'is_active' => true,
        ]);
    }
}
