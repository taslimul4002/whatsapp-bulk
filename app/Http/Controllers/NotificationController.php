<?php

namespace App\Http\Controllers;

use App\Notifications\InboxAlert;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class NotificationController extends Controller
{
    public function index(Request $request): Response
    {
        return Inertia::render('Notifications', [
            'notifications' => $request->user()->notifications()->where('type', InboxAlert::class)
                ->orderByDesc('created_at')->orderByDesc('id')
                ->paginate(20, ['id', 'data', 'read_at', 'created_at'])->withQueryString(),
        ]);
    }

    public function read(Request $request, string $notification): RedirectResponse
    {
        $request->user()->notifications()->where('type', InboxAlert::class)
            ->whereKey($notification)->firstOrFail()->markAsRead();

        return back();
    }

    public function readAll(Request $request): RedirectResponse
    {
        $request->user()->unreadNotifications()->where('type', InboxAlert::class)->update(['read_at' => now()]);

        return back();
    }
}
