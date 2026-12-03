<?php

namespace App\Services;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;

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

    public function sendText(string $phone, string $text, bool $withDelay = true): bool
    {
        $baseUrl = rtrim((string) config('services.waha.base_url'), '/');
        $session = config('services.waha.session', 'default');

        if ($baseUrl === '' || trim($phone) === '') {
            return false;
        }

        $chatId = $this->normalizeChatId($phone);

        if ($withDelay && ! app()->runningUnitTests()) {
            $this->client()->post("{$baseUrl}/api/startTyping", [
                'session' => $session,
                'chatId' => $chatId,
            ]);

            usleep(random_int(2_000_000, 5_000_000));

            $this->client()->post("{$baseUrl}/api/stopTyping", [
                'session' => $session,
                'chatId' => $chatId,
            ]);
        }

        $response = $this->client()->post("{$baseUrl}/api/sendText", [
            'session' => $session,
            'chatId' => $chatId,
            'text' => $text,
        ]);

        return $response->successful();
    }

    private function client(): PendingRequest
    {
        $client = Http::timeout(15)->acceptJson();
        $apiKey = config('services.waha.api_key');

        if (! empty($apiKey)) {
            $client = $client->withHeaders(['X-Api-Key' => $apiKey]);
        }

        return $client;
    }
}
