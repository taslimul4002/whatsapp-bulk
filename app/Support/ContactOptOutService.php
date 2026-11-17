<?php

namespace App\Support;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ContactOptOutService
{
    private const Keywords = ['STOP', 'UNSUBSCRIBE', 'CANCEL'];

    /**
     * @param  array<string, mixed>  $payload
     */
    public function applyWebhook(array $payload, string $businessAccountId, string $phoneNumberId): void
    {
        foreach ($payload['entry'] as $entry) {
            if ($entry['id'] !== $businessAccountId) {
                continue;
            }

            foreach ($entry['changes'] as $change) {
                if ($change['field'] !== 'messages'
                    || ($change['value']['metadata']['phone_number_id'] ?? null) !== $phoneNumberId) {
                    continue;
                }

                foreach ($change['value']['messages'] ?? [] as $message) {
                    $this->applyIncoming($message);
                }
            }
        }
    }

    /**
     * @param  array<string, mixed>  $message
     */
    public function applyIncoming(array $message): void
    {
        $body = $message['text']['body'] ?? null;
        $phone = $message['from'] ?? null;
        if (($message['type'] ?? null) !== 'text' || ! is_string($body)
            || ! in_array(mb_strtoupper(trim($body)), self::Keywords, true)
            || ! is_string($phone) || ! preg_match('/^[1-9][0-9]{0,14}$/', $phone)) {
            return;
        }

        $phone = '+'.$phone;
        $timestamp = $message['timestamp'] ?? null;
        $occurredAt = is_string($timestamp) && preg_match('/^[0-9]{1,10}$/', $timestamp) && (int) $timestamp > 0
            ? Carbon::createFromTimestampUTC(min((int) $timestamp, now()->timestamp))
            : now();

        DB::transaction(function () use ($phone, $occurredAt): void {
            $now = now();
            DB::table('contact_opt_outs')->insertOrIgnore([
                'phone' => $phone,
                'opted_out_at' => $occurredAt,
                'opted_in_at' => null,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            $optOut = DB::table('contact_opt_outs')->where('phone', $phone)->lockForUpdate()->first();
            if ($optOut->opted_in_at !== null && Carbon::parse($optOut->opted_in_at)->gt($occurredAt)) {
                return;
            }

            $lastOptOutAt = Carbon::parse($optOut->opted_out_at);
            DB::table('contact_opt_outs')->where('phone', $phone)->update([
                'opted_out_at' => $lastOptOutAt->gt($occurredAt) ? $optOut->opted_out_at : $occurredAt,
                'opted_in_at' => null,
                'updated_at' => $now,
            ]);
            DB::table('contacts')->where('phone', $phone)->update([
                'opted_in' => false,
                'updated_at' => $now,
            ]);
        }, 3);
    }

    public function recordConsent(string $phone, bool $isAdmin, string $errorKey = 'opted_in'): void
    {
        $optOut = DB::table('contact_opt_outs')->where('phone', $phone)->lockForUpdate()->first();
        if (! $optOut || $optOut->opted_in_at !== null) {
            return;
        }
        if (! $isAdmin) {
            throw ValidationException::withMessages([
                $errorKey => 'contacts.opt_out_requires_admin',
            ]);
        }

        DB::table('contact_opt_outs')->where('phone', $phone)->update([
            'opted_in_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
