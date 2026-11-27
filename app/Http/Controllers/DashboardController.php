<?php

namespace App\Http\Controllers;

use App\Support\Permissions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class DashboardController extends Controller
{
    public function index(Request $request): Response
    {
        $validated = $request->validate(['days' => ['sometimes', 'integer', Rule::in([7, 30, 90])]]);
        $days = (int) ($validated['days'] ?? 7);
        $workspaces = [];
        if ($request->user()->isAdmin()) {
            $workspaces = DB::table('workspaces')
                ->leftJoin('broadcasts', 'broadcasts.workspace_id', '=', 'workspaces.id')
                ->select('workspaces.id', 'workspaces.name')
                ->selectRaw('count(broadcasts.id) as broadcasts')
                ->groupBy('workspaces.id', 'workspaces.name')
                ->orderBy('workspaces.name')->get();
        }

        return Inertia::render('Dashboard', [
            'workspaces' => $workspaces,
            'days' => $days,
            'inboxStats' => $request->user()->hasPermission(Permissions::Inbox) ? [
                'newConversations' => DB::table('inbox_conversations')->where('created_at', '>=', now()->subDays($days))->count(),
                'openConversations' => DB::table('inbox_conversations')->where('status', 'open')->count(),
                'unassignedConversations' => DB::table('inbox_conversations')->where('status', 'open')->whereNull('assigned_to')->count(),
                'incomingMessages' => DB::table('inbox_messages')->where('direction', 'in')->where('occurred_at', '>=', now()->subDays($days))->count(),
            ] : null,
            'statuses' => $request->user()->isAdmin()
                ? DB::table('broadcast_recipients')->join('broadcasts', 'broadcasts.id', '=', 'broadcast_recipients.broadcast_id')
                    ->select('broadcasts.workspace_id', 'broadcast_recipients.status')
                    ->selectRaw('count(*) as total')->groupBy('broadcasts.workspace_id', 'broadcast_recipients.status')->get()
                : [],
        ]);
    }

    public function export(): StreamedResponse
    {
        return response()->streamDownload(function (): void {
            $output = fopen('php://output', 'wb');
            fputcsv($output, ['workspace_id', 'broadcast_id', 'recipient_id', 'status'], ',', '"', '');
            $recipients = DB::table('broadcast_recipients')->join('broadcasts', 'broadcasts.id', '=', 'broadcast_recipients.broadcast_id')
                ->orderBy('broadcast_recipients.id')
                ->select('broadcasts.workspace_id', 'broadcasts.id as broadcast_id', 'broadcast_recipients.id as recipient_id', 'broadcast_recipients.status')->cursor();
            foreach ($recipients as $recipient) {
                $status = preg_match('/^(?:\s*[=+\-@]|[\t\r])/', $recipient->status) ? "'".$recipient->status : $recipient->status;
                fputcsv($output, [$recipient->workspace_id, $recipient->broadcast_id, $recipient->recipient_id, $status], ',', '"', '');
            }
            fclose($output);
        }, 'broadcast-recipients.csv', ['Content-Type' => 'text/csv; charset=utf-8']);
    }
}
