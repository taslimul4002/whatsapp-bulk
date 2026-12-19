<?php

namespace App\Http\Controllers;

use App\Models\ContactGroup;
use App\Models\ContactTag;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class ContactClassificationController extends Controller
{
    public function store(Request $request, string $kind): RedirectResponse
    {
        $query = $this->query($kind);
        $data = $request->validate(['name' => ['required', 'string', 'max:255', Rule::unique($query->getModel()->getTable(), 'name')]]);
        $query->create($data);

        return back()->with('success', 'flash.classification_saved');
    }

    public function update(Request $request, string $kind, int $classification): RedirectResponse
    {
        $query = $this->query($kind);
        $record = $query->findOrFail($classification);
        $data = $request->validate(['name' => ['required', 'string', 'max:255', Rule::unique($query->getModel()->getTable(), 'name')->ignore($record->id)]]);
        $record->update($data);

        return back()->with('success', 'flash.classification_saved');
    }

    public function destroy(string $kind, int $classification): RedirectResponse
    {
        $this->query($kind)->findOrFail($classification)->delete();

        return back()->with('success', 'flash.classification_deleted');
    }

    private function query(string $kind): Builder
    {
        return match ($kind) {
            'groups' => ContactGroup::query(),
            'tags' => ContactTag::query(),
            default => abort(404),
        };
    }
}
