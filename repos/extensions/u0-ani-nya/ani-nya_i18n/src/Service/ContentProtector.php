<?php

namespace aniNya\I18n\Service;

/**
 * Protect Flarum/s9e structural markers and non-translatable fragments for
 * OpenAI-compatible providers. LibreTranslate uses its own marker-splitting
 * adapter and must never receive these synthetic protection tokens.
 *
 * Tokens are deterministic for a given source string so the map can be
 * reconstructed when a cached translation is rendered later. The token
 * namespace is deliberately unrelated to Flarum's {I123} marker namespace.
 */
class ContentProtector
{
    private const TOKEN_PREFIX = 'ZXQANINYA';
    private const TOKEN_SUFFIX = 'QXZ';

    /**
     * @return array{0: string, 1: array<string, string>}
     */
    public static function extract(string $content): array
    {
        $protected = [];
        $index = 0;
        $sourceFingerprint = hash('sha256', $content);

        // Preserve all original whitespace and line endings. Paragraph and
        // list boundaries are meaningful content and must survive round-trips.
        $text = $content;

        $patterns = [
            // Preserve complete code blocks, including their markup and contents.
            '/<pre\b[^>]*>.*?<\/pre\s*>/isu',
            '/<code\b[^>]*>.*?<\/code\s*>/isu',
            '/```[\s\S]*?```/u',
            '/~~~[\s\S]*?~~~/u',
            '/`[^`\r\n]+`/u',

            // Flarum/s9e placeholders must be protected before generic markup.
            '/\{I\d+\}/u',

            // HTML comments and tags (attributes may contain URLs/identifiers).
            '/<!--.*?-->|<\/?[A-Za-z][^<>]*?>/su',

            // HTML entities, BBCode tags, and literal URLs.
            '/&(?:#\d+|#x[0-9a-f]+|[a-z][a-z0-9]+);/iu',
            '/\[(?:\/?[a-z][a-z0-9]*(?:[^\]]*)?)\]/iu',
            '~https?://[^\s<>"\']+~iu',

            // RBS chat commands and common Source engine console identifiers.
            '/(?<![\pL\pN])!(?:rankmenu|rank|top10|bounty|join|block|hard)\b/iu',
            '/\b(?:sv_(?:minrate|maxrate|minupdaterate|maxupdaterate|mincmdrate|maxcmdrate|client_cmdrate_difference|forcepreload)|net_splitpacket_maxrate|fps_max|cl_(?:cmdrate|updaterate|interp|interp_ratio|forcepreload)|l4d_stats)\b/iu',

            // Names and labels that identify RBS/game products or configurations.
            '/\b(?:RBS\s+Rank|RBS\s+L4D2|Left\s+4\s+Dead\s+2|L4D2|Zonemod(?:\s+(?:Hunters|Retro))?|NeoMod|NextMod|Promod\s+Elite|Acemod\s+Revamped|Equilibrium|Steam(?:\s+Group)?)\b/iu',
            '/\b(?:VANILLA|REALISM|CASUAL|VERSUS)\b/u',
        ];

        foreach ($patterns as $pattern) {
            $text = preg_replace_callback(
                $pattern,
                static function (array $matches) use (&$protected, &$index, $sourceFingerprint): string {
                    $original = $matches[0];
                    $digest = strtoupper(substr(
                        hash('sha256', $sourceFingerprint . "\0" . $index . "\0" . $original),
                        0,
                        20
                    ));
                    $token = self::TOKEN_PREFIX . $digest . self::TOKEN_SUFFIX;
                    $index++;
                    $protected[$token] = $original;

                    return $token;
                },
                $text
            ) ?? $text;
        }

        return [$text, $protected];
    }

    /** Restore deterministic protection tokens to their original fragments. */
    public static function restore(string $translated, array $protected): string
    {
        foreach ($protected as $token => $original) {
            $translated = str_replace($token, $original, $translated);
        }

        return $translated;
    }

    /**
     * Ensure a provider returned every protected fragment exactly once.
     * This prevents saving translations with missing/reordered markup tokens.
     */
    public static function validate(string $source, string $translated): bool
    {
        preg_match_all('/' . self::TOKEN_PREFIX . '[0-9A-F]{20}' . self::TOKEN_SUFFIX . '/', $source, $sourceMatches);
        preg_match_all('/' . self::TOKEN_PREFIX . '[0-9A-F]{20}' . self::TOKEN_SUFFIX . '/', $translated, $translatedMatches);

        $sourceTokens = $sourceMatches[0] ?? [];
        $translatedTokens = $translatedMatches[0] ?? [];

        // Sequence matters: for example, an opening and closing Flarum marker
        // must not be swapped even when the total token counts still match.
        return $sourceTokens === $translatedTokens;
    }

    public static function hasTranslatableText(string $text): bool
    {
        $withoutProtected = preg_replace(
            '/' . self::TOKEN_PREFIX . '[0-9A-F]{20}' . self::TOKEN_SUFFIX . '/',
            '',
            $text
        ) ?? $text;
        $withoutLegacyMarkers = preg_replace('/\{I\d+\}/u', '', $withoutProtected) ?? $withoutProtected;

        return trim($withoutLegacyMarkers) !== '';
    }
}
