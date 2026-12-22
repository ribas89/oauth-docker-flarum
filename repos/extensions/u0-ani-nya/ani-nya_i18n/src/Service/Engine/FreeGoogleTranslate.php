<?php

namespace aniNya\I18n\Service\Engine;

use aniNya\I18n\Service\LanguageNames;

use Flarum\Settings\SettingsRepositoryInterface;
use GuzzleHttp\Client;
use Throwable;

class FreeGoogleTranslate implements EngineInterface
{
    protected Client $client;

    public function __construct(protected SettingsRepositoryInterface $settings)
    {
        $this->client = new Client([
            'timeout' => 30,
            'connect_timeout' => 10,
        ]);
    }

    public function translate(string $text, string $targetLang, string $sourceLang = 'auto'): ?string
    {
        try {
            $source = $sourceLang === 'auto' ? 'auto' : LanguageNames::googleCode($sourceLang);
            $target = LanguageNames::googleCode($targetLang);

            $response = $this->client->get('https://translate.googleapis.com/translate_a/single', [
                'query' => [
                    'client' => 'gtx',
                    'sl' => $source,
                    'tl' => $target,
                    'dt' => 't',
                    'q' => $text,
                ],
            ]);

            $body = json_decode((string) $response->getBody(), true);

            if (!is_array($body) || empty($body[0])) {
                throw new \RuntimeException('Google returned an empty or invalid response.');
            }


            $translated = '';
            foreach ($body[0] as $segment) {
                if (!empty($segment[0])) {
                    $translated .= $segment[0];
                }
            }

            if (trim($translated) === '') {
                throw new \RuntimeException('Google returned an empty translation.');
            }

            return $translated;
        } catch (Throwable $e) {
            throw EngineException::wrap('Free Google Translate', $e);
        }
    }


    public function getName(): string
    {
        return 'free_google';
    }
}
