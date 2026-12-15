<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'phone',
        'email',
        'password',
        'role',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'remember_token',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'must_set_password' => 'boolean',
            'permissions' => 'array',
        ];
    }

    public function isAdmin(): bool
    {
        return $this->role === 'admin';
    }

    /** Administrators can do everything; a worker only what an administrator switched on. */
    public function hasPermission(string $permission): bool
    {
        return $this->isAdmin() || in_array($permission, $this->permissions ?? [], true);
    }

    /** The permissions switched on for this person, in the order config/nachal.php lists them. */
    public function grantedPermissions(): array
    {
        return array_values(array_intersect(array_keys(config('nachal.permissions')), $this->permissions ?? []));
    }

    /**
     * What this person can do, so the app shows only the buttons that will work.
     *
     * @return array<string, bool>
     */
    public function abilities(): array
    {
        $abilities = ['manage' => $this->isAdmin()];
        foreach (array_keys(config('nachal.permissions')) as $permission) {
            $abilities[$permission] = $this->hasPermission($permission);
        }

        return $abilities;
    }
}
