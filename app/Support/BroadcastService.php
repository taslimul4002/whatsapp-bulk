<?php

namespace App\Support;

use App\Models\Contact;
use App\Models\WhatsAppAccount;
use App\Models\WhatsAppTemplate;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class BroadcastService
{
    public const MaxRecipients = 10000;

    public function create(int $userId, array $data): int
    {
        return DB::transaction(function () use ($userId, $data): int {
            $existing = DB::table('broadcasts')->where('request_id', $data['request_id'])->first();
            if ($existing) {
                if ((int) $existing->created_by !== $userId) {
                    throw ValidationException::withMessages(['request_id' => 'This request has already been used.']);
                }

                return $existing->id;
            }

            $account = WhatsAppAccount::find(1);
            $template = WhatsAppTemplate::query()->whereKey($data['template_id'])->where('status', 'APPROVED')
                ->where('business_account_id', $account?->business_account_id)->first();
            if (! $account || ! $template) {
                throw ValidationException::withMessages(['template_id' => 'Select an approved template for the configured account.']);
            }
            $media = $this->media($template, $data, $userId);
            $variables = $this->variables($template);
            if (! array_is_list($data['mapping']) || count($variables) !== count($data['mapping'])) {
                throw ValidationException::withMessages(['mapping' => 'Map every template variable.']);
            }
            $customFieldIds = [];
            foreach ($data['mapping'] as $mapping) {
                if (in_array($mapping, ['name', 'phone', 'email', 'company'], true)) {
                    continue;
                }
                if (str_starts_with($mapping, 'literal:') && trim(substr($mapping, 8)) !== '') {
                    continue;
                }
                if (preg_match('/^custom:([1-9][0-9]*)$/', $mapping, $matches)) {
                    $customFieldIds[] = (int) $matches[1];

                    continue;
                }
                throw ValidationException::withMessages(['mapping' => 'Choose a valid source for every template variable.']);
            }
            $customFieldIds = array_values(array_unique($customFieldIds));
            if (DB::table('contact_custom_fields')->whereIn('id', $customFieldIds)->count() !== count($customFieldIds)) {
                throw ValidationException::withMessages(['mapping' => 'A selected custom field no longer exists.']);
            }

            $contacts = $this->audience($data)->orderBy('id')->limit(self::MaxRecipients + 1)->get();
            if ($contacts->isEmpty()) {
                throw ValidationException::withMessages(['audience' => 'No opted-in contacts match this audience.']);
            }
            if ($contacts->count() > self::MaxRecipients) {
                throw ValidationException::withMessages(['audience' => 'A broadcast can have at most 10,000 recipients.']);
            }

            $balances = $this->availableBalances();
            if (array_sum(array_column($balances, 'balance')) < $contacts->count()) {
                throw ValidationException::withMessages(['audience' => 'Insufficient available credits.']);
            }

            $id = DB::table('broadcasts')->insertGetId([
                'created_by' => $userId, 'request_id' => $data['request_id'],
                'name' => $data['name'], 'business_account_id' => $account->business_account_id,
                'phone_number_id' => $account->phone_number_id, 'template_name' => $template->name,
                'template_language' => $template->language, 'scheduled_at' => isset($data['scheduled_at']) ? Carbon::parse($data['scheduled_at'])->utc() : now(),
                'created_at' => now(), 'updated_at' => now(),
            ]);
            app(BroadcastActivity::class)->created($id, $userId);
            foreach ($contacts->chunk(75) as $chunk) {
                $rows = [];
                $customValues = DB::table('contact_custom_values')->whereIn('contact_id', $chunk->modelKeys())
                    ->whereIn('field_id', $customFieldIds)->get(['contact_id', 'field_id', 'value'])->groupBy('contact_id');
                foreach ($chunk as $contact) {
                    $components = [];
                    foreach ($variables as $index => $variable) {
                        $mapping = $data['mapping'][$index];
                        $value = match (true) {
                            str_starts_with($mapping, 'literal:') => substr($mapping, 8),
                            str_starts_with($mapping, 'custom:') => $customValues->get($contact->id, collect())
                                ->firstWhere('field_id', (int) substr($mapping, 7))?->value,
                            default => $contact->{$mapping},
                        };
                        if (! is_string($value) || trim($value) === '') {
                            throw ValidationException::withMessages(['mapping' => 'Every recipient must have a value for each mapped variable.']);
                        }
                        $components[$variable['type']][] = [
                            'type' => 'text',
                            ...(! ctype_digit($variable['name']) ? ['parameter_name' => $variable['name']] : []),
                            'text' => str_contains($variable['type'], 'button:') ? rawurlencode($value) : $value,
                        ];
                    }
                    $payload = $media['header'] ? [$media['header']] : [];
                    $cards = $media['carousel'];
                    foreach ($components as $type => $parameters) {
                        if (preg_match('/^card:([0-9]+):body$/', $type, $matches)) {
                            $cards[(int) $matches[1]]['components'][] = ['type' => 'body', 'parameters' => $parameters];
                        } elseif (preg_match('/^card:([0-9]+):button:([0-9]+)$/', $type, $matches)) {
                            $cards[(int) $matches[1]]['components'][] = ['type' => 'button', 'sub_type' => 'url', 'index' => $matches[2], 'parameters' => $parameters];
                        } elseif (preg_match('/^button:([0-9]+)$/', $type, $matches)) {
                            $payload[] = ['type' => 'button', 'sub_type' => 'url', 'index' => $matches[1], 'parameters' => $parameters];
                        } else {
                            $payload[] = ['type' => $type, 'parameters' => $parameters];
                        }
                    }
                    if ($cards) {
                        $payload[] = ['type' => 'carousel', 'cards' => $cards];
                    }
                    $source = $this->takeCredit($balances);
                    $rows[] = [
                        'broadcast_id' => $id, 'contact_id' => $contact->id, 'purchase_id' => $source['purchase_id'],
                        'credit_grant_id' => $source['grant_id'],
                        'phone' => $contact->phone, 'components' => json_encode($payload, JSON_THROW_ON_ERROR),
                        'status' => 'pending', 'created_at' => now(), 'updated_at' => now(),
                    ];
                }
                DB::table('broadcast_recipients')->insert($rows);
                $recipients = DB::table('broadcast_recipients')->where('broadcast_id', $id)
                    ->whereIn('contact_id', $chunk->modelKeys())->get(['id', 'purchase_id', 'credit_grant_id']);
                $ledger = [];
                foreach ($recipients as $recipient) {
                    $ledger[] = [
                        'purchase_id' => $recipient->purchase_id,
                        'type' => $recipient->credit_grant_id === null ? 'broadcast_reserve' : 'broadcast_grant_reserve',
                        'idempotency_key' => 'broadcast:'.$recipient->id.':1:reserve',
                        'credits' => $recipient->credit_grant_id === null ? -1 : 0,
                        'created_at' => now(),
                    ];
                }
                DB::table('credit_ledger')->insert($ledger);
            }

            return $id;
        }, 3);
    }

    /** @return Builder<Contact> */
    public function audience(array $data): Builder
    {
        $selectedIds = $data['selected_contact_ids'] ?? [];
        if ($data['audience'] === 'csv') {
            if (! array_is_list($selectedIds) || count($selectedIds) > self::MaxRecipients) {
                throw ValidationException::withMessages(['audience' => 'Choose a valid CSV audience.']);
            }
            foreach ($selectedIds as $selectedId) {
                if (! is_int($selectedId) || $selectedId < 1) {
                    throw ValidationException::withMessages(['audience' => 'Choose a valid CSV audience.']);
                }
            }
            if (count($selectedIds) !== count(array_unique($selectedIds))) {
                throw ValidationException::withMessages(['audience' => 'Choose a valid CSV audience.']);
            }
        }
        if ($data['audience'] === 'custom' && (! isset($data['custom_field_id'], $data['custom_field_value'])
            || trim($data['custom_field_value']) === ''
            || ! DB::table('contact_custom_fields')->where('id', $data['custom_field_id'])->exists())) {
            throw ValidationException::withMessages(['audience' => 'Choose a valid custom field and value.']);
        }

        return Contact::query()->where('opted_in', true)
            ->when($data['audience'] === 'groups', fn ($query) => $query->whereHas('groups', fn ($query) => $query->whereIn('contact_groups.id', $data['classification_ids'])))
            ->when($data['audience'] === 'tags', fn ($query) => $query->whereHas('tags', fn ($query) => $query->whereIn('contact_tags.id', $data['classification_ids'])))
            ->when($data['audience'] === 'csv', fn ($query) => $query->whereIntegerInRaw('id', $selectedIds))
            ->when($data['audience'] === 'custom', fn ($query) => $query->whereExists(fn ($query) => $query
                ->selectRaw('1')->from('contact_custom_values')->whereColumn('contact_custom_values.contact_id', 'contacts.id')
                ->where('contact_custom_values.field_id', $data['custom_field_id'])->where('contact_custom_values.value', $data['custom_field_value'])));
    }

    /** @return array{header: ?array, carousel: array} */
    private function media(WhatsAppTemplate $template, array $data, int $userId): array
    {
        $header = null;
        $cards = [];
        foreach ($template->components as $component) {
            $type = strtoupper($component['type'] ?? '');
            if ($type === 'HEADER' && strtoupper($component['format'] ?? '') !== 'TEXT') {
                $header = $this->mediaHeader($component, 'header', $data, $userId);
            }
            if ($type !== 'CAROUSEL') {
                continue;
            }
            $templateCards = $component['cards'] ?? null;
            if (! is_array($templateCards) || ! array_is_list($templateCards) || count($templateCards) < 2 || count($templateCards) > 10 || $cards) {
                throw ValidationException::withMessages(['template_id' => 'This carousel is not supported.']);
            }
            foreach ($templateCards as $index => $card) {
                if (! is_array($card) || ! is_array($card['components'] ?? null)) {
                    throw ValidationException::withMessages(['template_id' => 'This carousel is not supported.']);
                }
                $cardHeader = null;
                foreach ($card['components'] ?? [] as $cardComponent) {
                    $cardType = strtoupper($cardComponent['type'] ?? '');
                    if ($cardType === 'HEADER') {
                        if ($cardHeader !== null) {
                            throw ValidationException::withMessages(['template_id' => 'This carousel is not supported.']);
                        }
                        $cardHeader = $this->mediaHeader($cardComponent, 'card:'.$index, $data, $userId);
                    } elseif (! in_array($cardType, ['BODY', 'BUTTONS'], true)) {
                        throw ValidationException::withMessages(['template_id' => 'This carousel is not supported.']);
                    }
                }
                if ($cardHeader === null) {
                    throw ValidationException::withMessages(['template_id' => 'Each carousel card needs a media header.']);
                }
                $cards[] = ['card_index' => $index, 'components' => [$cardHeader]];
            }
        }

        return ['header' => $header, 'carousel' => $cards];
    }

    private function mediaHeader(array $component, string $slot, array $data, int $userId): array
    {
        $type = strtolower($component['format'] ?? '');
        if (! in_array($type, $slot === 'header' ? ['image', 'video', 'document'] : ['image', 'video'], true)) {
            throw ValidationException::withMessages(['template_id' => 'This media format is not supported.']);
        }
        $source = $data['media'][$slot] ?? '';
        if (preg_match('/^asset:([1-9][0-9]*)$/', $source, $matches)) {
            $asset = DB::table('broadcast_media')->where('id', $matches[1])->where('created_by', $userId)
                ->where('request_id', $data['request_id'])->where('type', $type)->first();
            if (! $asset) {
                throw ValidationException::withMessages(['media' => 'Choose a valid uploaded file for each media slot.']);
            }
            $value = ['broadcast_asset_id' => (int) $asset->id];
        } elseif ($slot === 'header' && filter_var($source, FILTER_VALIDATE_URL) && str_starts_with(strtolower($source), 'https://')
            && ! parse_url($source, PHP_URL_USER) && ! parse_url($source, PHP_URL_PASS)) {
            $value = ['link' => $source];
        } else {
            throw ValidationException::withMessages(['media' => 'Provide a valid media file or HTTPS header URL. Carousel cards require uploaded files.']);
        }

        return ['type' => 'header', 'parameters' => [['type' => $type, $type => $value]]];
    }

    /** @return list<array{type: string, name: string}> */
    public function variables(WhatsAppTemplate $template): array
    {
        $variables = [];
        foreach ($template->components as $component) {
            $type = strtoupper($component['type'] ?? '');
            if ($type === 'HEADER' && strtoupper($component['format'] ?? '') !== 'TEXT') {
                continue;
            }
            if (in_array($type, ['HEADER', 'BODY'], true)) {
                array_push($variables, ...$this->textVariables($component['text'] ?? '', strtolower($type)));
            } elseif ($type === 'BUTTONS') {
                array_push($variables, ...$this->buttonVariables($component, ''));
            } elseif ($type === 'CAROUSEL') {
                foreach ($component['cards'] ?? [] as $index => $card) {
                    foreach ($card['components'] ?? [] as $cardComponent) {
                        $cardType = strtoupper($cardComponent['type'] ?? '');
                        if ($cardType === 'BODY') {
                            array_push($variables, ...$this->textVariables($cardComponent['text'] ?? '', 'card:'.$index.':body'));
                        } elseif ($cardType === 'BUTTONS') {
                            array_push($variables, ...$this->buttonVariables($cardComponent, 'card:'.$index.':'));
                        }
                    }
                }
            } elseif ($type !== 'FOOTER') {
                throw ValidationException::withMessages(['template_id' => 'This template has unsupported components.']);
            }
        }

        return $variables;
    }

    /** @return list<array{type: string, name: string}> */
    private function buttonVariables(array $component, string $prefix): array
    {
        $variables = [];
        foreach ($component['buttons'] ?? [] as $index => $button) {
            $url = $button['url'] ?? '';
            if (! is_string($url)) {
                throw ValidationException::withMessages(['template_id' => 'This template has unsupported variables.']);
            }
            $found = $this->textVariables($url, $prefix.'button:'.$index);
            if (($found && (strtoupper($button['type'] ?? '') !== 'URL' || count($found) !== 1))
                || (! $found && str_contains(json_encode($button, JSON_THROW_ON_ERROR), '{{'))) {
                throw ValidationException::withMessages(['template_id' => 'This template has unsupported variables.']);
            }
            array_push($variables, ...$found);
        }

        return $variables;
    }

    /** @return list<array{type: string, name: string}> */
    private function textVariables(string $text, string $type): array
    {
        preg_match_all('/\{\{([a-zA-Z_][a-zA-Z0-9_]*|[0-9]+)\}\}/', $text, $matches);
        $names = array_values(array_unique($matches[1]));
        if ($names && ctype_digit($names[0])) {
            if (count(array_filter($names, ctype_digit(...))) !== count($names)) {
                throw ValidationException::withMessages(['template_id' => 'This template has unsupported variables.']);
            }
            sort($names, SORT_NUMERIC);
            if (array_map(intval(...), $names) !== range(1, count($names))) {
                throw ValidationException::withMessages(['template_id' => 'This template has unsupported variables.']);
            }
        } elseif (array_filter($names, ctype_digit(...))) {
            throw ValidationException::withMessages(['template_id' => 'This template has unsupported variables.']);
        }
        if (str_contains(preg_replace('/\{\{([a-zA-Z_][a-zA-Z0-9_]*|[0-9]+)\}\}/', '', $text), '{{')) {
            throw ValidationException::withMessages(['template_id' => 'This template has unsupported variables.']);
        }

        return array_map(fn ($name) => ['type' => $type, 'name' => $name], $names);
    }

    public function fail(int $recipientId, string $error, ?int $expectedCycle = null, ?string $expectedStatus = null, ?int $expectedAttempt = null, ?int $actorId = null): void
    {
        DB::transaction(function () use ($recipientId, $error, $expectedCycle, $expectedStatus, $expectedAttempt, $actorId): void {
            $recipient = DB::table('broadcast_recipients')->where('id', $recipientId)->lockForUpdate()->first();
            if (! $recipient || in_array($recipient->status, ['failed', 'delivered', 'read'], true)
                || ($expectedCycle !== null && (int) $recipient->cycle !== $expectedCycle)
                || ($expectedStatus !== null && $recipient->status !== $expectedStatus)
                || ($expectedAttempt !== null && (int) $recipient->attempts !== $expectedAttempt)) {
                return;
            }
            $purchase = DB::table('billing_purchases')->where('id', $recipient->purchase_id)->lockForUpdate()->first();
            DB::table('broadcast_recipients')->where('id', $recipientId)->update(['status' => 'failed', 'error' => $error, 'updated_at' => now()]);
            app(BroadcastActivity::class)->changed($recipient, 'failed', $actorId);
            DB::table('credit_ledger')->insertOrIgnore([
                'purchase_id' => $recipient->purchase_id, 'type' => 'broadcast_refund',
                'idempotency_key' => 'broadcast:'.$recipientId.':'.$recipient->cycle.':refund', 'credits' => $recipient->credit_grant_id === null ? 1 : 0, 'created_at' => now(),
            ]);
            if ($recipient->credit_grant_id !== null && $purchase->status === 'paid') {
                DB::table('broadcast_credit_grants')->where('id', $recipient->credit_grant_id)->increment('balance');
                DB::table('credit_ledger')->insert([
                    'purchase_id' => $recipient->purchase_id, 'type' => 'broadcast_grant_refund',
                    'idempotency_key' => 'broadcast:'.$recipientId.':'.$recipient->cycle.':grant_refund', 'credits' => 0, 'created_at' => now(),
                ]);
            } elseif ($recipient->credit_grant_id === null && ($purchase->status !== 'paid' || ($purchase->expires_at && now()->gte($purchase->expires_at)))) {
                DB::table('credit_ledger')->insertOrIgnore([
                    'purchase_id' => $recipient->purchase_id, 'type' => 'broadcast_void',
                    'idempotency_key' => 'broadcast:'.$recipientId.':'.$recipient->cycle.':void', 'credits' => -1, 'created_at' => now(),
                ]);
                if ($purchase->status === 'paid') {
                    DB::table('broadcast_credit_grants')->insert([
                        'purchase_id' => $recipient->purchase_id, 'source_recipient_id' => $recipientId,
                        'source_cycle' => $recipient->cycle, 'balance' => 1, 'created_at' => now(), 'updated_at' => now(),
                    ]);
                    DB::table('credit_ledger')->insert([
                        'purchase_id' => $recipient->purchase_id, 'type' => 'broadcast_grant_create',
                        'idempotency_key' => 'broadcast:'.$recipientId.':'.$recipient->cycle.':grant_create', 'credits' => 0, 'created_at' => now(),
                    ]);
                }
            }

        }, 3);
    }

    public function retry(int $recipientId, ?int $actorId = null): void
    {
        DB::transaction(function () use ($recipientId, $actorId): void {
            $recipient = DB::table('broadcast_recipients')->where('id', $recipientId)->lockForUpdate()->first();
            abort_unless($recipient && DB::table('broadcasts')->where('id', $recipient->broadcast_id)->exists(), 404);
            if ($recipient->status !== 'failed') {
                throw ValidationException::withMessages(['retry' => 'Only confirmed failures can be retried.']);
            }
            $balances = $this->availableBalances();
            if (array_sum(array_column($balances, 'balance')) < 1) {
                throw ValidationException::withMessages(['retry' => 'There are no available credits.']);
            }
            $source = $this->takeCredit($balances);
            $cycle = $recipient->cycle + 1;
            DB::table('credit_ledger')->insert([
                'purchase_id' => $source['purchase_id'], 'type' => $source['grant_id'] === null ? 'broadcast_reserve' : 'broadcast_grant_reserve',
                'idempotency_key' => 'broadcast:'.$recipientId.':'.$cycle.':reserve', 'credits' => $source['grant_id'] === null ? -1 : 0, 'created_at' => now(),
            ]);
            DB::table('broadcast_recipients')->where('id', $recipientId)->update([
                'status' => 'pending', 'purchase_id' => $source['purchase_id'], 'credit_grant_id' => $source['grant_id'], 'cycle' => $cycle, 'message_id' => null, 'attempts' => 0,
                'next_attempt_at' => null, 'attempted_at' => null, 'error' => null, 'updated_at' => now(),
            ]);
            app(BroadcastActivity::class)->changed($recipient, 'pending', $actorId);
            DB::table('broadcasts')->where('id', $recipient->broadcast_id)->update(['completion_notified_at' => null]);
        }, 3);
    }

    /** @param array<string, mixed> $values */
    public function transition(int $recipientId, int $cycle, int $attempt, string $from, string $to, array $values = []): bool
    {
        return DB::transaction(function () use ($recipientId, $cycle, $attempt, $from, $to, $values): bool {
            $recipient = DB::table('broadcast_recipients')->where('id', $recipientId)->lockForUpdate()->first();
            if (! $recipient || $recipient->status !== $from || (int) $recipient->cycle !== $cycle || (int) $recipient->attempts !== $attempt) {
                return false;
            }
            DB::table('broadcast_recipients')->where('id', $recipientId)->update([...$values, 'status' => $to, 'updated_at' => now()]);
            app(BroadcastActivity::class)->changed($recipient, $to);

            return true;
        }, 3);
    }

    public function reviewUnexpectedFailure(int $recipientId): bool
    {
        return DB::transaction(function () use ($recipientId): bool {
            $recipient = DB::table('broadcast_recipients')->where('id', $recipientId)->lockForUpdate()->first();
            if (! $recipient || $recipient->status !== 'sending') {
                return false;
            }

            DB::table('broadcast_recipients')->where('id', $recipientId)->update([
                'status' => 'review',
                'error' => 'The send job failed before delivery could be confirmed.',
                'updated_at' => now(),
            ]);
            app(BroadcastActivity::class)->changed($recipient, 'review');

            return true;
        }, 3);
    }

    /** @return list<array{purchase_id: int, grant_id: ?int, balance: int}> */
    private function availableBalances(): array
    {
        $purchases = DB::table('billing_purchases')
            ->whereIn('status', ['paid', 'refund_pending', 'review', 'refunded'])->orderBy('id')->lockForUpdate()->get();
        $balances = [];
        foreach ($purchases as $purchase) {
            $balance = (int) DB::table('credit_ledger')->where('purchase_id', $purchase->id)->lockForUpdate()->pluck('credits')->sum();
            $spendable = $purchase->status === 'paid' && (! $purchase->expires_at || now()->lt($purchase->expires_at));
            $balances[] = ['purchase_id' => (int) $purchase->id, 'grant_id' => null,
                'balance' => $spendable ? $balance : min(0, $balance)];
            foreach (DB::table('broadcast_credit_grants')->where('purchase_id', $purchase->id)->orderBy('id')->lockForUpdate()->get() as $grant) {
                $balance = (int) $grant->balance;
                $balances[] = ['purchase_id' => (int) $purchase->id, 'grant_id' => (int) $grant->id,
                    'balance' => $purchase->status === 'paid' ? $balance : min(0, $balance)];
            }
        }

        return $balances;
    }

    /**
     * @param  list<array{purchase_id: int, grant_id: ?int, balance: int}>  $balances
     * @return array{purchase_id: int, grant_id: ?int, balance: int}
     */
    private function takeCredit(array &$balances): array
    {
        foreach ($balances as $index => $source) {
            if ($source['balance'] > 0) {
                $balances[$index]['balance']--;
                if ($source['grant_id'] !== null) {
                    DB::table('broadcast_credit_grants')->where('id', $source['grant_id'])->decrement('balance');
                }

                return $source;
            }
        }

        throw new \LogicException('No credit source is available.');
    }

    public function reconcile(string $messageId, string $phoneNumberId): void
    {
        DB::transaction(function () use ($messageId, $phoneNumberId): void {
            $recipient = DB::table('broadcast_recipients')
                ->join('broadcasts', 'broadcasts.id', '=', 'broadcast_recipients.broadcast_id')
                ->where('broadcasts.phone_number_id', $phoneNumberId)
                ->where('broadcast_recipients.message_id', $messageId)
                ->select('broadcast_recipients.*')->lockForUpdate()->first();
            if (! $recipient) {
                return;
            }
            $statuses = DB::table('whatsapp_events')->where('phone_number_id', $phoneNumberId)
                ->where('message_id', $messageId)->where('type', 'status')->lockForUpdate()->pluck('status')->all();
            if (in_array('read', $statuses, true) || in_array('delivered', $statuses, true)) {
                if ($recipient->status === 'failed') {
                    DB::table('billing_purchases')->where('id', $recipient->purchase_id)->lockForUpdate()->first();
                    $prefix = 'broadcast:'.$recipient->id.':'.$recipient->cycle;
                    DB::table('credit_ledger')->insertOrIgnore([
                        'purchase_id' => $recipient->purchase_id,
                        'type' => 'broadcast_refund_reversal', 'idempotency_key' => $prefix.':refund_reversal', 'credits' => $recipient->credit_grant_id === null ? -1 : 0, 'created_at' => now(),
                    ]);
                    if (DB::table('credit_ledger')->where('idempotency_key', $prefix.':void')->lockForUpdate()->first()) {
                        DB::table('credit_ledger')->insertOrIgnore([
                            'purchase_id' => $recipient->purchase_id,
                            'type' => 'broadcast_void_reversal', 'idempotency_key' => $prefix.':void_reversal', 'credits' => 1, 'created_at' => now(),
                        ]);
                    }
                    $returnedGrantId = $recipient->credit_grant_id !== null
                        ? (DB::table('credit_ledger')->where('idempotency_key', $prefix.':grant_refund')->lockForUpdate()->first() ? $recipient->credit_grant_id : null)
                        : DB::table('broadcast_credit_grants')->where('source_recipient_id', $recipient->id)->where('source_cycle', $recipient->cycle)->lockForUpdate()->value('id');
                    if ($returnedGrantId !== null) {
                        DB::table('broadcast_credit_grants')->where('id', $returnedGrantId)->decrement('balance');
                        DB::table('credit_ledger')->insert([
                            'purchase_id' => $recipient->purchase_id,
                            'type' => 'broadcast_grant_reversal', 'idempotency_key' => $prefix.':grant_reversal', 'credits' => 0, 'created_at' => now(),
                        ]);
                    }
                }
                $status = in_array('read', $statuses, true) ? 'read' : 'delivered';
                DB::table('broadcast_recipients')->where('id', $recipient->id)->update([
                    'status' => $status, 'error' => null, 'updated_at' => now(),
                ]);
                app(BroadcastActivity::class)->changed($recipient, $status);
            } elseif (in_array('failed', $statuses, true)) {
                $this->fail($recipient->id, 'Meta reported delivery failure.', $recipient->cycle, 'sent');
            }
        }, 3);
    }
}
