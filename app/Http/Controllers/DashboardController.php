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
        $broadcastCount = 0;
        $statuses = [];
        if ($request->user()->isAdmin()) {
            $broadcastCount = DB::table('broadcasts')->count();
            $statuses = DB::table('broadcast_recipients')
                ->select('status')->selectRaw('count(*) as total')->groupBy('status')->get();
        }

        return Inertia::render('Dashboard', [
            'broadcastCount' => $broadcastCount,
            'days' => $days,
            'inboxStats' => $request->user()->hasPermission(Permissions::Inbox) ? [
                'newConversations' => DB::table('inbox_conversations')->where('created_at', '>=', now()->subDays($days))->count(),
                'openConversations' => DB::table('inbox_conversations')->where('status', 'open')->count(),
                'unassignedConversations' => DB::table('inbox_conversations')->where('status', 'open')->whereNull('assigned_to')->count(),
                'incomingMessages' => DB::table('inbox_messages')->where('direction', 'in')->where('occurred_at', '>=', now()->subDays($days))->count(),
            ] : null,
            'statuses' => $statuses,
        ]);
    }

    public function export(): StreamedResponse
    {
        return response()->streamDownload(function (): void {
            $output = fopen('php://output', 'wb');
            fputcsv($output, ['broadcast_id', 'recipient_id', 'status'], ',', '"', '');
            $recipients = DB::table('broadcast_recipients')
                ->orderBy('broadcast_recipients.id')
                ->select('broadcast_recipients.broadcast_id', 'broadcast_recipients.id as recipient_id', 'broadcast_recipients.status')->cursor();
            foreach ($recipients as $recipient) {
                $status = preg_match('/^(?:\s*[=+\-@]|[\t\r])/', $recipient->status) ? "'".$recipient->status : $recipient->status;
                fputcsv($output, [$recipient->broadcast_id, $recipient->recipient_id, $status], ',', '"', '');
            }
            fclose($output);
        }, 'broadcast-recipients.csv', ['Content-Type' => 'text/csv; charset=utf-8']);
    }
}
