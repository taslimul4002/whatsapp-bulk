<?php

namespace App\Http\Controllers;

use App\Http\Requests\SaveTranslationRequest;
use App\Models\Translation;
use App\Support\Locales;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class TranslationController extends Controller
{
    public function index(Request $request): Response
    {
        $search = $request->query('search');
        $search = is_string($search) ? trim($search) : '';
        $searchPattern = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $search).'%';

        $translations = DB::table('translations')
            ->select('key')
            ->selectRaw('MIN(id) as first_id')
            ->selectRaw('MAX(CASE WHEN locale = ? THEN value END) as en', [Locales::English])
            ->selectRaw('MAX(CASE WHEN locale = ? THEN value END) as ar', [Locales::Arabic])
            ->when($search !== '', fn ($query) => $query->whereIn('key', function ($query) use ($searchPattern): void {
                $query->select('key')->from('translations')
                    ->whereIn('locale', Locales::Supported)
                    ->whereRaw("value like ? escape '!'", [$searchPattern]);
            }))
            ->groupBy('key')
            ->orderByDesc('first_id')
            ->paginate(10)
            ->withQueryString();

        return Inertia::render('Translations', [
            'translationEntries' => $translations,
            'filters' => ['search' => $search],
        ]);
    }

    public function store(SaveTranslationRequest $request): RedirectResponse
    {
        $data = $request->validated();

        if (Translation::query()->where('key', $data['key'])->exists()) {
            throw ValidationException::withMessages([
                'key' => 'A translation with this key already exists.',
            ]);
        }

        $this->saveTranslations($data['key'], [
            Locales::English => $data[Locales::English],
            Locales::Arabic => $data[Locales::Arabic],
        ]);

        return redirect()->route('translations.index')->with('success', 'flash.translations_created');
    }

    public function update(SaveTranslationRequest $request, string $key): RedirectResponse
    {
        abort_unless(Translation::query()->where('key', $key)->exists(), 404);

        $data = $request->validated();
        $this->saveTranslations($key, [
            Locales::English => $data[Locales::English],
            Locales::Arabic => $data[Locales::Arabic],
        ]);

        return back()->with('success', 'flash.translations_updated');
    }

    public function export(Request $request): StreamedResponse
    {
        $locale = $request->query('locale', app()->getLocale());
        abort_unless(is_string($locale) && in_array($locale, Locales::Supported, true), 404);

        $translations = Translation::query()
            ->where('locale', $locale)
            ->orderBy('key')
            ->pluck('value', 'key')
            ->all();

        return response()->streamDownload(
            static function () use ($translations): void {
                echo json_encode(
                    $translations,
                    JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR,
                );
            },
            "translations-{$locale}.json",
            ['Content-Type' => 'application/json; charset=utf-8'],
        );
    }

    /**
     * @param  array{en: string, ar: string}  $values
     */
    private function saveTranslations(string $key, array $values): void
    {
        DB::transaction(function () use ($key, $values): void {
            foreach (Locales::Supported as $locale) {
                Translation::query()->updateOrCreate(
                    ['locale' => $locale, 'key' => $key],
                    ['value' => $values[$locale]],
                );
            }
        });
    }
}
