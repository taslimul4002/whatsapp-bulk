<?php

namespace App\Support;

use App\Models\WhatsAppAccount;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class BroadcastMedia
{
    public function prepare(array $components, object $broadcast, WhatsAppAccount $account): ?array
    {
        foreach ($components as $key => $value) {
            if ($key === 'broadcast_asset_id') {
                $id = $this->upload((int) $value, $broadcast, $account);

                return $id === null ? null : ['id' => $id];
            }
            if (is_array($value)) {
                $prepared = $this->prepare($value, $broadcast, $account);
                if ($prepared === null) {
                    return null;
                }
                $components[$key] = $prepared;
            }
        }

        return $components;
    }

    private function upload(int $id, object $broadcast, WhatsAppAccount $account): ?string
    {
        $token = (string) Str::uuid();
        $claim = DB::transaction(function () use ($id, $broadcast, $account, $token): array {
            $asset = DB::table('broadcast_media')->where('id', $id)->where('request_id', $broadcast->request_id)
                ->where('created_by', $broadcast->created_by)->lockForUpdate()->first();
            if (! $asset) {
                throw ValidationException::withMessages(['media' => 'Broadcast media is unavailable.']);
            }
            if ($asset->meta_id && $asset->phone_number_id === $account->phone_number_id && $asset->uploaded_at
                && Carbon::parse($asset->uploaded_at)->gt(now()->subDays(29))) {
                return ['id' => $asset->meta_id];
            }
            if ($asset->upload_token && $asset->uploading_at && Carbon::parse($asset->uploading_at)->gt(now()->subMinutes(2))) {
                return [];
            }
            DB::table('broadcast_media')->where('id', $id)->update([
                'upload_token' => $token, 'uploading_at' => now(), 'updated_at' => now(),
            ]);

            return ['asset' => $asset];
        }, 3);
        if (isset($claim['id'])) {
            return $claim['id'];
        }
        if (! isset($claim['asset'])) {
            return null;
        }
        $asset = $claim['asset'];
        try {
            $stream = Storage::disk('local')->readStream($asset->path);
            if (! is_resource($stream)) {
                throw ValidationException::withMessages(['media' => 'Broadcast media could not be read.']);
            }
            try {
                $response = Http::withToken($account->access_token)->connectTimeout(5)->timeout(25)
                    ->attach('file', $stream, $asset->filename, ['Content-Type' => $asset->mime])
                    ->post("https://graph.facebook.com/{$account->api_version}/{$account->phone_number_id}/media", [
                        'messaging_product' => 'whatsapp', 'type' => $asset->mime,
                    ]);
            } catch (ConnectionException $exception) {
                report($exception);
                throw ValidationException::withMessages(['media' => 'Broadcast media upload could not be confirmed.']);
            } finally {
                fclose($stream);
            }
            $mediaId = $response->json('id');
            if (! $response->successful() || ! is_string($mediaId) || ! preg_match('/^[0-9]{1,64}$/', $mediaId)) {
                throw ValidationException::withMessages(['media' => 'WhatsApp rejected the broadcast media upload.']);
            }
            $updated = DB::table('broadcast_media')->where('id', $id)->where('upload_token', $token)->update([
                'meta_id' => $mediaId, 'phone_number_id' => $account->phone_number_id,
                'uploaded_at' => now(), 'updated_at' => now(),
            ]);
            if ($updated !== 1) {
                throw ValidationException::withMessages(['media' => 'Broadcast media upload could not be confirmed.']);
            }

            return null;
        } finally {
            DB::table('broadcast_media')->where('id', $id)->where('upload_token', $token)
                ->update(['upload_token' => null, 'uploading_at' => null, 'updated_at' => now()]);
        }
    }
}
