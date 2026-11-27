<?php

namespace App\Http\Controllers;

use App\Http\Requests\SaveConversationFlowRequest;
use App\Models\User;
use App\Models\WhatsAppAccount;
use App\Support\Permissions;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class ConversationFlowController extends Controller
{
    public function index(): Response
    {
        return $this->render();
    }

    public function show(int $flow): Response
    {
        $selected = DB::table('conversation_flows')->where('id', $flow)->first();
        abort_unless($selected, 404);

        return $this->render($selected);
    }

    public function store(SaveConversationFlowRequest $request): RedirectResponse
    {
        $data = $this->flowData($request);
        $id = DB::transaction(function () use ($data, $request): int {
            $this->ensureTriggerAvailable($data);

            return DB::table('conversation_flows')->insertGetId([
                ...$data,
                'created_by' => $request->user()->id,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }, 3);

        return redirect()->route('flows.show', $id)->with('success', 'flash.flow_saved');
    }

    public function update(SaveConversationFlowRequest $request, int $flow): RedirectResponse
    {
        $data = $this->flowData($request);
        DB::transaction(function () use ($data, $flow): void {
            abort_unless(DB::table('conversation_flows')->where('id', $flow)->lockForUpdate()->exists(), 404);
            $this->ensureTriggerAvailable($data, $flow);
            DB::table('conversation_flows')->where('id', $flow)->update([
                ...$data,
                'updated_at' => now(),
            ]);
        }, 3);

        return redirect()->route('flows.show', $flow)->with('success', 'flash.flow_saved');
    }

    public function toggle(Request $request, int $flow): RedirectResponse
    {
        $data = $request->validate(['active' => ['required', 'boolean']]);
        DB::transaction(function () use ($data, $flow): void {
            $current = DB::table('conversation_flows')->where('id', $flow)->lockForUpdate()->first();
            abort_unless($current, 404);
            $this->ensureTriggerAvailable([
                'active' => (bool) $data['active'],
                'trigger_type' => $current->trigger_type,
                'trigger_keyword' => $current->trigger_keyword,
            ], $flow, 'active');
            DB::table('conversation_flows')->where('id', $flow)->update([
                'active' => $data['active'],
                'updated_at' => now(),
            ]);
        }, 3);

        return back()->with('success', $data['active'] ? 'flash.flow_activated' : 'flash.flow_deactivated');
    }

    public function destroy(int $flow): RedirectResponse
    {
        abort_unless(DB::table('conversation_flows')->where('id', $flow)->exists(), 404);
        DB::table('conversation_flows')->where('id', $flow)->delete();

        return redirect()->route('flows.index')->with('success', 'flash.flow_deleted');
    }

    private function render(?object $selected = null): Response
    {
        $counts = DB::table('conversation_flow_runs')
            ->select('flow_id', 'status')
            ->selectRaw('count(*) as total')
            ->groupBy('flow_id', 'status')
            ->get()
            ->groupBy('flow_id');
        $flows = DB::table('conversation_flows')->orderBy('name')->orderBy('id')->get()
            ->map(function (object $flow) use ($counts): object {
                $flow->active = (bool) $flow->active;
                $flow->nodes = json_decode($flow->nodes, true, 512, JSON_THROW_ON_ERROR);
                $flow->stats = $counts->get($flow->id, collect())
                    ->mapWithKeys(fn (object $item): array => [$item->status => (int) $item->total])
                    ->all();

                return $flow;
            });
        $assignees = User::query()
            ->where(fn ($query) => $query->where('type', 'admin')
                ->orWhereHas('permissions', fn ($query) => $query->where('permission', Permissions::Inbox)))
            ->orderBy('name')->get(['id', 'name']);
        $selectedFlow = $selected ? $flows->firstWhere('id', $selected->id) : null;

        return Inertia::render('Flows', [
            'flows' => $flows,
            'flow' => $selectedFlow,
            'assignees' => $assignees,
            'hasAccount' => WhatsAppAccount::query()->whereKey(1)->exists(),
        ]);
    }

    /**
     * @param  array{active: bool, trigger_type: string, trigger_keyword: ?string}  $data
     */
    private function ensureTriggerAvailable(array $data, ?int $flowId = null, ?string $conflictField = null): void
    {
        if (! $data['active']) {
            return;
        }

        if (! WhatsAppAccount::query()->whereKey(1)->lockForUpdate()->first()) {
            throw ValidationException::withMessages(['active' => 'flows.account_required']);
        }

        $trigger = DB::table('conversation_flows')
            ->where('active', true)
            ->where('trigger_type', $data['trigger_type'])
            ->when($flowId, fn ($query) => $query->where('id', '!=', $flowId))
            ->when($data['trigger_type'] === 'keyword', fn ($query) => $query->whereRaw(
                'LOWER(TRIM(trigger_keyword)) = ?',
                [mb_strtolower($data['trigger_keyword'])],
            ))
            ->exists();
        if ($trigger) {
            $field = $conflictField ?? ($data['trigger_type'] === 'keyword' ? 'trigger_keyword' : 'trigger_type');
            throw ValidationException::withMessages([$field => 'flows.trigger_in_use']);
        }
    }

    /**
     * @return array{name: string, trigger_type: string, trigger_keyword: ?string, nodes: string, active: bool}
     */
    private function flowData(SaveConversationFlowRequest $request): array
    {
        $data = $request->validated();

        return [
            'name' => $data['name'],
            'trigger_type' => $data['trigger_type'],
            'trigger_keyword' => $data['trigger_type'] === 'keyword' ? trim($data['trigger_keyword']) : null,
            'nodes' => json_encode($data['nodes'], JSON_THROW_ON_ERROR),
            'active' => (bool) $data['active'],
        ];
    }
}
