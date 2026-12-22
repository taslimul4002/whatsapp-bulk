<?php

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class InboxPreferenceController extends Controller
{
    public function edit(Request $request): Response
    {
        $preference = $request->user()->inboxPreference;

        return Inertia::render('InboxPreferences', [
            'preferences' => [
                'default_status' => $preference?->default_status ?? 'all',
                'default_assignee' => $preference?->default_assignee ?? 'all',
                'unread_only' => $preference?->unread_only ?? false,
            ],
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'default_status' => ['required', Rule::in(['all', 'open', 'pending', 'closed'])],
            'default_assignee' => ['required', Rule::in(['all', 'mine', 'unassigned'])],
            'unread_only' => ['required', 'boolean'],
        ]);

        /** @var User $user */
        $user = $request->user();
        $user->inboxPreference()->updateOrCreate([], $data);

        return back()->with('success', 'flash.inbox_preferences_saved');
    }
}
