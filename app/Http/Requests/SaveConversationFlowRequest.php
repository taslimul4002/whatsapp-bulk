<?php

namespace App\Http\Requests;

use App\Models\User;
use App\Models\WhatsAppAccount;
use App\Support\Permissions;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class SaveConversationFlowRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->hasPermission(Permissions::Flows) ?? false;
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('trigger_keyword'))) {
            $this->merge(['trigger_keyword' => trim($this->input('trigger_keyword'))]);
        }
    }

    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:120'],
            'trigger_type' => ['required', Rule::in(['inbound', 'keyword'])],
            'trigger_keyword' => ['nullable', 'required_if:trigger_type,keyword', 'string', 'max:64'],
            'active' => ['required', 'boolean'],
            'nodes' => ['required', 'array', 'min:1', 'max:30'],
            'nodes.*' => ['required', 'array:id,type,message,next,options,assigned_to'],
            'nodes.*.id' => ['required', 'string', 'max:32', 'regex:/^[A-Za-z0-9_-]+$/', 'distinct'],
            'nodes.*.type' => ['required', Rule::in(['message', 'choice', 'handoff', 'end'])],
            'nodes.*.message' => ['nullable', 'string', 'max:4096'],
            'nodes.*.next' => ['nullable', 'string', 'max:32'],
            'nodes.*.options' => ['nullable', 'array', 'max:5'],
            'nodes.*.options.*' => ['required', 'array:label,next'],
            'nodes.*.options.*.label' => ['required', 'string', 'max:80'],
            'nodes.*.options.*.next' => ['required', 'string', 'max:32'],
            'nodes.*.assigned_to' => ['nullable', 'integer', 'exists:users,id'],
        ];
    }

    public function after(): array
    {
        return [
            function (Validator $validator): void {
                if ($validator->errors()->isNotEmpty()) {
                    return;
                }

                $data = $this->validated();
                if ($data['active'] && ! WhatsAppAccount::query()->whereKey(1)->exists()) {
                    $validator->errors()->add('active', 'flows.account_required');
                }

                if ($data['active']) {
                    $trigger = DB::table('conversation_flows')
                        ->where('active', true)
                        ->where('trigger_type', $data['trigger_type'])
                        ->when($this->route('flow'), fn ($query, $id) => $query->where('id', '!=', $id))
                        ->when($data['trigger_type'] === 'keyword', fn ($query) => $query->whereRaw(
                            'LOWER(TRIM(trigger_keyword)) = ?',
                            [mb_strtolower($data['trigger_keyword'])],
                        ))
                        ->exists();
                    if ($trigger) {
                        $field = $data['trigger_type'] === 'keyword' ? 'trigger_keyword' : 'trigger_type';
                        $validator->errors()->add($field, 'flows.trigger_in_use');
                    }
                }

                $nodes = $data['nodes'];
                $ids = array_column($nodes, 'id');
                $nodeMap = [];
                foreach ($nodes as $index => $node) {
                    $nodeMap[$node['id']] = $node;
                    if ($node['type'] === 'message' && trim($node['message'] ?? '') === '') {
                        $validator->errors()->add("nodes.$index.message", 'flows.message_required');
                    }
                    if ($node['type'] === 'choice') {
                        if (trim($node['message'] ?? '') === '' || count($node['options'] ?? []) < 2) {
                            $validator->errors()->add("nodes.$index.options", 'flows.choice_required');
                        }
                        $labels = array_map(fn (array $option): string => mb_strtolower(trim($option['label'])), $node['options'] ?? []);
                        if (count($labels) !== count(array_unique($labels))) {
                            $validator->errors()->add("nodes.$index.options", 'flows.choice_labels_unique');
                        }
                        $promptLength = mb_strlen($node['message'] ?? '');
                        foreach ($node['options'] ?? [] as $optionIndex => $option) {
                            $promptLength += mb_strlen(($optionIndex + 1).'. '.$option['label']) + 1;
                        }
                        if ($promptLength > 4096) {
                            $validator->errors()->add("nodes.$index.message", 'flows.choice_too_long');
                        }
                    }
                    if ($node['type'] === 'handoff' && isset($node['assigned_to'])) {
                        $assignee = User::find($node['assigned_to']);
                        if (! $assignee?->hasPermission(Permissions::Inbox)) {
                            $validator->errors()->add("nodes.$index.assigned_to", 'inbox.invalid_assignee');
                        }
                    }
                    if ($node['type'] !== 'handoff' && isset($node['assigned_to'])) {
                        $validator->errors()->add("nodes.$index.assigned_to", 'flows.assignee_not_allowed');
                    }
                    if ($node['type'] !== 'choice' && ! empty($node['options'])) {
                        $validator->errors()->add("nodes.$index.options", 'flows.options_not_allowed');
                    }
                    if ($node['type'] !== 'message' && ! empty($node['next'])) {
                        $validator->errors()->add("nodes.$index.next", 'flows.next_not_allowed');
                    }
                    if ($node['type'] === 'message' && ! empty($node['next']) && ! in_array($node['next'], $ids, true)) {
                        $validator->errors()->add("nodes.$index.next", 'flows.invalid_target');
                    }
                    foreach ($node['options'] ?? [] as $optionIndex => $option) {
                        if (! in_array($option['next'], $ids, true)) {
                            $validator->errors()->add("nodes.$index.options.$optionIndex.next", 'flows.invalid_target');
                        }
                    }
                }

                $reachable = [];
                $visiting = [];
                $visited = [];
                $hasCycle = false;
                $detectCycle = function (string $nodeId) use (&$detectCycle, &$visiting, &$visited, &$hasCycle, $nodeMap): void {
                    if (isset($visiting[$nodeId])) {
                        $hasCycle = true;

                        return;
                    }
                    if (isset($visited[$nodeId]) || ! isset($nodeMap[$nodeId])) {
                        return;
                    }
                    $visiting[$nodeId] = true;
                    $node = $nodeMap[$nodeId];
                    if ($node['type'] === 'message' && ! empty($node['next'])) {
                        $detectCycle($node['next']);
                    }
                    foreach ($node['options'] ?? [] as $option) {
                        $detectCycle($option['next']);
                    }
                    unset($visiting[$nodeId]);
                    $visited[$nodeId] = true;
                };
                $detectCycle($nodes[0]['id']);
                if ($hasCycle) {
                    $validator->errors()->add('nodes', 'flows.cycles_not_allowed');
                }

                $visit = function (string $nodeId) use (&$visit, &$reachable, $nodeMap): void {
                    if (isset($reachable[$nodeId]) || ! isset($nodeMap[$nodeId])) {
                        return;
                    }
                    $reachable[$nodeId] = true;
                    $node = $nodeMap[$nodeId];
                    if ($node['type'] === 'message' && ! empty($node['next'])) {
                        $visit($node['next']);
                    }
                    foreach ($node['options'] ?? [] as $option) {
                        $visit($option['next']);
                    }
                };
                $visit($nodes[0]['id']);
                if (count($reachable) !== count($nodes)) {
                    $validator->errors()->add('nodes', 'flows.unreachable_nodes');
                }
            },
        ];
    }
}
