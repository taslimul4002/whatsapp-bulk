<?php

namespace App\Support;

use App\Models\User;
use App\Models\WhatsAppEvent;
use App\Notifications\InboxAlert;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class ConversationFlowService
{
    public function __construct(private InboxService $inbox) {}

    public function processIncoming(WhatsAppEvent $event): void
    {
        $message = $event->payload;
        $phone = $message['from'] ?? null;
        $timestamp = $message['timestamp'] ?? null;
        if (! is_string($phone) || ! preg_match('/^[1-9][0-9]{0,14}$/', $phone)) {
            return;
        }

        $conversation = DB::table('inbox_conversations')
            ->where('business_account_id', $event->business_account_id)
            ->where('phone_number_id', $event->phone_number_id)
            ->where('customer_phone', $phone)
            ->first();
        if (! $conversation) {
            return;
        }

        if ($this->isOptedOut($phone)) {
            DB::table('conversation_flow_runs')
                ->where('conversation_id', $conversation->id)
                ->whereIn('status', ['running', 'waiting'])
                ->update([
                    'status' => 'suppressed',
                    'error_code' => 'opted_out',
                    'finished_at' => now(),
                    'updated_at' => now(),
                ]);

            return;
        }

        if (! is_string($timestamp) || ! preg_match('/^[0-9]{1,10}$/', $timestamp)
            || (int) $timestamp < 1 || (int) $timestamp > now()->timestamp
            || now()->timestamp - (int) $timestamp >= 86400) {
            return;
        }

        $runId = $this->beginOrAdvance($conversation->id, $event);
        if ($runId !== null) {
            $this->advance($runId, $conversation->id);
        }
    }

    private function beginOrAdvance(int $conversationId, WhatsAppEvent $event): ?int
    {
        return DB::transaction(function () use ($conversationId, $event): ?int {
            DB::table('inbox_conversations')->where('id', $conversationId)->lockForUpdate()->first();
            $run = DB::table('conversation_flow_runs')
                ->where('conversation_id', $conversationId)
                ->whereIn('status', ['running', 'waiting'])
                ->orderByDesc('id')
                ->lockForUpdate()
                ->first();

            if ($run) {
                if ($run->status === 'running') {
                    return $run->last_message_id === $event->message_id ? (int) $run->id : null;
                }
                if ($run->last_message_id === $event->message_id || ($event->payload['type'] ?? null) !== 'text') {
                    return null;
                }

                $reply = $event->payload['text']['body'] ?? null;
                $target = is_string($reply) ? $this->choiceTarget($run, $reply) : null;
                if ($target === null) {
                    return null;
                }

                DB::table('conversation_flow_runs')->where('id', $run->id)->update([
                    'status' => 'running',
                    'current_node' => $target,
                    'last_message_id' => $event->message_id,
                    'pending_request_id' => null,
                    'updated_at' => now(),
                ]);

                return (int) $run->id;
            }

            $flow = $this->matchingFlow($event);
            if (! $flow || DB::table('conversation_flow_runs')
                ->where('flow_id', $flow->id)
                ->where('started_message_id', $event->message_id)
                ->exists()) {
                return null;
            }

            $nodes = json_decode($flow->nodes, true, 512, JSON_THROW_ON_ERROR);
            $runId = DB::table('conversation_flow_runs')->insertGetId([
                'flow_id' => $flow->id,
                'conversation_id' => $conversationId,
                'started_message_id' => $event->message_id,
                'definition' => json_encode($nodes, JSON_THROW_ON_ERROR),
                'current_node' => $nodes[0]['id'],
                'last_message_id' => $event->message_id,
                'status' => 'running',
                'started_at' => now(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            return (int) $runId;
        }, 3);
    }

    private function matchingFlow(WhatsAppEvent $event): ?object
    {
        $message = $event->payload;
        if (($message['type'] ?? null) === 'text' && is_string($message['text']['body'] ?? null)) {
            $keyword = mb_strtolower(trim($message['text']['body']));
            if ($keyword !== '') {
                $keywordFlows = DB::table('conversation_flows')
                    ->where('active', true)
                    ->where('trigger_type', 'keyword')
                    ->orderBy('id')
                    ->get();
                foreach ($keywordFlows as $flow) {
                    if (mb_strtolower(trim($flow->trigger_keyword)) === $keyword) {
                        return $flow;
                    }
                }
            }
        }

        return DB::table('conversation_flows')
            ->where('active', true)
            ->where('trigger_type', 'inbound')
            ->orderBy('id')
            ->first();
    }

    private function choiceTarget(object $run, string $reply): ?string
    {
        $nodes = json_decode($run->definition, true, 512, JSON_THROW_ON_ERROR);
        foreach ($nodes as $node) {
            if ($node['id'] !== $run->current_node || $node['type'] !== 'choice') {
                continue;
            }

            $answer = mb_strtolower(trim($reply));
            foreach ($node['options'] as $index => $option) {
                if ($answer === (string) ($index + 1) || $answer === mb_strtolower(trim($option['label']))) {
                    return $option['next'];
                }
            }
        }

        return null;
    }

    private function advance(int $runId, int $conversationId): void
    {
        for ($step = 0; $step < 30; $step++) {
            $run = DB::table('conversation_flow_runs')->where('id', $runId)->first();
            if (! $run || $run->status !== 'running') {
                return;
            }

            $nodes = json_decode($run->definition, true, 512, JSON_THROW_ON_ERROR);
            $node = collect($nodes)->firstWhere('id', $run->current_node);
            if (! $node) {
                $this->finish($runId, 'failed', 'invalid_node');
                Log::warning('Conversation flow stopped at an unknown node.', ['flow_run_id' => $runId]);

                return;
            }

            if (in_array($node['type'], ['message', 'choice'], true)
                || ($node['type'] === 'handoff' && trim($node['message'] ?? '') !== '')) {
                $body = $node['type'] === 'choice' ? $this->choicePrompt($node) : $node['message'];
                $status = $this->sendNode($runId, $conversationId, $node['id'], $body);
                if ($status === 'sending') {
                    return;
                }
                if (! in_array($status, ['sent', 'delivered', 'read'], true)) {
                    $this->finishSendFailure($runId, $status);

                    return;
                }
            }

            if ($node['type'] === 'choice') {
                DB::table('conversation_flow_runs')->where('id', $runId)->where('status', 'running')->update([
                    'status' => 'waiting',
                    'pending_request_id' => null,
                    'updated_at' => now(),
                ]);

                return;
            }

            if ($node['type'] === 'handoff') {
                $this->handoff($runId, $conversationId, $node['assigned_to'] ?? null);

                return;
            }

            if ($node['type'] === 'end') {
                $this->finish($runId, 'completed');

                return;
            }

            $next = $node['next'] ?? null;
            if (! is_string($next) || $next === '') {
                $this->finish($runId, 'completed');

                return;
            }
            DB::table('conversation_flow_runs')->where('id', $runId)->where('status', 'running')->update([
                'current_node' => $next,
                'pending_request_id' => null,
                'updated_at' => now(),
            ]);
        }

        $this->finish($runId, 'failed', 'step_limit');
        Log::warning('Conversation flow exceeded its node execution limit.', ['flow_run_id' => $runId]);
    }

    private function choicePrompt(array $node): string
    {
        $options = collect($node['options'])
            ->map(fn (array $option, int $index): string => ($index + 1).'. '.$option['label'])
            ->implode("\n");

        return $node['message']."\n\n".$options;
    }

    private function sendNode(int $runId, int $conversationId, string $nodeId, string $body): string
    {
        $requestId = DB::transaction(function () use ($runId, $nodeId): ?string {
            $run = DB::table('conversation_flow_runs')->where('id', $runId)->lockForUpdate()->first();
            if (! $run || $run->status !== 'running' || $run->current_node !== $nodeId) {
                return null;
            }
            if ($run->pending_request_id) {
                return $run->pending_request_id;
            }

            $requestId = (string) Str::uuid();
            DB::table('conversation_flow_runs')->where('id', $runId)->update([
                'pending_request_id' => $requestId,
                'updated_at' => now(),
            ]);

            return $requestId;
        }, 3);
        if ($requestId === null) {
            return 'sending';
        }

        return $this->inbox->sendAutomation($conversationId, $requestId, $body);
    }

    private function handoff(int $runId, int $conversationId, mixed $assigneeId): void
    {
        $assignee = $assigneeId === null ? null : User::find($assigneeId);
        if ($assigneeId !== null && (! $assignee || ! $assignee->hasPermission(Permissions::Inbox))) {
            Log::warning('Conversation flow handoff target no longer has inbox access.', [
                'flow_run_id' => $runId,
                'user_id' => $assigneeId,
            ]);
            $assignee = null;
        }

        DB::transaction(function () use ($runId, $conversationId, $assignee): void {
            $conversation = DB::table('inbox_conversations')->where('id', $conversationId)->lockForUpdate()->first();
            if (! $conversation) {
                $this->finish($runId, 'failed', 'conversation_missing');

                return;
            }

            $changes = ['status' => 'open', 'updated_at' => now()];
            if ($assignee) {
                $changes['assigned_to'] = $assignee->id;
            } elseif ($conversation->assigned_to !== null) {
                $changes['assigned_to'] = null;
            }
            DB::table('inbox_conversations')->where('id', $conversationId)->update($changes);
            if ($assignee && (int) $conversation->assigned_to !== (int) $assignee->id) {
                $assignee->notify(new InboxAlert($conversationId, 'assigned'));
            }
            $this->finish($runId, 'handed_off');
        }, 3);
    }

    private function finishSendFailure(int $runId, string $status): void
    {
        $errorCode = match ($status) {
            'review' => 'outbound_review',
            'blocked:opted_out' => 'opted_out',
            'blocked:window_closed' => 'window_closed',
            'blocked:rate_limited' => 'rate_limited',
            'blocked:account_changed' => 'account_changed',
            default => 'outbound_failed',
        };
        $runStatus = match ($status) {
            'review' => 'review',
            'blocked:opted_out', 'blocked:window_closed' => 'suppressed',
            default => 'failed',
        };

        $this->finish($runId, $runStatus, $errorCode);
        Log::warning('Conversation flow outbound message was not sent.', [
            'flow_run_id' => $runId,
            'reason' => $errorCode,
        ]);
    }

    private function finish(int $runId, string $status, ?string $errorCode = null): void
    {
        DB::table('conversation_flow_runs')->where('id', $runId)->update([
            'status' => $status,
            'error_code' => $errorCode,
            'finished_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function isOptedOut(string $phone): bool
    {
        return DB::table('contact_opt_outs')
            ->where('phone', '+'.$phone)
            ->whereNull('opted_in_at')
            ->exists();
    }
}
