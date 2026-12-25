<?php

namespace App\Http\Controllers;

use App\Support\Permissions;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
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
        $end = now();
        $start = $end->copy()->subDays($days);
        $broadcastCount = 0;
        $statuses = [];
        if ($request->user()->isAdmin()) {
            $broadcastCount = DB::table('broadcasts')->count();
            $statuses = DB::table('broadcast_recipients')
                ->select('status')->selectRaw('count(*) as total')->groupBy('status')->get();
        }

        $inboxStats = null;
        if ($request->user()->hasPermission(Permissions::Inbox)) {
            $messageCounts = DB::table('inbox_messages')
                ->whereBetween('occurred_at', [$start, $end])
                ->selectRaw('DATE(occurred_at) as message_date, direction, count(*) as total')
                ->groupByRaw('DATE(occurred_at), direction')
                ->get();
            $activity = [];
            for ($date = $start->copy()->startOfDay(); $date->lte($end); $date->addDay()) {
                $day = $date->toDateString();
                $counts = $messageCounts->where('message_date', $day)->keyBy('direction');
                $activity[] = [
                    'date' => $day,
                    'incoming' => (int) ($counts->get('in')->total ?? 0),
                    'outgoing' => (int) ($counts->get('out')->total ?? 0),
                ];
            }
            $waitingConversations = DB::table('inbox_conversations')->where('status', 'open')
                ->whereRaw('(select direction from inbox_messages where conversation_id = inbox_conversations.id order by occurred_at desc, id desc limit 1) = ?', ['in']);
            $inboxStats = [
                'newConversations' => DB::table('inbox_conversations')->whereBetween('created_at', [$start, $end])->count(),
                'openConversations' => DB::table('inbox_conversations')->where('status', 'open')->count(),
                'unassignedConversations' => DB::table('inbox_conversations')->where('status', 'open')->whereNull('assigned_to')->count(),
                'incomingMessages' => array_sum(array_column($activity, 'incoming')),
                'outgoingMessages' => array_sum(array_column($activity, 'outgoing')),
                'activity' => $activity,
                'waitingCount' => (clone $waitingConversations)->count(),
                'closingCount' => DB::table('inbox_conversations')->where('status', 'open')
                    ->where('last_customer_at', '>', $end->copy()->subHours(24))
                    ->where('last_customer_at', '<=', $end->copy()->subHours(23))->count(),
                'waitingConversations' => $waitingConversations
                    ->orderByRaw('CASE WHEN last_customer_at IS NULL THEN 1 ELSE 0 END')
                    ->orderBy('last_customer_at')->orderBy('id')->limit(5)
                    ->get(['id', 'customer_name', 'customer_phone', 'last_customer_at'])
                    ->map(fn ($conversation) => [
                        'id' => $conversation->id,
                        'name' => $conversation->customer_name,
                        'phone' => $conversation->customer_phone,
                        'lastCustomerAt' => $conversation->last_customer_at ? Carbon::parse($conversation->last_customer_at)->toIso8601String() : null,
                    ]),
            ];
        }

        $recentBroadcasts = null;
        if ($request->user()->hasPermission(Permissions::Broadcasts)) {
            $broadcasts = DB::table('broadcasts')->orderByDesc('id')->limit(3)->get(['id', 'name']);
            $counts = DB::table('broadcast_recipients')->whereIn('broadcast_id', $broadcasts->pluck('id'))
                ->select('broadcast_id', 'status')->selectRaw('count(*) as total')->groupBy('broadcast_id', 'status')->get()
                ->groupBy('broadcast_id');
            $recentBroadcasts = $broadcasts->map(function ($broadcast) use ($counts) {
                $statuses = $counts->get($broadcast->id, collect())->pluck('total', 'status');

                return [
                    'id' => $broadcast->id,
                    'name' => $broadcast->name,
                    'total' => (int) $statuses->sum(),
                    'delivered' => (int) $statuses->get('delivered', 0) + (int) $statuses->get('read', 0),
                    'read' => (int) $statuses->get('read', 0),
                    'failed' => (int) $statuses->get('failed', 0),
                ];
            });
        }

        return Inertia::render('Dashboard', [
            'broadcastCount' => $broadcastCount,
            'days' => $days,
            'inboxStats' => $inboxStats,
            'recentBroadcasts' => $recentBroadcasts,
            'contactStats' => $request->user()->hasPermission(Permissions::Contacts) ? [
                'total' => DB::table('contacts')->count(),
                'optedIn' => DB::table('contacts')->where('opted_in', true)->count(),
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
