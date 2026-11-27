<?php

namespace App\Http\Controllers;

use App\Models\Workspace;
use App\Support\Permissions;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class PipelineController extends Controller
{
    public function index(Request $request): Response
    {
        return $this->render($request, null);
    }

    public function show(Request $request, Workspace $workspace): Response
    {
        return $this->render($request, $workspace);
    }

    private function render(Request $request, ?Workspace $workspace): Response
    {
        $workspaces = $request->user()->isAdmin() ? Workspace::query() : $request->user()->workspaces();
        $pipelines = $workspace ? DB::table('pipelines')->where('workspace_id', $workspace->id)->orderBy('name')->orderBy('id')->get() : collect();
        $input = $request->validate(['pipeline' => ['nullable', 'integer']]);
        $pipeline = isset($input['pipeline'])
            ? $pipelines->firstWhere('id', (int) $input['pipeline'])
            : $pipelines->first();
        abort_if(isset($input['pipeline']) && ! $pipeline, 404);
        $canViewContacts = $request->user()->hasPermission(Permissions::Contacts);
        $canViewInbox = $canViewContacts && $request->user()->hasPermission(Permissions::Inbox);
        $contacts = $workspace && $canViewContacts
            ? $workspace->contacts()->orderBy('name')->orderBy('id')->get(['id', 'name', 'phone'])
            : collect();
        $stages = $pipeline
            ? DB::table('pipeline_stages')->where('pipeline_id', $pipeline->id)->orderBy('position')->orderBy('id')->get()
            : collect();
        $deals = $pipeline
            ? DB::table('deals')->where('pipeline_id', $pipeline->id)->orderBy('id')->get()
            : collect();
        $contactsById = $contacts->keyBy('id');
        $dealPhones = $contacts->whereIn('id', $deals->pluck('contact_id')->filter()->unique())
            ->pluck('phone')->map(fn ($phone) => ltrim($phone, '+'));
        $conversations = $canViewInbox && $dealPhones->isNotEmpty()
            ? DB::table('inbox_conversations')->whereIn('customer_phone', $dealPhones)
                ->orderByDesc('updated_at')->get(['id', 'customer_phone'])->groupBy('customer_phone')
            : collect();
        $deals = $deals->map(function ($deal) use ($canViewContacts, $canViewInbox, $contactsById, $conversations) {
            $contact = $canViewContacts ? $contactsById->get($deal->contact_id) : null;
            $deal->contact = $contact;
            $deal->conversations = $contact && $canViewInbox
                ? $conversations->get(ltrim($contact->phone, '+'), collect())->map(fn ($item) => ['id' => $item->id])->values()
                : [];
            if (! $canViewContacts) {
                unset($deal->contact_id);
            }

            return $deal;
        });
        $analytics = $pipeline
            ? DB::table('deals')->join('pipeline_stages', 'pipeline_stages.id', '=', 'deals.stage_id')
                ->where('deals.pipeline_id', $pipeline->id)
                ->select('pipeline_stages.outcome', 'deals.currency')
                ->selectRaw('count(*) as deal_count, sum(deals.value) as total_value')
                ->groupBy('pipeline_stages.outcome', 'deals.currency')->orderBy('pipeline_stages.outcome')->orderBy('deals.currency')->get()
            : collect();

        return Inertia::render('Pipelines', [
            'workspaces' => $workspaces->orderBy('name')->get(['workspaces.id', 'workspaces.name']),
            'workspace' => $workspace?->only('id', 'name'),
            'pipelines' => $pipelines,
            'pipeline' => $pipeline,
            'stages' => $stages,
            'deals' => $deals,
            'contacts' => $contacts,
            'canViewContacts' => $canViewContacts,
            'canViewInbox' => $canViewInbox,
            'analytics' => $analytics,
        ]);
    }

    public function store(Request $request, Workspace $workspace): RedirectResponse
    {
        $data = $request->validate(['name' => ['required', 'string', 'max:100']]);
        $id = DB::table('pipelines')->insertGetId([...$data, 'workspace_id' => $workspace->id, 'created_at' => now(), 'updated_at' => now()]);

        return redirect()->route('pipelines.workspace', ['workspace' => $workspace, 'pipeline' => $id])->with('success', 'flash.pipeline_saved');
    }

    public function update(Request $request, Workspace $workspace, int $pipeline): RedirectResponse
    {
        $this->pipeline($workspace, $pipeline);
        $data = $request->validate(['name' => ['required', 'string', 'max:100']]);
        DB::table('pipelines')->where('id', $pipeline)->update([...$data, 'updated_at' => now()]);

        return back()->with('success', 'flash.pipeline_saved');
    }

    public function destroy(Workspace $workspace, int $pipeline): RedirectResponse
    {
        DB::transaction(function () use ($workspace, $pipeline): void {
            $this->pipeline($workspace, $pipeline, true);
            DB::table('deals')->where('pipeline_id', $pipeline)->delete();
            DB::table('pipeline_stages')->where('pipeline_id', $pipeline)->delete();
            DB::table('pipelines')->where('id', $pipeline)->delete();
        }, 3);

        return redirect()->route('pipelines.workspace', $workspace)->with('success', 'flash.pipeline_deleted');
    }

    public function storeStage(Request $request, Workspace $workspace, int $pipeline): RedirectResponse
    {
        $this->pipeline($workspace, $pipeline);
        $data = $this->stageData($request);
        DB::table('pipeline_stages')->insert([...$data, 'pipeline_id' => $pipeline, 'created_at' => now(), 'updated_at' => now()]);

        return back()->with('success', 'flash.stage_saved');
    }

    public function updateStage(Request $request, Workspace $workspace, int $pipeline, int $stage): RedirectResponse
    {
        $this->pipeline($workspace, $pipeline);
        $this->stage($pipeline, $stage);
        $data = $this->stageData($request);
        DB::table('pipeline_stages')->where('id', $stage)->update([...$data, 'updated_at' => now()]);

        return back()->with('success', 'flash.stage_saved');
    }

    public function destroyStage(Workspace $workspace, int $pipeline, int $stage): RedirectResponse
    {
        $deleted = DB::transaction(function () use ($workspace, $pipeline, $stage): bool {
            $this->pipeline($workspace, $pipeline, true);
            $this->stage($pipeline, $stage, true);
            if (DB::table('deals')->where('stage_id', $stage)->exists()) {
                return false;
            }
            DB::table('pipeline_stages')->where('id', $stage)->delete();

            return true;
        }, 3);

        return $deleted ? back()->with('success', 'flash.stage_deleted') : back()->withErrors(['stage' => 'pipelines.stage_has_deals']);
    }

    public function storeDeal(Request $request, Workspace $workspace, int $pipeline): RedirectResponse
    {
        $this->pipeline($workspace, $pipeline);
        $data = $this->dealData($request, $workspace, $pipeline);
        DB::transaction(function () use ($pipeline, $data): void {
            $this->stage($pipeline, (int) $data['stage_id'], true);
            DB::table('deals')->insert([...$data, 'pipeline_id' => $pipeline, 'created_at' => now(), 'updated_at' => now()]);
        }, 3);

        return back()->with('success', 'flash.deal_saved');
    }

    public function updateDeal(Request $request, Workspace $workspace, int $pipeline, int $deal): RedirectResponse
    {
        $this->pipeline($workspace, $pipeline);
        $record = $this->deal($pipeline, $deal);
        $data = $this->dealData($request, $workspace, $pipeline, $record->currency);
        DB::transaction(function () use ($pipeline, $deal, $data): void {
            $this->stage($pipeline, (int) $data['stage_id'], true);
            $this->deal($pipeline, $deal);
            DB::table('deals')->where('id', $deal)->update([...$data, 'updated_at' => now()]);
        }, 3);

        return back()->with('success', 'flash.deal_saved');
    }

    public function destroyDeal(Workspace $workspace, int $pipeline, int $deal): RedirectResponse
    {
        $this->pipeline($workspace, $pipeline);
        $this->deal($pipeline, $deal);
        DB::table('deals')->where('id', $deal)->delete();

        return back()->with('success', 'flash.deal_deleted');
    }

    public function moveDeal(Request $request, Workspace $workspace, int $pipeline, int $deal): RedirectResponse
    {
        $this->pipeline($workspace, $pipeline);
        $this->deal($pipeline, $deal);
        $data = $request->validate([
            'stage_id' => ['required', 'integer', Rule::exists('pipeline_stages', 'id')->where('pipeline_id', $pipeline)],
        ]);
        DB::transaction(function () use ($pipeline, $deal, $data): void {
            $this->stage($pipeline, (int) $data['stage_id'], true);
            $this->deal($pipeline, $deal);
            DB::table('deals')->where('id', $deal)->update(['stage_id' => $data['stage_id'], 'updated_at' => now()]);
        }, 3);

        return back()->with('success', 'flash.deal_saved');
    }

    private function pipeline(Workspace $workspace, int $pipeline, bool $lock = false): object
    {
        $query = DB::table('pipelines')->where('workspace_id', $workspace->id)->where('id', $pipeline);
        $record = ($lock ? $query->lockForUpdate() : $query)->first();
        abort_unless($record, 404);

        return $record;
    }

    private function stage(int $pipeline, int $stage, bool $lock = false): object
    {
        $query = DB::table('pipeline_stages')->where('pipeline_id', $pipeline)->where('id', $stage);
        $record = ($lock ? $query->lockForUpdate() : $query)->first();
        abort_unless($record, 404);

        return $record;
    }

    private function deal(int $pipeline, int $deal): object
    {
        $record = DB::table('deals')->where('pipeline_id', $pipeline)->where('id', $deal)->first();
        abort_unless($record, 404);

        return $record;
    }

    private function stageData(Request $request): array
    {
        return $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'position' => ['required', 'integer', 'min:0', 'max:100000'],
            'outcome' => ['required', Rule::in(['open', 'won', 'lost'])],
        ]);
    }

    private function dealData(Request $request, Workspace $workspace, int $pipeline, ?string $existingCurrency = null): array
    {
        abort_if($request->exists('contact_id') && ! $request->user()->hasPermission(Permissions::Contacts), 403);
        $currencies = DB::table('currencies')->pluck('code')->all();
        if ($existingCurrency !== null) {
            $currencies[] = $existingCurrency;
        }
        $rules = [
            'title' => ['required', 'string', 'max:255'],
            'stage_id' => ['required', 'integer', Rule::exists('pipeline_stages', 'id')->where('pipeline_id', $pipeline)],
            'value' => ['required', 'numeric', 'min:0', 'max:9999999999999.99', 'decimal:0,2'],
            'currency' => ['required', 'string', Rule::in($currencies)],
            'description' => ['nullable', 'string', 'max:4000'],
        ];
        if ($request->user()->hasPermission(Permissions::Contacts)) {
            $rules['contact_id'] = ['nullable', 'integer', Rule::exists('contacts', 'id')->where('workspace_id', $workspace->id)];
        }

        return $request->validate($rules);
    }
}
