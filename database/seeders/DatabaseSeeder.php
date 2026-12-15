<?php

namespace Database\Seeders;

use App\Models\Ministry;
use App\Models\User;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        foreach ([
            'Choir', 'Ushering', 'Youth', "Children's ministry", 'Media',
            'Prayer team', 'Welfare', 'Evangelism',
        ] as $name) {
            Ministry::firstOrCreate(['name' => $name]);
        }

        // A sign-in for trying the app on this computer only. On a live server,
        // create real accounts with: php artisan nachal:user 0241234567
        if (app()->isLocal()) {
            User::updateOrCreate(
                ['email' => 'admin@nachal.test'],
                ['name' => 'Church Admin', 'phone' => '+233200000000', 'password' => 'password', 'role' => 'admin'],
            );
            $this->command?->info('Local sign-in: phone 020 000 0000, password "password"');
        }
    }
}
