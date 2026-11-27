<?php

namespace App\Http\Controllers;

use App\Http\Requests\SaveContactRequest;
use App\Models\Workspace;
use App\Support\ContactOptOutService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class ContactController extends Controller
{
    public function index(Request $request): Response
    {
        $workspaces = $request->user()->isAdmin() ? Workspace::query() : $request->user()->workspaces();

        return Inertia::render('Contacts', [
            'workspaces' => $workspaces->orderBy('name')->get(['workspaces.id', 'workspaces.name']),
            'workspace' => null, 'contacts' => null, 'groups' => [], 'tags' => [], 'fields' => [], 'filters' => ['search' => '', 'tag' => ''],
        ]);
    }

    public function show(Workspace $workspace, Request $request): Response
    {
        $workspaces = $request->user()->isAdmin() ? Workspace::query() : $request->user()->workspaces();
        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'tag' => ['nullable', 'integer', Rule::exists('contact_tags', 'id')->where('workspace_id', $workspace->id)],
        ]);
        $search = trim($filters['search'] ?? '');
        $tag = $filters['tag'] ?? null;
        $contacts = $workspace->contacts()->with(['groups:id,name', 'tags:id,name']);
        if ($search !== '') {
            $pattern = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $search).'%';
            $contacts->where(fn ($query) => $query->whereRaw("name LIKE ? ESCAPE '!'", [$pattern])
                ->orWhereRaw("phone LIKE ? ESCAPE '!'", [$pattern])->orWhereRaw("email LIKE ? ESCAPE '!'", [$pattern])
                ->orWhereRaw("company LIKE ? ESCAPE '!'", [$pattern]));
        }
        if ($tag) {
            $contacts->whereHas('tags', fn ($query) => $query->where('contact_tags.id', $tag));
        }

        return Inertia::render('Contacts', [
            'workspaces' => $workspaces->orderBy('name')->get(['workspaces.id', 'workspaces.name']),
            'workspace' => $workspace->only('id', 'name'),
            'contacts' => $contacts->orderBy('name')->orderBy('id')->paginate(25)->withQueryString(),
            'groups' => $workspace->contactGroups()->orderBy('name')->get(['id', 'name']),
            'tags' => $workspace->contactTags()->orderBy('name')->get(['id', 'name']),
            'fields' => DB::table('contact_custom_fields')->where('workspace_id', $workspace->id)->orderBy('name')->get(['id', 'name']),
            'filters' => ['search' => $search, 'tag' => $tag ? (string) $tag : ''],
        ]);
    }

    public function store(SaveContactRequest $request, Workspace $workspace, ContactOptOutService $optOuts): RedirectResponse
    {
        $data = $request->validated();
        DB::transaction(function () use ($workspace, $data, $request, $optOuts): void {
            if ($data['opted_in']) {
                $optOuts->recordConsent($data['phone'], $request->user()->isAdmin());
            }
            $contact = $workspace->contacts()->create($data);
            $contact->groups()->sync($data['groups']);
            $contact->tags()->sync($data['tags']);
        });

        return back()->with('success', 'flash.contact_saved');
    }

    public function update(SaveContactRequest $request, Workspace $workspace, int $contact, ContactOptOutService $optOuts): RedirectResponse
    {
        $record = $workspace->contacts()->findOrFail($contact);
        $data = $request->validated();
        DB::transaction(function () use ($record, $data, $request, $optOuts): void {
            if ($data['opted_in']) {
                $optOuts->recordConsent($data['phone'], $request->user()->isAdmin());
            }
            $record->update($data);
            $record->groups()->sync($data['groups']);
            $record->tags()->sync($data['tags']);
        });

        return back()->with('success', 'flash.contact_saved');
    }

    public function destroy(Workspace $workspace, int $contact): RedirectResponse
    {
        $workspace->contacts()->findOrFail($contact)->delete();

        return back()->with('success', 'flash.contact_deleted');
    }

    public function bulkDestroy(Request $request, Workspace $workspace): RedirectResponse
    {
        $data = $request->validate([
            'contacts' => ['required', 'array', 'min:1', 'max:25'],
            'contacts.*' => ['required', 'integer', 'distinct', Rule::exists('contacts', 'id')->where('workspace_id', $workspace->id)],
        ]);
        DB::transaction(function () use ($workspace, $data): void {
            $contacts = $workspace->contacts()->whereIn('id', $data['contacts'])->lockForUpdate()->get();
            abort_unless($contacts->count() === count($data['contacts']), 404);
            foreach ($contacts as $contact) {
                $contact->delete();
            }
        });

        return back()->with('success', 'flash.contact_deleted');
    }
}
