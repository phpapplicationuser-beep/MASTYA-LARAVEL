<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use App\Models\Admin;
use Illuminate\Support\Facades\Hash;
use Spatie\Permission\Models\Role;

class AdminSeeder extends Seeder
{
    public function run(): void
    {
        Role::firstOrCreate(['name' => 'Super Admin', 'guard_name' => 'admin']);
        Role::firstOrCreate(['name' => 'Operations Manager', 'guard_name' => 'admin']);
        Role::firstOrCreate(['name' => 'Support Staff', 'guard_name' => 'admin']);

        $admin = Admin::firstOrCreate(
            ['email' => 'admin@mastya.com'],
            [
                'name' => 'Super Admin',
                'password' => Hash::make('12345678'),
                'is_active' => true
            ]
        );

        $admin->assignRole('Super Admin');
    }
}
