<?php

namespace App\Providers;

use App\Models\User;
use App\Support\Sms\LogGateway;
use App\Support\Sms\SmsGateway;
use App\Support\Sms\SmsOnlineGh;
use Illuminate\Auth\Access\Response;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(SmsGateway::class, fn () => match (config('nachal.sms.driver')) {
            'log' => new LogGateway(config('nachal.sms.sender')),
            default => new SmsOnlineGh(
                (string) config('services.smsonlinegh.key'),
                (string) config('services.smsonlinegh.host'),
                config('nachal.sms.sender'),
            ),
        });
    }

    public function boot(): void
    {
        // Administrators add and remove workers, ministries and members, and delete attendance lists.
        Gate::define('manage', fn (User $user) => $user->isAdmin()
            ? Response::allow()
            : Response::deny('Only administrators can do that.'));

        // The rest an administrator can also allow for each worker or ministry leader
        // (config/nachal.php, 'permissions' and 'leader_permissions').
        $denied = [
            'take_attendance' => "You haven't been allowed to take attendance. Ask an administrator.",
            'edit_members' => "You haven't been allowed to add or edit members. Ask an administrator.",
            'add_members' => "You haven't been allowed to add new people. Ask an administrator.",
            'send_messages' => "You haven't been allowed to send text messages. Ask an administrator.",
            'manage_ministries' => "You haven't been allowed to change ministries and titles. Ask an administrator.",
            'archive_members' => "You haven't been allowed to archive members. Ask an administrator.",
            'keep_open' => "You haven't been allowed to keep attendance open longer. Ask an administrator.",
        ];
        foreach (User::allAbilities() as $permission) {
            Gate::define($permission, function (User $user) use ($permission, $denied) {
                if ($user->hasPermission($permission)) {
                    return Response::allow();
                }
                // For a worker, adding people comes with the "add and edit members" switch.
                $key = $permission === 'add_members' && ! $user->isLeader() ? 'edit_members' : $permission;

                return Response::deny($denied[$key] ?? 'Ask an administrator to allow you to do that.');
            });
        }
    }
}
