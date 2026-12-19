<?php

namespace App\Http\Controllers;

use App\Http\Requests\SaveContactRequest;
use App\Models\Contact;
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
        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'tag' => ['nullable', 'integer', Rule::exists('contact_tags', 'id')],
        ]);
        $search = trim($filters['search'] ?? '');
        $tag = $filters['tag'] ?? null;
        $contacts = Contact::query()->with(['groups:id,name', 'tags:id,name']);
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
            'contacts' => $contacts->orderBy('name')->orderBy('id')->paginate(25)->withQueryString(),
            'groups' => DB::table('contact_groups')->orderBy('name')->get(['id', 'name']),
            'tags' => DB::table('contact_tags')->orderBy('name')->get(['id', 'name']),
            'fields' => DB::table('contact_custom_fields')->orderBy('name')->get(['id', 'name']),
            'filters' => ['search' => $search, 'tag' => $tag ? (string) $tag : ''],
        ]);
    }

    public function store(SaveContactRequest $request, ContactOptOutService $optOuts): RedirectResponse
    {
        $data = $request->validated();
        DB::transaction(function () use ($data, $request, $optOuts): void {
            if ($data['opted_in']) {
                $optOuts->recordConsent($data['phone'], $request->user()->isAdmin());
            }
            $contact = Contact::query()->create($data);
            $contact->groups()->sync($data['groups']);
            $contact->tags()->sync($data['tags']);
        });

        return back()->with('success', 'flash.contact_saved');
    }

    public function update(SaveContactRequest $request, int $contact, ContactOptOutService $optOuts): RedirectResponse
    {
        $record = Contact::query()->findOrFail($contact);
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

    public function destroy(int $contact): RedirectResponse
    {
        Contact::query()->findOrFail($contact)->delete();

        return back()->with('success', 'flash.contact_deleted');
    }

    public function bulkDestroy(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'contacts' => ['required', 'array', 'min:1', 'max:25'],
            'contacts.*' => ['required', 'integer', 'distinct', Rule::exists('contacts', 'id')],
        ]);
        DB::transaction(function () use ($data): void {
            $contacts = Contact::query()->whereIn('id', $data['contacts'])->lockForUpdate()->get();
            abort_unless($contacts->count() === count($data['contacts']), 404);
            foreach ($contacts as $contact) {
                $contact->delete();
            }
        });

        return back()->with('success', 'flash.contact_deleted');
    }
}
