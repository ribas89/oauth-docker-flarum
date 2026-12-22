<?php

namespace aniNya\I18n\Service;

/**
 * Safely unwrap the optional language metadata envelope returned by AI engines.
 *
 * Some OpenAI-compatible gateways return valid JSON, while others return the
 * same object with Markdown fences or unescaped line breaks. This normalizer
 * prevents the metadata envelope from ever being stored or rendered as post
 * content.
 */
class TranslationPayload
{
    /**
     * @return array{translation: string, source_language: ?string, wrapped: bool}
     */
    public static function unwrap(string $content): array
    {
        $raw = trim($content);

        if ($raw === '') {
            return [
                'translation' => '',
                'source_language' => null,
                'wrapped' => false,
            ];
        }

        $candidate = preg_replace('/^\xEF\xBB\xBF/', '', $raw) ?? $raw;

        if (preg_match('/^\s*```(?:json)?\s*(.*?)\s*```\s*$/is', $candidate, $fence)) {
            $candidate = trim($fence[1]);
        }

        $decoded = json_decode($candidate, true);

        // A few gateways JSON-encode the content string one extra time.
        if (is_string($decoded) && $decoded !== $candidate) {
            $nested = self::unwrap($decoded);
            if ($nested['wrapped']) {
                return $nested;
            }
        }

        if (is_array($decoded)) {
            $payload = self::fromArray($decoded);
            if ($payload !== null) {
                return $payload;
            }
        }

        // Allow a short preamble or trailing text around an otherwise valid object.
        if (!is_array($decoded)) {
            $start = strpos($candidate, '{');
            $end = strrpos($candidate, '}');

            if ($start !== false && $end !== false && $end > $start) {
                $object = substr($candidate, $start, $end - $start + 1);
                $decodedObject = json_decode($object, true);

                if (is_array($decodedObject)) {
                    $payload = self::fromArray($decodedObject);
                    if ($payload !== null) {
                        return $payload;
                    }
                }
            }
        }

        // Tolerate gateways/models that emit literal newlines inside the JSON
        // translation string, which makes json_decode() reject the full object.
        if (
            preg_match('/"translation"\s*:\s*"((?:\\\\.|[^"\\\\])*)"/s', $candidate, $translationMatch)
            && preg_match('/"source_language"\s*:\s*"([^"]+)"/i', $candidate, $sourceMatch)
        ) {
            $encodedValue = str_replace(
                ["\r", "\n", "\t"],
                ["\\r", "\\n", "\\t"],
                $translationMatch[1]
            );
            $translation = json_decode('"' . $encodedValue . '"');

            if (is_string($translation) && trim($translation) !== '') {
                return [
                    'translation' => trim($translation),
                    'source_language' => self::normalizeLanguage($sourceMatch[1]),
                    'wrapped' => true,
                ];
            }
        }

        return [
            'translation' => $raw,
            'source_language' => null,
            'wrapped' => false,
        ];
    }

    /**
     * @param array<string, mixed> $data
     * @return array{translation: string, source_language: ?string, wrapped: bool}|null
     */
    private static function fromArray(array $data): ?array
    {
        if (isset($data['translation']) && is_string($data['translation'])) {
            $translation = trim($data['translation']);

            if ($translation === '') {
                return null;
            }

            $source = $data['source_language'] ?? $data['source_lang'] ?? null;

            return [
                'translation' => $translation,
                'source_language' => is_string($source)
                    ? self::normalizeLanguage($source)
                    : null,
                'wrapped' => true,
            ];
        }

        foreach (['data', 'result', 'output'] as $key) {
            if (isset($data[$key]) && is_array($data[$key])) {
                $nested = self::fromArray($data[$key]);
                if ($nested !== null) {
                    return $nested;
                }
            }
        }

        return null;
    }

    private static function normalizeLanguage(string $language): ?string
    {
        $language = strtolower(str_replace('_', '-', trim($language)));

        if ($language === '' || in_array($language, ['auto', 'und', 'unknown'], true)) {
            return null;
        }

        return $language;
    }
}
