<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class DashboardController extends Controller
{
    public function index(Request $request): Response
    {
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
