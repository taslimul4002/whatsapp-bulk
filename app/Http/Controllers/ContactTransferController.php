<?php

namespace App\Http\Controllers;

use App\Models\Contact;
use App\Support\ContactOptOutService;
use App\Support\ContactSpreadsheet;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ContactTransferController extends Controller
{
    public function import(Request $request, ContactSpreadsheet $spreadsheet, ContactOptOutService $optOuts): RedirectResponse
    {
        $request->validate(['file' => ['required', 'file', 'max:2048']]);
        $rows = $spreadsheet->read($request->file('file'));
        DB::transaction(function () use ($rows, $request, $optOuts): void {
            foreach ($rows as $row) {
                $existing = Contact::query()->where('phone', $row['phone'])->first();
                if ($existing) {
                    $existing->update(['name' => $row['name'], 'email' => $row['email']]);
                } else {
                    if ($row['opted_in']) {
                        $optOuts->recordConsent($row['phone'], $request->user()->isAdmin(), 'file');
                    }
                    Contact::query()->create($row);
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
