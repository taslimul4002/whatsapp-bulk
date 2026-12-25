<?php

namespace App\Support;

use App\Models\WhatsAppAccount;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

class WhatsAppTemplateClient
{
    public function uploadImage(WhatsAppAccount $account, UploadedFile $file): string
    {
        $mime = $file->getMimeType();
        $name = $mime === 'image/png' ? 'template.png' : 'template.jpg';
        $base = "https://graph.facebook.com/{$account->api_version}";

        try {
            $session = Http::withToken($account->access_token, 'OAuth')->connectTimeout(5)->timeout(20)
                ->withOptions(['allow_redirects' => false])
                ->withQueryParameters(['file_name' => $name, 'file_length' => $file->getSize(), 'file_type' => $mime])
                ->post("{$base}/app/uploads");
            $sessionId = $session->json('id');
            if (! $session->successful() || ! is_string($sessionId)
                || ! preg_match('~\A(upload:[a-zA-Z0-9+/_=-]{1,2048})(\?sig=[a-zA-Z0-9_-]{1,512})?\z~', $sessionId, $matches)) {
                Log::warning('Meta template image upload session failed.', ['status' => $session->status()]);
                throw ValidationException::withMessages(['file' => 'templates.image_upload_failed']);
            }

            $path = 'upload:'.rawurlencode(substr($matches[1], strlen('upload:'))).($matches[2] ?? '');
            $response = Http::withToken($account->access_token, 'OAuth')->connectTimeout(5)->timeout(60)
                ->withOptions(['allow_redirects' => false])
                ->withHeaders(['file_offset' => '0'])
                ->withBody($file->get(), $mime)
                ->post("{$base}/{$path}");
        } catch (ConnectionException $exception) {
            Log::warning('Meta template image upload could not reach Meta.');
            throw ValidationException::withMessages(['file' => 'templates.image_upload_failed']);
        }

        $handle = $response->json('h');
        if (! $response->successful() || ! is_string($handle) || $handle === '' || mb_strlen($handle) > 4096) {
            Log::warning('Meta template image upload failed.', ['status' => $response->status()]);
            throw ValidationException::withMessages(['file' => 'templates.image_upload_failed']);
        }

        return $handle;
    }

    public function request(WhatsAppAccount $account, string $method, array $data = []): Response
    {
        return Http::withToken($account->access_token)->connectTimeout(5)->timeout(20)
            ->$method("https://graph.facebook.com/{$account->api_version}/{$account->business_account_id}/message_templates", $data);
    }

    public function all(WhatsAppAccount $account): array
    {
        $items = [];
        $cursor = null;
        $seen = [];
        for ($page = 0; $page < 100; $page++) {
            $query = ['fields' => 'id,name,language,category,status,components,rejected_reason', 'limit' => 100];
            if ($cursor !== null) {
                $query['after'] = $cursor;
            }
            try {
                $response = $this->request($account, 'get', $query);
            } catch (ConnectionException $exception) {
                Log::warning('Template synchronization could not reach Meta.');
                throw ValidationException::withMessages(['meta' => 'templates.unreachable']);
            }
            if (! $response->successful() || ! is_array($response->json('data'))) {
                Log::warning('Template synchronization failed.', ['status' => $response->status()]);
                throw ValidationException::withMessages(['meta' => 'templates.sync_failed']);
            }
            foreach ($response->json('data') as $item) {
                if (! is_array($item) || ! isset($item['id'], $item['name'], $item['language'], $item['category'], $item['status'], $item['components'])
                    || ! preg_match('/^[0-9]{1,64}$/', (string) $item['id']) || ! is_string($item['name']) || mb_strlen($item['name']) > 128
                    || ! is_string($item['language']) || mb_strlen($item['language']) > 32 || ! is_string($item['category']) || mb_strlen($item['category']) > 32
                    || ! is_string($item['status']) || mb_strlen($item['status']) > 64 || ! is_array($item['components'])) {
                    Log::warning('Meta returned an invalid template.');
                    throw ValidationException::withMessages(['meta' => 'templates.sync_failed']);
                }
                $items[] = $item;
            }
            if (! $response->json('paging.next')) {
                return $items;
            }
            $cursor = $response->json('paging.cursors.after');
            if (! is_string($cursor) || $cursor === '' || isset($seen[$cursor])) {
                break;
            }
            $seen[$cursor] = true;
        }
        Log::warning('Meta template pagination was incomplete.');
        throw ValidationException::withMessages(['meta' => 'templates.sync_failed']);
    }
}
