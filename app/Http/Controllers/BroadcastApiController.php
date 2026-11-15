<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\PersonalAccessToken;

class BroadcastApiController extends Controller
{
    private function authorizeToken(Request $request): void
    {
        abort_unless($request->user()->isAdmin()
            && $request->user()->currentAccessToken() instanceof PersonalAccessToken
            && $request->user()->tokenCan('broadcast-reports:read'), 403);
    }

    public function index(Request $request): JsonResponse
    {
        $this->authorizeToken($request);

        return response()->json(DB::table('broadcasts')->orderByDesc('id')
            ->paginate(50, ['id', 'workspace_id', 'name', 'template_name', 'template_language', 'scheduled_at', 'created_at']))
            ->header('Cache-Control', 'no-store');
    }

    public function show(Request $request, int $broadcast): JsonResponse
    {
        $this->authorizeToken($request);
        $record = DB::table('broadcasts')->where('id', $broadcast)
            ->first(['id', 'workspace_id', 'name', 'template_name', 'template_language', 'scheduled_at', 'created_at']);
        abort_unless($record, 404);

        return response()->json([
            'broadcast' => $record,
            'counts' => DB::table('broadcast_recipients')->where('broadcast_id', $broadcast)
                ->select('status')->selectRaw('count(*) as total')->groupBy('status')->get(),
            'recipients' => DB::table('broadcast_recipients')->where('broadcast_id', $broadcast)->orderBy('id')
                ->paginate(50, ['id', 'phone', 'status', 'attempts', 'error', 'message_id', 'updated_at']),
        ])->header('Cache-Control', 'no-store');
    }
}
