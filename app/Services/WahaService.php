<?php

namespace App\Services;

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

    public function sendText(string $phone, string $text): bool
    {
        $baseUrl = rtrim((string) config('services.waha.base_url'), '/');
        $apiKey = config('services.waha.api_key');
        $session = config('services.waha.session', 'default');

        if ($baseUrl === '' || trim($phone) === '') {
            return false;
        }

        $client = Http::timeout(10)->acceptJson();
        if (! empty($apiKey)) {
            $client = $client->withHeaders(['X-Api-Key' => $apiKey]);
        }

        $response = $client->post("{$baseUrl}/api/sendText", [
            'session' => $session,
            'chatId' => $this->normalizeChatId($phone),
            'text' => $text,
        ]);

        return $response->successful();
    }
}
