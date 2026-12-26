<?php

namespace App\Http\Middleware;

use App\Models\Translation;
use App\Support\Permissions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    public function share(Request $request): array
    {
        $user = $request->user();
        $settings = DB::table('system_settings')->where('id', 1)->first();
        $imageUrl = fn (?string $path): ?string => $path ? route('branding.image', ['file' => basename($path)], false) : null;

        return [
            ...parent::share($request),
            'branding' => [
                'name' => $settings?->name ?? 'Namaa',
                'login_logo_light' => $imageUrl($settings?->login_logo_light),
                'login_logo_dark' => $imageUrl($settings?->login_logo_dark),
                'system_logo_light' => $imageUrl($settings?->system_logo_light),
                'system_logo_dark' => $imageUrl($settings?->system_logo_dark),
                'favicon' => $imageUrl($settings?->favicon),
            ],
            'auth' => [
                'user' => $user?->only('id', 'name', 'email', 'type'),
                'permissions' => $user?->isAdmin() ? Permissions::All : ($user?->permissions()->orderBy('permission')->pluck('permission')->all() ?? []),
            ],
            'locale' => app()->getLocale(),
            'currency' => [
                'selected' => $user?->currency_code ?? 'SAR',
                'available' => $user ? DB::table('currencies')->orderBy('code')->pluck('code')->all() : [],
            ],
            'translations' => fn () => Translation::query()
                ->where('locale', app()->getLocale())
                ->orderBy('key')
                ->pluck('value', 'key')
                ->all(),
            'flash' => [
                'success' => fn () => $request->session()->get('success'),
                'error' => fn () => $request->session()->get('error'),
                'warning' => fn () => $request->session()->get('warning'),
                'info' => fn () => $request->session()->get('info'),
            ],
        ];
    }
}
