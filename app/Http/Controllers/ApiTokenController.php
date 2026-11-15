<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class ApiTokenController extends Controller
{
    public function index(Request $request): Response
    {
        return Inertia::render('ApiTokens', [
            'tokens' => $request->user()->tokens()->orderByDesc('id')->get(['id', 'name', 'last_used_at', 'created_at']),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate(['name' => ['required', 'string', 'max:100']]);
        $token = $request->user()->createToken($data['name'], ['broadcast-reports:read']);

        return response()->json(['token' => $token->plainTextToken], 201)->header('Cache-Control', 'no-store');
    }

    public function destroy(Request $request, int $token): RedirectResponse
    {
        $request->user()->tokens()->whereKey($token)->firstOrFail()->delete();

        return back();
    }
}
