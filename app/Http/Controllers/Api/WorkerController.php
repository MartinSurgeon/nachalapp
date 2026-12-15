<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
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

        $workers = User::orderBy('name')->get()->map(fn (User $user) => self::payload($user));

        return response()->json(['workers' => $workers, 'permissions' => self::permissionOptions()]);
    }

    public function store(Request $request): JsonResponse
    {
        Gate::authorize('manage');

        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'phone' => ['required', 'string', 'max:30'],
            'role' => ['required', Rule::in(array_keys(config('nachal.roles')))],
            'permissions' => ['sometimes', 'array'],
            'permissions.*' => ['string', Rule::in(array_keys(config('nachal.permissions')))],
        ], [
            'name.required' => 'Enter their name.',
            'phone.required' => 'Enter their phone number.',
        ]);

        $phone = PhoneNumber::normalize($data['phone']);
        if ($phone === null) {
            throw ValidationException::withMessages(['phone' => 'That doesn\'t look like a phone number. Type it like 0241234567.']);
        }
        if (User::where('phone', $phone)->exists()) {
            throw ValidationException::withMessages(['phone' => PhoneNumber::display($phone).' can already sign in.']);
        }

        $code = self::newCode();
        $user = new User(['name' => trim($data['name']), 'phone' => $phone, 'role' => $data['role']]);
        $permissions = $data['permissions'] ?? array_keys(array_filter(config('nachal.permissions'), fn ($p) => $p['default']));
        $user->forceFill(['password' => $code, 'must_set_password' => true, 'permissions' => self::ordered($permissions)])->save();

        return response()->json(['worker' => self::payload($user), 'code' => $code], 201);
    }

    public function update(Request $request, User $worker): JsonResponse
    {
        Gate::authorize('manage');

        $data = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:120'],
            'role' => ['sometimes', 'required', Rule::in(array_keys(config('nachal.roles')))],
            'permissions' => ['sometimes', 'present', 'array'],
            'permissions.*' => ['string', Rule::in(array_keys(config('nachal.permissions')))],
        ]);

        if (isset($data['role']) && $data['role'] !== $worker->role) {
            $this->guardAgainstLockout($request, $worker, 'change your own role');
        }

        $worker->fill(collect($data)->only(['name', 'role'])->all());
        if (array_key_exists('permissions', $data)) {
            $worker->permissions = self::ordered($data['permissions']);
        }
        $worker->save();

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
        $worker->delete();

        return response()->noContent();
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

    /** Keeps the stored list tidy: known permissions only, once each, in config order. */
    private static function ordered(array $permissions): array
    {
        return array_values(array_intersect(array_keys(config('nachal.permissions')), $permissions));
    }

    /** The switches shown for each worker, with what each one allows. */
    private static function permissionOptions(): array
    {
        return collect(config('nachal.permissions'))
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
            'has_signed_in' => ! $user->must_set_password,
            'added_at' => $user->created_at?->toIso8601String(),
        ];
    }
}
