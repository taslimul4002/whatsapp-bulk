<?php

namespace App\Http\Controllers;

use App\Models\Contact;
use App\Models\ContactTag;
use App\Support\ContactOptOutService;
use App\Support\ContactSpreadsheet;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ContactTransferController extends Controller
{
    public function import(Request $request, ContactSpreadsheet $spreadsheet, ContactOptOutService $optOuts): RedirectResponse
    {
        $request->validate(['file' => ['required', 'file', 'max:2048']]);
        $rows = $spreadsheet->read($request->file('file'));
        DB::transaction(function () use ($rows, $request, $optOuts): void {
            foreach ($rows as $row) {
                $tagIds = [];
                if (array_key_exists('tags', $row)) {
                    $tagNames = array_values(array_unique($row['tags']));
                    $tags = ContactTag::query()->whereIn('name', $tagNames)->get(['id', 'name']);
                    if ($tags->count() !== count($tagNames)) {
                        throw ValidationException::withMessages(['file' => 'contacts.unknown_tags']);
                    }
                    $tagIds = $tags->modelKeys();
                }

                $existing = Contact::query()->where('phone', $row['phone'])->first();
                if ($existing) {
                    $existing->update(array_intersect_key($row, array_flip(['name', 'email', 'company'])));
                    if (array_key_exists('tags', $row)) {
                        $existing->tags()->sync($tagIds);
                    }
                } else {
                    $data = [
                        'name' => $row['name'],
                        'phone' => $row['phone'],
                        'email' => $row['email'] ?? null,
                        'company' => $row['company'] ?? null,
                        'opted_in' => $row['opted_in'] ?? false,
                    ];
                    if ($data['opted_in']) {
                        $optOuts->recordConsent($row['phone'], $request->user()->isAdmin(), 'file');
                    }
                    $contact = Contact::query()->create($data);
                    if (array_key_exists('tags', $row)) {
                        $contact->tags()->sync($tagIds);
                    }
                }
            }
        });

        return back()->with('success', 'flash.contacts_imported');
    }

    public function export(string $format, ContactSpreadsheet $spreadsheet): StreamedResponse
    {
        abort_unless(in_array($format, ['csv', 'xlsx'], true), 404);

        return response()->streamDownload(
            fn () => $spreadsheet->write(Contact::query()->orderBy('id')->cursor(), $format),
            "contacts.{$format}",
            ['Content-Type' => $format === 'csv' ? 'text/csv; charset=utf-8' : 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'],
        );
    }
}
