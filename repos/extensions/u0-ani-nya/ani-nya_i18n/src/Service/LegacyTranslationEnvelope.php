<?php

namespace aniNya\I18n\Service;

/**
 * Extracts translated text from metadata envelopes written by older builds.
 * Source-language metadata is intentionally ignored and is never persisted.
 */
class LegacyTranslationEnvelope
{
    public static function extract(string $content): ?string
    {
        $raw = trim($content);
        if ($raw === '') {
            return null;
        }

        $candidate = preg_replace('/^\xEF\xBB\xBF/', '', $raw) ?? $raw;
        if (preg_match('/^\s*```(?:json)?\s*(.*?)\s*```\s*$/is', $candidate, $fence)) {
            $candidate = trim($fence[1]);
        }

        $decoded = json_decode($candidate, true);
        if (is_string($decoded) && $decoded !== $candidate) {
            return self::extract($decoded);
        }

        if (is_array($decoded)) {
            $translation = self::findTranslation($decoded);
            if ($translation !== null) {
                return $translation;
            }
        }

        // Compatibility with older gateways that emitted literal newlines
        // inside an otherwise recognizable JSON translation field.
        if (
            preg_match('/"source_language"\s*:/i', $candidate)
            && preg_match('/"translation"\s*:\s*"((?:\\\\.|[^"\\\\])*)"/s', $candidate, $match)
        ) {
            $encoded = str_replace(
                ["\r", "\n", "\t"],
                ["\\r", "\\n", "\\t"],
                $match[1]
            );
            $translation = json_decode('"' . $encoded . '"');
            if (is_string($translation) && trim($translation) !== '') {
                return trim($translation);
            }
        }

        return null;
    }

    /** @param array<string, mixed> $data */
    private static function findTranslation(array $data): ?string
    {
        if (
            isset($data['translation'])
            && is_string($data['translation'])
            && (array_key_exists('source_language', $data) || array_key_exists('source_lang', $data))
        ) {
            $translation = trim($data['translation']);
            return $translation !== '' ? $translation : null;
        }

        foreach (['data', 'result', 'output'] as $key) {
            if (isset($data[$key]) && is_array($data[$key])) {
                $translation = self::findTranslation($data[$key]);
                if ($translation !== null) {
                    return $translation;
                }
            }
        }

        return null;
    }
}
