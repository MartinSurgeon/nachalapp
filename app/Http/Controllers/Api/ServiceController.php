<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Member;
use App\Models\Ministry;
use App\Models\Service;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Administrators set up the services and churches whose attendance is taken: their names, which
 * church a part belongs to, whether everyone is on the list, who is in each one (person by person
 * or a whole ministry), the ushers who mark it, and its days and times. Online only; phones get the result on their
 * next sync. Who is in a service travels with each member, so adding people bumps them.
 */
class ServiceController extends Controller
{
    public function store(Request $request): JsonResponse
    {
        Gate::authorize('manage');

        $data = $this->validated($request);
        $service = Service::create([
            'name' => trim($data['name']),
            'parent_id' => $data['parent_id'] ?? null,
            'open' => (bool) ($data['open'] ?? false),
            ...self::times($data),
        ]);
        $this->syncLinks($service, $data);
        $this->touchParent($service);

        return response()->json(['service' => $this->fresh($service)], 201);
    }

    public function update(Request $request, Service $service): JsonResponse
    {
        Gate::authorize('manage');

        $data = $this->validated($request, $service);
        $oldParent = $service->parent_id;
        DB::transaction(function () use ($service, $data) {
            $service->fill(array_filter([
                'name' => isset($data['name']) ? trim($data['name']) : null,
                'open' => array_key_exists('open', $data) ? (bool) $data['open'] : null,
            ], fn ($value) => $value !== null));
            $service->fill(self::times($data));
            if (array_key_exists('parent_id', $data)) {
                $service->parent_id = $data['parent_id'];
            }
            $service->updated_at = now();
            $service->save();
            $this->syncLinks($service, $data);
        });
        if ($oldParent && $oldParent !== $service->parent_id) {
            Service::whereKey($oldParent)->update(['updated_at' => now()]);
        }
        $this->touchParent($service);

        return response()->json(['service' => $this->fresh($service)]);
    }

    /** Put people in a service, or take them out. */
    public function people(Request $request, Service $service): JsonResponse
    {
        Gate::authorize('manage');

        $data = $request->validate([
            'add' => ['nullable', 'array', 'max:5000'],
            'add.*' => ['uuid'],
            'remove' => ['nullable', 'array', 'max:5000'],
            'remove.*' => ['uuid'],
        ]);
        if ($service->parts()->exists() && ! empty($data['add'])) {
            throw ValidationException::withMessages(['add' => "Put people in one of {$service->name}'s parts: each has its own list."]);
        }

        DB::transaction(function () use ($service, $data) {
            $add = Member::whereIn('id', $data['add'] ?? [])->pluck('id');
            $remove = collect($data['remove'] ?? []);
            if ($add->isNotEmpty()) {
                $service->members()->syncWithoutDetaching($add->all());
            }
            if ($remove->isNotEmpty()) {
                $service->members()->detach($remove->all());
            }
            // Who is in a service travels with each member, so their copies on phones change too.
            Member::withTrashed()->whereIn('id', $add->merge($remove))->update(['updated_at' => now()]);
            $service->touch();
        });

        return response()->json(['service' => $this->fresh($service)]);
    }

    public function destroy(Service $service): Response
    {
        Gate::authorize('manage');

        if ($service->parts()->exists()) {
            throw ValidationException::withMessages(['service' => "Delete {$service->name}'s parts first, or move them out of it."]);
        }

        DB::transaction(function () use ($service) {
            $memberIds = $service->members()->pluck('members.id');
            $service->members()->detach();
            $service->ministries()->detach();
            $service->ushers()->detach();
            Member::whereIn('id', $memberIds)->update(['updated_at' => now()]);
            $service->delete();
            // Its lists stay, with their marks: they still count in everyone's attendance.
        });
        $this->touchParent($service);

        return response()->noContent();
    }

