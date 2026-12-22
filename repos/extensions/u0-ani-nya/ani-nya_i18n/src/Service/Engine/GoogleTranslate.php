<?php

namespace aniNya\I18n\Service\Engine;

use aniNya\I18n\Service\LanguageNames;

use Flarum\Settings\SettingsRepositoryInterface;
use GuzzleHttp\Client;
use Throwable;

class GoogleTranslate implements EngineInterface
{
    protected Client $client;
    protected string $apiKey;

    public function __construct(protected SettingsRepositoryInterface $settings)
    {
        $this->apiKey = trim((string) $this->settings->get('ani-nya-i18n.google_key'));

        $this->client = new Client([
            'base_uri' => 'https://translation.googleapis.com/',
            'timeout' => 30,
            'connect_timeout' => 10,
        ]);
    }

    public function translate(string $text, string $targetLang, string $sourceLang = 'auto'): ?string
    {
        if ($this->apiKey === '') {
            throw new EngineException('Google Cloud Translate API key is not configured.');
        }

        try {
            $payload = [
                'q' => $text,
                'target' => LanguageNames::googleCode($targetLang),
                'format' => 'text',
            ];


            if ($sourceLang !== 'auto') {
                $payload['source'] = LanguageNames::googleCode($sourceLang);
            }

            $response = $this->client->post('language/translate/v2', [
                'query' => ['key' => $this->apiKey],
                'json' => $payload,
            ]);

            $body = json_decode((string) $response->getBody(), true);
            $translated = is_array($body) ? ($body['data']['translations'][0]['translatedText'] ?? null) : null;

            if (!is_string($translated) || trim($translated) === '') {
                $message = is_array($body) ? ($body['error']['message'] ?? 'Google returned an empty translation.') : 'Google returned invalid JSON.';
                throw new \RuntimeException((string) $message);
            }

            return html_entity_decode($translated, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        } catch (Throwable $e) {
            throw EngineException::wrap('Google Cloud Translate', $e);
        }
    }


    public function getName(): string
    {
        return 'google';
    }
}
