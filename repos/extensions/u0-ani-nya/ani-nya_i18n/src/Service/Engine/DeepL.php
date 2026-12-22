<?php

namespace aniNya\I18n\Service\Engine;

use aniNya\I18n\Service\LanguageNames;

use Flarum\Settings\SettingsRepositoryInterface;
use GuzzleHttp\Client;
use Throwable;

class DeepL implements EngineInterface
{
    protected Client $client;

    private const LANG_MAP = [
        'zh-Hans' => 'ZH',
        'zh-Hant' => 'ZH',
        'zh'      => 'ZH',
        'ja'      => 'JA',
        'ko'      => 'KO',
        'en'      => 'EN',
        'de'      => 'DE',
        'fr'      => 'FR',
        'es'      => 'ES',
        'es-ES'   => 'ES',
        'pt'      => 'PT-PT',
        'pt-BR'   => 'PT-BR',
        'ru'      => 'RU',
        'it'      => 'IT',
        'nl'      => 'NL',
        'pl'      => 'PL',
    ];

    public function __construct(protected SettingsRepositoryInterface $settings)
    {
        $apiKey = trim((string) ($this->settings->get('ani-nya-i18n.deepl_key') ?? ''));
        $baseUrl = str_ends_with($apiKey, ':fx')
            ? 'https://api-free.deepl.com'
            : 'https://api.deepl.com';

        $this->client = new Client([
            'base_uri' => $baseUrl . '/',
            'headers' => [
                'Authorization' => 'DeepL-Auth-Key ' . $apiKey,
                'Content-Type' => 'application/json',
            ],
            'timeout' => 30,
            'connect_timeout' => 10,
        ]);
    }

    public function translate(string $text, string $targetLang, string $sourceLang = 'auto'): ?string
    {
        $apiKey = trim((string) ($this->settings->get('ani-nya-i18n.deepl_key') ?? ''));
        if ($apiKey === '') {
            throw new EngineException('DeepL API key is not configured.');
        }

        $deeplTarget = self::LANG_MAP[$targetLang]
            ?? self::LANG_MAP[LanguageNames::providerCode($targetLang)]
            ?? strtoupper(LanguageNames::providerCode($targetLang));

        $payload = [
            'text' => [$text],
            'target_lang' => $deeplTarget,
        ];

        if ($sourceLang !== 'auto') {
            $payload['source_lang'] = strtoupper(LanguageNames::providerCode($sourceLang));
        }

        try {
            $response = $this->client->post('v2/translate', [
                'json' => $payload,
            ]);

            $body = json_decode((string) $response->getBody(), true);
            $translated = is_array($body) ? ($body['translations'][0]['text'] ?? null) : null;

            if (!is_string($translated) || trim($translated) === '') {
                $message = is_array($body) ? ($body['message'] ?? 'DeepL returned an empty translation.') : 'DeepL returned invalid JSON.';
                throw new \RuntimeException((string) $message);
            }

            return $translated;
        } catch (Throwable $e) {
            throw EngineException::wrap('DeepL', $e);
        }
    }


    public function getName(): string
    {
        return 'deepl';
    }
}
