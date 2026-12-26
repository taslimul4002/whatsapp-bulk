<?php

namespace App\Http\Controllers;

use App\Http\Requests\SaveUserRequest;
use App\Models\User;
use App\Support\Permissions;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

class UserController extends Controller
{
    public function index(): Response
    {
        abort_unless(request()->user()->isAdmin(), 403);

        return Inertia::render('Users', [
            'users' => User::query()->with('permissions:id,user_id,permission')->orderByDesc('id')->get(['id', 'name', 'email', 'type', 'is_active', 'is_super_admin']),
            'availablePermissions' => Permissions::All,
        ]);
    }

    public function store(SaveUserRequest $request): RedirectResponse
    {
        $data = $request->validated();
        DB::transaction(function () use ($data): void {
            $user = new User(array_intersect_key($data, array_flip(['name', 'email', 'password'])));
            $user->type = $data['type'];
            $user->save();
            $this->syncAccess($user, $data);
        });

        return back()->with('success', 'flash.user_created');
    }

    public function update(SaveUserRequest $request, User $user): RedirectResponse
    {
        $data = $request->validated();
        DB::transaction(function () use ($user, $data): void {
            $revokeTokens = $user->isAdmin() && $data['type'] !== 'admin';
            $deactivating = $user->is_active && isset($data['is_active']) && ! $data['is_active'];
            $user->fill(array_intersect_key($data, array_flip(['name', 'email'])));
            if ($user->isDirty('email')) {
                $user->email_verified_at = null;
            }
            if (! empty($data['password'])) {
                $user->password = $data['password'];
            }
            $user->type = $data['type'];
            if (array_key_exists('is_active', $data)) {
                $user->is_active = $data['is_active'];
            }
            if ($deactivating) {
                $user->session_version++;
                $user->setRememberToken(null);
            }
            $user->save();
            if ($revokeTokens || $deactivating) {
                $user->tokens()->delete();
            }
            if ($deactivating) {
                $this->destroyDatabaseSessions($user);
            }
            $this->syncAccess($user, $data);
        });

        return back()->with('success', 'flash.user_updated');
    }

    public function destroy(Request $request, User $user): RedirectResponse
    {
        abort_unless($request->user()->isAdmin() && ! $request->user()->is($user) && ! $user->is_super_admin, 403);

        DB::transaction(function () use ($user): void {
            $user->setRememberToken(null);
            $user->save();
            $user->tokens()->delete();
            $this->destroyDatabaseSessions($user);
            $user->delete();
        });

        return back()->with('success', 'flash.user_deleted');
    }

    private function destroyDatabaseSessions(User $user): void
    {
        if (config('session.driver') === 'database') {
            DB::connection(config('session.connection'))
                ->table(config('session.table'))
                ->where('user_id', $user->getKey())
                ->delete();
        }
    }

    private function syncAccess(User $user, array $data): void
    {
        $user->permissions()->delete();
        $user->permissions()->createMany(array_map(fn (string $permission) => ['permission' => $permission], $data['permissions']));
    }
}
