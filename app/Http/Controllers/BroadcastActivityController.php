<?php

namespace App\Http\Controllers;

use App\Notifications\BroadcastAlert;
use App\Support\Permissions;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

class BroadcastActivityController extends Controller
{
    public function index(Request $request): Response
    {
        $user = $request->user();
        $activities = DB::table('broadcast_activities')
            ->join('broadcasts', 'broadcasts.id', '=', 'broadcast_activities.broadcast_id')
            ->leftJoin('users', 'users.id', '=', 'broadcast_activities.actor_id');
        if (! $user->isAdmin()) {
            $activities->whereIn('broadcasts.workspace_id', $user->workspaces()->select('workspaces.id'));
        }

        return Inertia::render('BroadcastActivity', [
            'notifications' => $user->notifications()->where('type', BroadcastAlert::class)->orderByDesc('created_at')
                ->paginate(20, ['id', 'data', 'read_at', 'created_at'], 'notifications')->withQueryString(),
            'activities' => $activities->orderByDesc('broadcast_activities.id')
                ->paginate(50, ['broadcast_activities.*', 'broadcasts.name as broadcast_name', 'broadcasts.workspace_id', 'users.name as actor_name'], 'activities')
                ->withQueryString(),
            'canViewBroadcasts' => $user->hasPermission(Permissions::Broadcasts),
        ]);
    }

    public function read(Request $request, string $notification): RedirectResponse
    {
        $request->user()->notifications()->where('type', BroadcastAlert::class)->whereKey($notification)->firstOrFail()->markAsRead();

        return back();
    }
}
