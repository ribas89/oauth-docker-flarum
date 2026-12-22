<?php

namespace aniNya\I18n\Service\Engine;

use aniNya\I18n\Service\LanguageNames;

use Flarum\Settings\SettingsRepositoryInterface;
use GuzzleHttp\Client;
use Throwable;

class YandexTranslate implements EngineInterface
{
    protected Client $client;

    public function __construct(protected SettingsRepositoryInterface $settings)
    {
        $apiKey = trim((string) ($this->settings->get('ani-nya-i18n.yandex_key') ?? ''));

        $this->client = new Client([
            'base_uri' => 'https://translate.api.cloud.yandex.net/',
            'headers' => [
                'Authorization' => 'Api-Key ' . $apiKey,
                'Content-Type' => 'application/json',
            ],
            'timeout' => 30,
            'connect_timeout' => 10,
        ]);
    }

    public function translate(string $text, string $targetLang, string $sourceLang = 'auto'): ?string
    {
        $apiKey = trim((string) ($this->settings->get('ani-nya-i18n.yandex_key') ?? ''));
        if ($apiKey === '') {
            throw new EngineException('Yandex Translate API key is not configured.');
        }

        try {
            $payload = [
                'targetLanguageCode' => LanguageNames::providerCode($targetLang),
                'texts' => [$text],
            ];


            if ($sourceLang !== 'auto') {
                $payload['sourceLanguageCode'] = LanguageNames::providerCode($sourceLang);
            }

            $response = $this->client->post('translate/v2/translate', [
                'json' => $payload,
            ]);

            $body = json_decode((string) $response->getBody(), true);
            $translated = is_array($body) ? ($body['translations'][0]['text'] ?? null) : null;

            if (!is_string($translated) || trim($translated) === '') {
                $message = is_array($body) ? ($body['message'] ?? 'Yandex returned an empty translation.') : 'Yandex returned invalid JSON.';
                throw new \RuntimeException((string) $message);
            }

            return $translated;
        } catch (Throwable $e) {
            throw EngineException::wrap('Yandex Translate', $e);
        }
    }


    public function getName(): string
    {
        return 'yandex';
    }
}
