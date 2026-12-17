<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Ministry;
use App\Models\Service;
use App\Models\User;
use App\Support\PhoneNumber;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * The people who can sign in. An administrator adds a worker by phone number
 * and gets a one-time sign-in code to give them; the worker uses it once and
 * then chooses their own password. Each worker can look people up; an
 * administrator switches on anything else they may do (see 'permissions' in
 * config/nachal.php).
 */
class WorkerController extends Controller
{
    public function index(): JsonResponse
    {
        Gate::authorize('manage');

        $workers = User::with(['ledMinistries', 'createdBy:id,name'])->orderBy('name')->get()->map(fn (User $user) => self::payload($user));

        return response()->json([
            'workers' => $workers,
            'permissions' => self::permissionOptions('worker'),
            'leader_permissions' => self::permissionOptions('leader'),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        Gate::authorize('manage');

        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'phone' => ['required', 'string', 'max:30'],
            'role' => ['required', Rule::in(array_keys(config('nachal.roles')))],
            'permissions' => ['sometimes', 'array'],
            'permissions.*' => ['string', Rule::in(User::allAbilities())],
            ...self::ministryRules(),
        ], [
            'name.required' => 'Enter their name.',
            'phone.required' => 'Enter their phone number.',
            ...self::ministryMessages(),
        ]);
        $ministryIds = self::ledMinistriesFrom($data, $data['role']);

        $phone = PhoneNumber::normalize($data['phone']);
        if ($phone === null) {
            throw ValidationException::withMessages(['phone' => 'That doesn\'t look like a phone number. Type it like 0241234567.']);
        }
        if (User::where('phone', $phone)->exists()) {
            throw ValidationException::withMessages(['phone' => PhoneNumber::display($phone).' can already sign in.']);
        }

        $code = self::newCode();
        $user = new User(['name' => trim($data['name']), 'phone' => $phone, 'role' => $data['role']]);
        $permissions = $data['permissions'] ?? self::defaultsFor($data['role']);
        DB::transaction(function () use ($request, $user, $code, $permissions, $data, $ministryIds) {
            $user->forceFill([
                'password' => $code,
                'must_set_password' => true,
                'permissions' => self::ordered($permissions, $data['role']),
                'created_by' => $request->user()->id,
            ])->save();
            self::leadMinistries($user, $ministryIds);
        });

        $user->load('ledMinistries');

        return response()->json(['worker' => self::payload($user), 'code' => $code], 201);
    }