    private function validated(Request $request, ?Service $service = null): array
    {
        $data = $request->validate([
            'name' => [
                $service ? 'sometimes' : 'required', 'string', 'max:80',
                Rule::unique('services', 'name')
                    ->whereNull('deleted_at')
                    ->where(fn ($q) => $request->filled('parent_id') ? $q->where('parent_id', $request->input('parent_id')) : $q->whereNull('parent_id'))
                    ->ignore($service?->id),
            ],
            'parent_id' => ['nullable', 'integer'],
            'open' => ['nullable', 'boolean'],
            'ministry_ids' => ['sometimes', 'array'],
            'ministry_ids.*' => ['integer'],
            'usher_ids' => ['sometimes', 'array'],
            'usher_ids.*' => ['integer'],
            // When it is held. No start time means no set time: it can be marked at any time.
            'days' => ['sometimes', 'nullable', 'array', 'max:7'],
            'days.*' => ['integer', 'between:0,6'],
            'starts_at' => ['nullable', 'date_format:H:i', 'required_with:ends_at'],
            'ends_at' => ['nullable', 'date_format:H:i', 'required_with:starts_at', 'different:starts_at'],
        ], [
            'name.required' => 'Enter a name, like First service or K church.',
            'name.unique' => 'There is already one with that name.',
            'starts_at.required_with' => 'Choose when it starts.',
            'starts_at.date_format' => 'Choose when it starts, like 7:00am.',
            'ends_at.required_with' => 'Choose when it ends.',
            'ends_at.date_format' => 'Choose when it ends, like 9:30am.',
            'ends_at.different' => 'It has to end at a different time from when it starts.',
            'days.*' => 'Choose days from Sunday to Saturday.',
        ]);

        // A part belongs to a church that is not itself a part, and a church with parts can't become one.
        if (! empty($data['parent_id'])) {
            $parent = Service::find($data['parent_id']);
            if (! $parent || $parent->parent_id || $parent->id === $service?->id) {
                throw ValidationException::withMessages(['parent_id' => 'Choose a church that is not itself a part of another.']);
            }
            if ($service?->parts()->exists()) {
                throw ValidationException::withMessages(['parent_id' => "{$service->name} has parts of its own, so it can't be a part of another church."]);
            }
            $hasOwnPeople = $parent->members()->exists() || $parent->ministries()->exists();
            if ($hasOwnPeople) {
                throw ValidationException::withMessages(['parent_id' => "{$parent->name} has people of its own. Take them out first, or put them in its parts."]);
            }
        }

        return $data;
    }

    /**
     * Its days and times, when they were sent. Taking the start time away takes them all away,
     * and days on their own mean nothing.
     */
    private static function times(array $data): array
    {
        if (! array_key_exists('starts_at', $data)) {
            return [];
        }
        if (blank($data['starts_at'])) {
            return ['days' => null, 'starts_at' => null, 'ends_at' => null];
        }
        $days = collect($data['days'] ?? [])->map(fn ($d) => (int) $d)->unique()->sort()->values();

        return [
            // Every day of the week is the same as any day.
            'days' => $days->isEmpty() || $days->count() === 7 ? null : $days->implode(','),
            'starts_at' => $data['starts_at'],
            'ends_at' => $data['ends_at'],
        ];
    }

    private function syncLinks(Service $service, array $data): void
    {
        if (array_key_exists('ministry_ids', $data)) {
            if ($service->parts()->exists() && $data['ministry_ids']) {
                throw ValidationException::withMessages(['ministry_ids' => "Put ministries in one of {$service->name}'s parts: each has its own list."]);
            }
            $service->ministries()->sync(Ministry::whereIn('id', $data['ministry_ids'])->pluck('id')->all());
        }
        if (array_key_exists('usher_ids', $data)) {
            // Administrators mark everything already, so only workers and ministry leaders are ushers.
            $service->ushers()->sync(User::whereIn('id', $data['usher_ids'])->where('role', '!=', 'admin')->pluck('id')->all());
        }
    }

    /** A church shows its parts, so it changes when one does. */
    private function touchParent(Service $service): void
    {
        if ($service->parent_id) {
            Service::whereKey($service->parent_id)->update(['updated_at' => now()]);
        }
    }

    private function fresh(Service $service): array
    {
        return $service->fresh(['ministries', 'ushers'])->toSyncArray();
    }
}
