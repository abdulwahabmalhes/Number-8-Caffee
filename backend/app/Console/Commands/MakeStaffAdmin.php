<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;
use Spatie\Permission\Models\Role;

class MakeStaffAdmin extends Command
{
    protected $signature = 'staff:make-admin {email}';

    protected $description = 'Give a staff account the Super Admin role (manager portal + /admin)';

    public function handle(): int
    {
        $user = User::where('email', $this->argument('email'))->first();
        if (!$user) {
            $this->error('No staff user with that email.');

            return self::FAILURE;
        }

        Role::firstOrCreate(['name' => 'Super Admin', 'guard_name' => 'web']);
        $user->assignRole('Super Admin');
        $this->info("{$user->email} is now Super Admin.");

        return self::SUCCESS;
    }
}
