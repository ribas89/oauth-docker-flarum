<?php

namespace aniNya\I18n\Service;

class LanguageNames
{
    private const NAMES = [
        'ar' => 'Arabic',
        'bg' => 'Bulgarian',
        'bn' => 'Bengali',
        'ca' => 'Catalan',
        'cs' => 'Czech',
        'da' => 'Danish',
        'de' => 'German',
        'el' => 'Greek',
        'en' => 'English',
        'es' => 'Spanish',
        'es-419' => 'Latin American Spanish',
        'et' => 'Estonian',
        'fa' => 'Persian',
        'fi' => 'Finnish',
        'fr' => 'French',
        'he' => 'Hebrew',
        'hi' => 'Hindi',
        'hr' => 'Croatian',
        'hu' => 'Hungarian',
        'id' => 'Indonesian',
        'it' => 'Italian',
        'ja' => 'Japanese',
        'ko' => 'Korean',
        'lt' => 'Lithuanian',
        'lv' => 'Latvian',
        'ms' => 'Malay',
        'nl' => 'Dutch',
        'no' => 'Norwegian',
        'pl' => 'Polish',
        'pt' => 'Portuguese',
        'pt-br' => 'Brazilian Portuguese',
        'pt-pt' => 'European Portuguese',
        'ro' => 'Romanian',
        'ru' => 'Russian',
        'sk' => 'Slovak',
        'sl' => 'Slovenian',
        'sr' => 'Serbian',
        'sv' => 'Swedish',
        'th' => 'Thai',
        'tr' => 'Turkish',
        'uk' => 'Ukrainian',
        'ur' => 'Urdu',
        'vi' => 'Vietnamese',
        'zh' => 'Chinese',
        'zh-cn' => 'Simplified Chinese',
        'zh-hans' => 'Simplified Chinese',
        'zh-tw' => 'Traditional Chinese',
        'zh-hant' => 'Traditional Chinese',
    ];

    public static function displayName(string $locale): string
    {
        $normalized = strtolower(str_replace('_', '-', trim($locale)));

        if (isset(self::NAMES[$normalized])) {
            return self::NAMES[$normalized];
        }

        $base = explode('-', $normalized)[0];
        if (isset(self::NAMES[$base])) {
            return self::NAMES[$base];
        }

        // Use ICU when available so language packs outside the built-in map
        // still get a human-readable target language in the OpenAI prompt.
        if (class_exists(\Locale::class)) {
            $displayName = \Locale::getDisplayName($locale, 'en');
            if (is_string($displayName) && $displayName !== '') {
                return $displayName;
            }
        }

        return $locale;
    }

    /**
     * Most translation APIs expect language codes rather than regional Flarum
     * locale identifiers. Keep regional distinctions where a provider supports
     * them and normalize the rest to their base language.
     */
    public static function providerCode(string $locale): string
    {
        $normalized = str_replace('_', '-', trim($locale));

        return match (strtolower($normalized)) {
            'zh-hans', 'zh-hant', 'zh-cn', 'zh-tw' => 'zh',
            'pt-br' => 'pt',
            'es-es' => 'es',
            default => strtolower(explode('-', $normalized)[0]),
        };
    }

    public static function googleCode(string $locale): string
    {
        $normalized = strtolower(str_replace('_', '-', trim($locale)));

        return match ($normalized) {
            'zh-hans', 'zh-cn' => 'zh-CN',
            'zh-hant', 'zh-tw' => 'zh-TW',
            default => self::providerCode($locale),
        };
    }
}
