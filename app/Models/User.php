<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Facades\DB;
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

    public function isLeader(): bool
    {
        return $this->role === 'leader';
    }

    /** Administrators and workers see the whole church; a ministry leader only their ministries. */
    public function seesEveryone(): bool
    {
        return ! $this->isLeader();
    }

    /** The services and churches whose attendance this person marks, as an usher. */
    public function usherOf(): BelongsToMany
    {
        return $this->belongsToMany(Service::class, 'service_usher');
    }

    /** The administrator who added them. */
    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** The ministries this person leads (deleted ministries drop out by themselves). */
    public function ledMinistries(): BelongsToMany
    {
        return $this->belongsToMany(Ministry::class, 'ministry_leaders')->withTimestamps();
    }

    /** @return list<int> */
    public function ledMinistryIds(): array
    {
        return $this->ledMinistries()->orderBy('ministries.id')->pluck('ministries.id')->map(fn ($id) => (int) $id)->all();
    }

    /** The switches that apply to this person's role: config 'permissions' or 'leader_permissions'. */
    public static function permissionKeysFor(string $role): array
    {
        return match ($role) {
            'leader' => array_keys(config('nachal.leader_permissions')),
            'worker' => array_keys(config('nachal.permissions')),
            default => [],
        };
    }

    /** Every ability the app knows about, whatever the role. */
    public static function allAbilities(): array
    {
        return array_values(array_unique([
            ...array_keys(config('nachal.permissions')),
            ...array_keys(config('nachal.leader_permissions')),
        ]));
    }

    /**
     * Administrators can do everything; others only what an administrator switched on for their
     * role. A worker who may edit members may also add them; a leader has a separate switch.
     */
    public function hasPermission(string $permission): bool
    {
        if ($this->isAdmin()) {
            return true;
        }
        if ($permission === 'add_members' && ! $this->isLeader()) {
            return $this->hasPermission('edit_members');
        }

        return in_array($permission, $this->grantedPermissions(), true);
    }

    /** The permissions switched on for this person, in the order config/nachal.php lists them. */
    public function grantedPermissions(): array
    {
        return array_values(array_intersect(self::permissionKeysFor((string) $this->role), $this->permissions ?? []));
    }

    /**
     * What this person can do, so the app shows only the buttons that will work.
     *
     * @return array<string, bool>
     */
    public function abilities(): array
    {
        $abilities = ['manage' => $this->isAdmin()];
        foreach (self::allAbilities() as $permission) {
            $abilities[$permission] = $this->hasPermission($permission);
        }

        return $abilities;
    }

    /** @var array<string, true>|null The member ids a leader may see, worked out once per request. */
    private ?array $visibleMembers = null;

    /**
     * The members a leader may see, as a set (id => true): people in a ministry they lead who are
     * not archived. Null means everyone.
     *
     * @return array<string, true>|null
     */
    public function visibleMemberSet(): ?array
    {
        if ($this->seesEveryone()) {
            return null;
        }

        return $this->visibleMembers ??= DB::table('member_ministry')
            ->join('members', 'members.id', '=', 'member_ministry.member_id')
            ->whereIn('member_ministry.ministry_id', $this->ledMinistryIds())
            ->whereNull('members.deleted_at')
            ->whereNull('members.archived_at')
            ->distinct()
            ->pluck('members.id')
            ->mapWithKeys(fn ($id) => [$id => true])
            ->all();
    }

    /** Forget the worked-out set, after a change that could alter it. */
    public function forgetVisibleMembers(): void
    {
        $this->visibleMembers = null;
    }

    public function canSeeMember(string $memberId): bool
    {
        $set = $this->visibleMemberSet();

        return $set === null || isset($set[$memberId]);
    }

    /**
     * Changes whenever the set of people this person may see changes (a leader given another
     * ministry, someone leaving their ministry, a role change). Phones send it back with each
     * sync; when it no longer matches, they download everything again, dropping anyone they
     * may no longer see.
     */
    public function scopeKey(): string
    {
        $set = $this->visibleMemberSet();
        if ($set === null) {
            return 'all';
        }
        $ids = array_keys($set);
        sort($ids);

        return 'leader-'.substr(sha1(implode(',', $this->ledMinistryIds()).'|'.implode(',', $ids)), 0, 16);
    }
}
