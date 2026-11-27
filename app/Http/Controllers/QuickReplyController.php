<?php

namespace App\Http\Controllers;

use App\Models\QuickReply;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class QuickReplyController extends Controller
{
    public function index(): Response
    {
        return Inertia::render('QuickReplies', [
            'quickReplies' => QuickReply::query()->orderBy('title')->orderBy('id')->get(['id', 'title', 'body']),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        QuickReply::create($this->validatedData($request));

        return back()->with('success', 'flash.quick_reply_saved');
    }

    public function update(Request $request, QuickReply $quickReply): RedirectResponse
    {
        $quickReply->update($this->validatedData($request, $quickReply));

        return back()->with('success', 'flash.quick_reply_saved');
    }

    public function destroy(QuickReply $quickReply): RedirectResponse
    {
        $quickReply->delete();

        return back()->with('success', 'flash.quick_reply_deleted');
    }

    /**
     * @return array{title: string, body: string}
     */
    private function validatedData(Request $request, ?QuickReply $quickReply = null): array
    {
        $titleRule = Rule::unique('quick_replies', 'title');
        if ($quickReply !== null) {
            $titleRule->ignore($quickReply);
        }

        return $request->validate([
            'title' => ['required', 'string', 'max:100', $titleRule],
            'body' => ['required', 'string', 'max:4096'],
        ]);
    }
}
