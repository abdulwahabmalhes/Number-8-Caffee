<?php

namespace Database\Seeders;

use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;
use App\Models\User;
use Illuminate\Support\Facades\Hash;

class AdminSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        $admin = User::firstOrCreate(
            ['email' => 'admin@numbereight.com'],
            [
                'name' => 'Admin User',
                // Never a fixed default: set ADMIN_SEED_PASSWORD or a random one is generated and printed once.
                'password' => Hash::make($seedPassword = env('ADMIN_SEED_PASSWORD') ?: \Illuminate\Support\Str::password(16)),
            ]
        );

        if ($admin->wasRecentlyCreated) {
            if (\Spatie\Permission\Models\Role::where('name', 'Super Admin')->exists()) {
                $admin->assignRole('Super Admin');
            }
            if (!env('ADMIN_SEED_PASSWORD') && $this->command) {
                $this->command->warn('Admin password (shown once, change it after first login): ' . $seedPassword);
            }
        }

        // Note: In Phase 1 we mentioned Spatie Permission, if we haven't assigned a role, 
        // they can at least log in if Filament allows all Users by default. 
        // Filament allows all by default unless User implements FilamentUser.
    }
}
