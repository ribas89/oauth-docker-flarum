<?php

namespace aniNya\I18n\Service;

use LanguageDetection\Language;
use Throwable;

/** Local, conservative language identification; never calls a translation provider. */
final class SourceLanguage
{
    private static array $memo = [];
    private static ?Language $detector = null;

    public static function detect(string $text): ?string
    {
        $text = preg_replace('~<blockquote\b[^>]*>.*?</blockquote\s*>~isu', ' ', $text) ?? $text;
        [$plain, $protected] = ContentProtector::extract($text);
        $plain = str_replace(array_keys($protected), ' ', $plain);
        $plain = html_entity_decode($plain, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $plain = trim(preg_replace('/\s+/u', ' ', $plain) ?? $plain);
        // A short name, command or multilingual fragment is not reliable evidence.
        if (preg_match_all('/\p{L}/u', $plain) < 12) {
            return null;
        }
        // Bound CPU usage for very long posts; retain text across the sample.
        $plain = preg_match('/^.{1,2000}/us', $plain, $sample) ? $sample[0] : $plain;
        $key = hash('sha256', $plain);
        if (array_key_exists($key, self::$memo)) {
            return self::$memo[$key];
        }
        $language = null;
        try {
            // Compare against all supported languages, not just installed locales.
            $scores = (self::$detector ??= new Language())->detect($plain)->limit(0, 2)->close();
            $codes = array_keys($scores);
            $values = array_values($scores);
            // These are relative n-gram scores, not calibrated probabilities.
            if (count($values) >= 2 && $values[0] >= 0.45 && $values[0] - $values[1] >= 0.04) {
                $language = (string) $codes[0];
            }
        } catch (Throwable $e) {
            // Detection failure must never prevent rendering or ordinary translation.
            $language = null;
        }
        if (count(self::$memo) >= 128) self::$memo = [];
        return self::$memo[$key] = $language;
    }

    public static function detectPost($post, $request): string
    {
        try {
            return self::detect((string) $post->formatContent($request)) ?? '';
        } catch (Throwable $e) {
            // Never break Flarum's normal post serialization if rendering fails.
            return '';
        }
    }

    public static function comparisonCode(string $locale): string
    {
        $locale = strtolower(str_replace('_', '-', trim($locale)));
        if (preg_match('/^zh-(?:hans|cn|sg)(?:-|$)/', $locale)) return 'zh-hans';
        if (preg_match('/^zh-(?:hant|tw|hk|mo)(?:-|$)/', $locale)) return 'zh-hant';
        return explode('-', $locale)[0];
    }

    public static function same(?string $source, string $target): bool
    {
        return $source !== null && $source !== '' && $source !== 'auto'
            && self::comparisonCode($source) === self::comparisonCode($target);
    }

    public static function matches(string $text, string $target): bool
    {
        return self::same(self::detect($text), $target);
    }
}
