<?php

namespace aniNya\I18n\Service\Engine;

use aniNya\I18n\Service\LanguageNames;

use Flarum\Settings\SettingsRepositoryInterface;
use GuzzleHttp\Client;
use Throwable;

class BaiduTranslate implements EngineInterface
{
    protected Client $client;

    private const LANG_MAP = [
        'zh-Hans' => 'zh',
        'zh-CN'   => 'zh',
        'zh-Hant' => 'cht',
        'zh-TW'   => 'cht',
        'zh'      => 'zh',
        'ja'      => 'jp',
        'ko'      => 'kor',
        'en'      => 'en',
        'fr'      => 'fra',
        'es'      => 'spa',
        'es-ES'   => 'spa',
        'de'      => 'de',
        'ru'      => 'ru',
        'pt'      => 'pt',
        'pt-BR'   => 'pt',
        'it'      => 'it',
        'nl'      => 'nl',
        'pl'      => 'pl',
        'th'      => 'th',
        'ar'      => 'ara',
        'el'      => 'el',
        'cs'      => 'cs',
        'da'      => 'dan',
        'fi'      => 'fin',
        'hu'      => 'hu',
        'ro'      => 'rom',
        'sv'      => 'swe',
        'bg'      => 'bul',
        'sl'      => 'slo',
        'vi'      => 'vie',
        'id'      => 'id',
        'uk'      => 'ukr',
    ];

    public function __construct(protected SettingsRepositoryInterface $settings)
    {
        $this->client = new Client([
            'base_uri' => 'https://fanyi-api.baidu.com/',
            'timeout' => 30,
            'connect_timeout' => 10,
        ]);
    }

    public function translate(string $text, string $targetLang, string $sourceLang = 'auto'): ?string
    {
        $appid = trim((string) ($this->settings->get('ani-nya-i18n.baidu_appid') ?? ''));
        $secret = trim((string) ($this->settings->get('ani-nya-i18n.baidu_secret') ?? ''));

        if ($appid === '' || $secret === '') {
            throw new EngineException('Baidu Translate App ID or Secret Key is not configured.');
        }

        $baseTarget = LanguageNames::providerCode($targetLang);
        $baiduTo = self::LANG_MAP[$targetLang] ?? self::LANG_MAP[$baseTarget] ?? $baseTarget;
        $baseSource = LanguageNames::providerCode($sourceLang);
        $baiduFrom = $sourceLang === 'auto' ? 'auto' : (self::LANG_MAP[$sourceLang] ?? self::LANG_MAP[$baseSource] ?? $baseSource);

        $salt = (string) random_int(10000, 99999);
        $sign = md5($appid . $text . $salt . $secret);

        try {
            $response = $this->client->post('api/trans/vip/translate', [
                'form_params' => [
                    'q' => $text,
                    'from' => $baiduFrom,
                    'to' => $baiduTo,
                    'appid' => $appid,
                    'salt' => $salt,
                    'sign' => $sign,
                ],
            ]);

            $body = json_decode((string) $response->getBody(), true);

            if (is_array($body) && !empty($body['error_code'])) {
                throw new \RuntimeException(
                    'Baidu API error ' . $body['error_code'] . ': ' . ($body['error_msg'] ?? 'Unknown error')
                );
            }

            $translated = is_array($body) ? ($body['trans_result'][0]['dst'] ?? null) : null;
            if (!is_string($translated) || trim($translated) === '') {
                throw new \RuntimeException('Baidu returned an empty translation.');
            }

            return $translated;
        } catch (Throwable $e) {
            throw EngineException::wrap('Baidu Translate', $e);
        }
    }


    public function getName(): string
    {
        return 'baidu';
    }
}
