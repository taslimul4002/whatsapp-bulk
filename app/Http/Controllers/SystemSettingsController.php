<?php

namespace App\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;

class SystemSettingsController extends Controller
{
    private const Images = ['login_logo_light', 'login_logo_dark', 'system_logo_light', 'system_logo_dark', 'favicon'];

    public function update(Request $request): RedirectResponse
    {
        $rules = ['name' => ['required', 'string', 'max:120']];
        foreach (self::Images as $image) {
            $rules[$image] = ['nullable', 'image', 'mimes:png,jpg,jpeg,gif,webp', 'max:2048'];
            $rules["remove_$image"] = ['nullable', 'boolean'];
        }
        $data = $request->validate($rules);
        $current = DB::table('system_settings')->where('id', 1)->first();
        $values = ['name' => $data['name'], 'updated_at' => now()];
        $oldFiles = [];

        foreach (self::Images as $image) {
            if ($request->hasFile($image)) {
                $path = $request->file($image)->store('branding', 'local');
                if ($path === false) {
                    throw new RuntimeException('Unable to store the branding image.');
                }
                $values[$image] = $path;
            } elseif ($request->boolean("remove_$image")) {
                $values[$image] = null;
            } else {
                continue;
            }

            if ($current?->$image) {
                $oldFiles[] = $current->$image;
            }
        }

        DB::table('system_settings')->updateOrInsert(['id' => 1], $values);
        if ($oldFiles !== [] && ! Storage::disk('local')->delete($oldFiles)) {
            report(new RuntimeException('Unable to delete replaced branding images.'));
        }

        return back()->with('success', 'flash.system_saved');
    }

    public function image(string $file): StreamedResponse
    {
        $path = 'branding/'.$file;
        abort_unless(Storage::disk('local')->exists($path), 404);

        return Storage::disk('local')->response($path, headers: ['X-Content-Type-Options' => 'nosniff']);
    }
}
