<?php

namespace App\Http\Controllers;

use App\Models\Contact;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class ContactProfileController extends Controller
{
    public function show(int $contact): Response
    {
        $record = Contact::query()->with(['groups:id,name', 'tags:id,name'])->findOrFail($contact);

        return Inertia::render('ContactProfile', [
            'contact' => $record,
            'fields' => DB::table('contact_custom_fields')
                ->leftJoin('contact_custom_values', fn ($join) => $join
                    ->on('contact_custom_values.field_id', '=', 'contact_custom_fields.id')
                    ->where('contact_custom_values.contact_id', '=', $record->id))
                ->orderBy('contact_custom_fields.name')
                ->get(['contact_custom_fields.id', 'contact_custom_fields.name', 'contact_custom_values.value']),
            'notes' => DB::table('contact_notes')->leftJoin('users', 'users.id', '=', 'contact_notes.user_id')
                ->where('contact_notes.contact_id', $record->id)->orderByDesc('contact_notes.id')
                ->paginate(25, ['contact_notes.id', 'contact_notes.body', 'contact_notes.created_at', 'users.name as author']),
        ]);
    }

    public function storeField(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:100', Rule::unique('contact_custom_fields', 'name')],
        ]);
        DB::table('contact_custom_fields')->insert(['name' => $data['name'], 'created_at' => now(), 'updated_at' => now()]);

        return back()->with('success', 'flash.contact_saved');
    }

    public function updateField(Request $request, int $field): RedirectResponse
    {
        $record = DB::table('contact_custom_fields')->where('id', $field)->first();
        abort_unless($record, 404);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:100', Rule::unique('contact_custom_fields', 'name')->ignore($field)],
        ]);
        DB::table('contact_custom_fields')->where('id', $field)->update(['name' => $data['name'], 'updated_at' => now()]);

        return back()->with('success', 'flash.contact_saved');
    }

    public function destroyField(int $field): RedirectResponse
    {
        $deleted = DB::table('contact_custom_fields')->where('id', $field)->delete();
        abort_unless($deleted, 404);

        return back()->with('success', 'flash.contact_deleted');
    }

    public function saveValue(Request $request, int $contact, int $field): RedirectResponse
    {
        $record = Contact::query()->findOrFail($contact);
        abort_unless(DB::table('contact_custom_fields')->where('id', $field)->exists(), 404);
        $data = $request->validate(['value' => ['nullable', 'string', 'max:4000']]);
        if (($data['value'] ?? null) === null || $data['value'] === '') {
            DB::table('contact_custom_values')->where('contact_id', $record->id)->where('field_id', $field)->delete();
        } else {
            DB::table('contact_custom_values')->updateOrInsert(['contact_id' => $record->id, 'field_id' => $field], ['value' => $data['value']]);
        }

        return back()->with('success', 'flash.contact_saved');
    }

    public function storeNote(Request $request, int $contact): RedirectResponse
    {
        $record = Contact::query()->findOrFail($contact);
        $data = $request->validate(['body' => ['required', 'string', 'max:4000']]);
        DB::table('contact_notes')->insert([
            'contact_id' => $record->id, 'user_id' => $request->user()->id,
            'body' => $data['body'], 'created_at' => now(), 'updated_at' => now(),
        ]);

        return back()->with('success', 'flash.contact_saved');
    }

    public function destroyNote(int $contact, int $note): RedirectResponse
    {
        $record = Contact::query()->findOrFail($contact);
        $deleted = DB::table('contact_notes')->where('contact_id', $record->id)->where('id', $note)->delete();
        abort_unless($deleted, 404);

        return back()->with('success', 'flash.contact_deleted');
    }
}