    public function update(Request $request, User $worker): JsonResponse
    {
        Gate::authorize('manage');

        $data = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:120'],
            'role' => ['sometimes', 'required', Rule::in(array_keys(config('nachal.roles')))],
            'permissions' => ['sometimes', 'present', 'array'],
            'permissions.*' => ['string', Rule::in(User::allAbilities())],
            ...self::ministryRules(),
        ], self::ministryMessages());

        $role = $data['role'] ?? $worker->role;
        // Leaders need their ministries; anyone else leads none. When the role stays "leader",
        // leaving ministry_ids out keeps the ministries they already lead.
        $ministryIds = $role === 'leader' && ! array_key_exists('ministry_ids', $data) && $worker->isLeader()
            ? $worker->ledMinistryIds()
            : self::ledMinistriesFrom($data, $role);

        if (isset($data['role']) && $data['role'] !== $worker->role) {
            $this->guardAgainstLockout($request, $worker, 'change your own role');
        }

        $roleChanged = $role !== $worker->role;
        $worker->fill(collect($data)->only(['name', 'role'])->all());
        if (array_key_exists('permissions', $data)) {
            $worker->permissions = self::ordered($data['permissions'], $role);
        } elseif ($roleChanged) {
            // A new role has its own switches: start from that role's usual ones.
            $worker->permissions = self::defaultsFor($role);
        }
        DB::transaction(function () use ($worker, $ministryIds, $roleChanged) {
            $worker->save();
            self::leadMinistries($worker, $ministryIds);
            // An administrator marks everything already, so they stop being anyone's usher.
            if ($roleChanged && $worker->isAdmin()) {
                self::stopUshering($worker);
            } elseif (array_key_exists('name', $worker->getChanges())) {
                // Phones show the ushers by name.
                Service::whereHas('ushers', fn ($q) => $q->whereKey($worker->id))->update(['updated_at' => now()]);
            }
        });
        $worker->load('ledMinistries');

        return response()->json(['worker' => self::payload($worker)]);
    }

    /** A worker forgot their password: give them a new one-time code. */
    public function resetCode(Request $request, User $worker): JsonResponse
    {
        Gate::authorize('manage');

        if ($worker->is($request->user())) {
            throw ValidationException::withMessages(['worker' => 'Change your own password from your account page.']);
        }

        $code = self::newCode();
        $worker->forceFill(['password' => $code, 'must_set_password' => true, 'remember_token' => null])->save();
        self::signOutEverywhere($worker);

        return response()->json(['worker' => self::payload($worker), 'code' => $code]);
    }

    public function destroy(Request $request, User $worker): Response
    {
        Gate::authorize('manage');
        $this->guardAgainstLockout($request, $worker, 'remove yourself');

        self::signOutEverywhere($worker);
        DB::transaction(function () use ($worker) {
            self::stopUshering($worker);
            $worker->delete();
        });

        return response()->noContent();
    }

    /** Take someone off every service they usher at, so phones stop showing them there. */
    private static function stopUshering(User $worker): void
    {
        $ids = $worker->usherOf()->pluck('services.id');
        $worker->usherOf()->detach();
        Service::withTrashed()->whereIn('id', $ids)->update(['updated_at' => now()]);
    }

    /** No one can lock themselves out, and the church always keeps one administrator. */
    private function guardAgainstLockout(Request $request, User $worker, string $action): void
    {
        if ($worker->is($request->user())) {
            throw ValidationException::withMessages(['worker' => "You can't {$action}. Ask another administrator."]);
        }
        if ($worker->isAdmin() && User::where('role', 'admin')->count() <= 1) {
            throw ValidationException::withMessages(['worker' => 'The church needs at least one administrator.']);
        }
    }

    private static function signOutEverywhere(User $user): void
    {
        DB::table('sessions')->where('user_id', $user->id)->delete();
        $user->forceFill(['remember_token' => null])->saveQuietly();
    }

    private static function newCode(): string
    {
        return str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
    }

    /** Keeps the stored list tidy: the role's known permissions only, once each, in config order. */
    private static function ordered(array $permissions, string $role): array
    {
        return array_values(array_intersect(User::permissionKeysFor($role), $permissions));
    }

    /** The switches a new worker or leader starts with. */
    private static function defaultsFor(string $role): array
    {
        $options = $role === 'leader' ? config('nachal.leader_permissions') : config('nachal.permissions');

        return $role === 'admin' ? [] : array_keys(array_filter($options, fn ($p) => $p['default']));
    }

    private static function ministryRules(): array
    {
        return [
            'ministry_ids' => ['sometimes', 'array'],
            'ministry_ids.*' => ['integer', 'distinct', Rule::exists('ministries', 'id')->whereNull('deleted_at')],
        ];
    }

    private static function ministryMessages(): array
    {
        return ['ministry_ids.*.exists' => 'One of those ministries has been deleted. Choose again.'];
    }

    /** @return list<int> the ministries a leader will lead (none for other roles) */
    private static function ledMinistriesFrom(array $data, string $role): array
    {
        if ($role !== 'leader') {
            return [];
        }
        $ids = array_values(array_unique(array_map('intval', $data['ministry_ids'] ?? [])));
        if ($ids === []) {
            throw ValidationException::withMessages(['ministry_ids' => 'Choose the ministry they lead.']);
        }

        return $ids;
    }

    /** Makes them lead exactly these ministries, and tells phones the leaders changed. */
    private static function leadMinistries(User $user, array $ministryIds): void
    {
        $changes = $user->ledMinistries()->sync($ministryIds);
        $touched = [...$changes['attached'], ...$changes['detached']];
        if ($touched !== []) {
            Ministry::whereIn('id', $touched)->update(['updated_at' => now()]);
        }
        $user->forgetVisibleMembers();
    }

    /** The switches shown for each worker or leader, with what each one allows. */
    private static function permissionOptions(string $role): array
    {
        return collect($role === 'leader' ? config('nachal.leader_permissions') : config('nachal.permissions'))
            ->map(fn (array $p, string $key) => ['key' => $key, 'label' => $p['label'], 'hint' => $p['hint'], 'default' => (bool) $p['default']])
            ->values()
            ->all();
    }

    private static function payload(User $user): array
    {
        return [
            'id' => $user->id,
            'name' => $user->name,
            'phone' => $user->phone,
            'phone_display' => PhoneNumber::display($user->phone),
            'role' => $user->role,
            'role_label' => config("nachal.roles.{$user->role}", $user->role),
            'permissions' => $user->grantedPermissions(),
            'ministry_ids' => $user->ledMinistries->pluck('id')->map(fn ($id) => (int) $id)->sort()->values()->all(),
            'ministry_names' => $user->ledMinistries->sortBy('name')->pluck('name')->values()->all(),
            'has_signed_in' => ! $user->must_set_password,
            'added_at' => $user->created_at?->toIso8601String(),
            // Missing for the first administrator, and when whoever added them has since been removed.
            'added_by_name' => $user->createdBy?->name,
        ];
    }
}
