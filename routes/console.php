<?php

use App\Models\User;
use App\Support\PhoneNumber;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;
use Illuminate\Support\Facades\Validator;

/*
| Create a user, or update an existing one, from the command line.
| People sign in with this phone number and password.
|   php artisan nachal:user 0241234567 --name="Pastor James" --role=admin
|   php artisan nachal:user 0245551234 --name="Grace" --role=worker
| Workers can also be added inside the app, under Account > Workers.
| You are asked for the password unless you pass --password.
*/
Artisan::command('nachal:user {phone} {--name=} {--role=admin} {--password=}', function (string $phone) {
    $role = $this->option('role');

    if (! array_key_exists($role, config('nachal.roles'))) {
        $this->error('The role must be admin or worker.');

        return 1;
    }

    $normalized = PhoneNumber::normalize($phone);

    if ($normalized === null) {
        $this->error("\"{$phone}\" doesn't look like a phone number. Try it like 0241234567 or +233241234567.");

        return 1;
    }

    $user = User::firstOrNew(['phone' => $normalized]);
    $name = $this->option('name') ?: ($user->name ?: $this->ask('Name'));
    $password = $this->option('password') ?: $this->secret('Password (at least 8 characters)');

    $validator = Validator::make(
        ['name' => $name, 'password' => $password],
        ['name' => 'required|string|max:255', 'password' => 'required|string|min:8'],
    );

    if ($validator->fails()) {
        foreach ($validator->errors()->all() as $message) {
            $this->error($message);
        }

        return 1;
    }

    $user->fill(['name' => $name, 'role' => $role]);
    $user->forceFill(['password' => $password, 'must_set_password' => false])->save();

    $this->info(($user->wasRecentlyCreated ? 'Created ' : 'Updated ')."{$role} {$name}, who signs in with ".PhoneNumber::display($normalized).'.');

    return 0;
})->purpose('Create or update a Nachal user account (signs in with phone number)');

/*
| Birthday texts, if an administrator has switched them on. The midday run only
| reaches people the morning run missed (no connection, no credit). Needs the
| server's cron to run "php artisan schedule:run" every minute (see README).
*/
Schedule::command('nachal:birthday-texts')->dailyAt(config('nachal.sms.birthday_time'))->withoutOverlapping();
Schedule::command('nachal:birthday-texts')->dailyAt(config('nachal.sms.birthday_retry_time'))->withoutOverlapping();

/*
| A copy of the database every night, and of the member photos when they've changed. Uses the same
| cron as the birthday texts. Administrators see on the Account page when the last copy was made.
*/
Schedule::command('nachal:backup')->dailyAt(config('nachal.backup.time'))->withoutOverlapping(120);
