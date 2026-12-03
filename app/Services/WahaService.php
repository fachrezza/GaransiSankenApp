<?php

namespace App\Services;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

class WahaService
{
    public function normalizeChatId(string $phone): string
    {
        $digits = preg_replace('/\D+/', '', $phone) ?? '';

        if (str_starts_with($digits, '0')) {
            $digits = '62'.substr($digits, 1);
        }

        return "{$digits}@c.us";
    }

    /**
     * @return array{sent: bool, error: ?string}
     */
    public function sendText(string $phone, string $text, bool $withDelay = true): array
    {
        $baseUrl = rtrim((string) config('services.waha.base_url'), '/');
        $session = config('services.waha.session', 'default');

        if ($baseUrl === '' || trim($phone) === '') {
            return ['sent' => false, 'error' => 'WAHA_BASE_URL atau nomor tujuan kosong'];
        }

        $chatId = $this->normalizeChatId($phone);

        try {
            if ($withDelay && ! app()->runningUnitTests()) {
                $this->client(3)->post("{$baseUrl}/api/startTyping", [
                    'session' => $session,
                    'chatId' => $chatId,
                ]);

                usleep(random_int(2_000_000, 5_000_000));

                $this->client(3)->post("{$baseUrl}/api/stopTyping", [
                    'session' => $session,
                    'chatId' => $chatId,
                ]);
            }

            $response = $this->client(10)->post("{$baseUrl}/api/sendText", [
                'session' => $session,
                'chatId' => $chatId,
                'text' => $text,
            ]);

            if ($response->successful()) {
                return ['sent' => true, 'error' => null];
            }

            $error = "HTTP {$response->status()}: ".substr($response->body(), 0, 200);
            Log::warning('WAHA sendText failed', ['chatId' => $chatId, 'error' => $error]);

            return ['sent' => false, 'error' => $error];
        } catch (Throwable $e) {
            Log::warning('WAHA sendText exception', ['chatId' => $chatId, 'error' => $e->getMessage()]);

            return ['sent' => false, 'error' => $e->getMessage()];
        }
    }

    private function client(int $timeout = 10): PendingRequest
    {
        $client = Http::timeout($timeout)->acceptJson();
        $apiKey = config('services.waha.api_key');

        if (! empty($apiKey)) {
            $client = $client->withHeaders(['X-Api-Key' => $apiKey]);
        }

        return $client;
    }
}
