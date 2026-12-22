<?php

namespace aniNya\I18n\Service\Engine;

use aniNya\I18n\Service\LanguageNames;
use Flarum\Settings\SettingsRepositoryInterface;
use GuzzleHttp\Client;
use RuntimeException;
use Throwable;

/**
 * LibreTranslate adapter.
 *
 * Unlike chat-completion providers, LibreTranslate must never be asked to
 * reproduce Flarum's {I123} renderer markers. We split the source around those
 * markers, batch only translatable text fragments, and rebuild the exact
 * original marker stream locally after translation.
 */
class LibreTranslate implements EngineInterface
{
    private const MAX_CHUNK_LENGTH = 3000;
    private const MAX_BATCH_ITEMS = 8;
    private const MAX_BATCH_BYTES = 6000;
    private const TOTAL_TIMEOUT = 600;

    protected Client $client;

    public function __construct(protected SettingsRepositoryInterface $settings)
    {
        $baseUrl = rtrim(
            (string) ($this->settings->get('ani-nya-i18n.libre_url') ?: 'https://libretranslate.com'),
            '/'
        );

        $this->client = new Client([
            'base_uri' => $baseUrl . '/',
            'timeout' => 45,
            'connect_timeout' => 10,
        ]);
    }

    public function translate(string $text, string $targetLang, string $sourceLang = 'auto'): ?string
    {

        if ($text === '') {
            return $text;
        }

        try {
            // Keep each renderer marker as a literal fragment. Only the text
            // between markers is eligible for translation.
            $markerParts = preg_split('/(\{I\d+\})/u', $text, -1, PREG_SPLIT_DELIM_CAPTURE);
            if (!is_array($markerParts)) {
                throw new RuntimeException('Unable to split Flarum renderer markers.');
            }

            $rebuild = [];
            $requests = [];

            foreach ($markerParts as $index => $markerPart) {
                if ($markerPart === '') {
                    continue;
                }

                // preg_split capture groups are at odd indexes. These are the
                // exact {I<number>} strings from the source; never send them.
                if (($index % 2) === 1 && preg_match('/^\{I\d+\}$/u', $markerPart)) {
                    $rebuild[] = ['type' => 'literal', 'value' => $markerPart];
                    continue;
                }

                $this->appendTextFragments($markerPart, $rebuild, $requests);
            }

            if ($requests === []) {
                return $text;
            }

            // LibreTranslate's own /translate endpoint supports q as a JSON
            // array. Batch text-only fragments; the provider never sees markup
            // tokens or Flarum markers and therefore cannot mutate them.
            $translations = $this->translateBatches($requests, $targetLang, $sourceLang);

            $output = '';
            foreach ($rebuild as $part) {
                if ($part['type'] === 'literal') {
                    $output .= $part['value'];
                    continue;
                }

                $translated = $translations[$part['index']] ?? null;
                if (!is_string($translated)) {
                    throw new RuntimeException('LibreTranslate returned an incomplete batch result.');
                }
                $output .= $translated;
            }

            if (trim($output) === '') {
                throw new RuntimeException('LibreTranslate returned an empty translation.');
            }

            // A final exact marker comparison is cheap and guards future edits
            // to this adapter. The marker strings are preserved from source.
            preg_match_all('/\{I\d+\}/u', $text, $sourceMarkers);
            preg_match_all('/\{I\d+\}/u', $output, $outputMarkers);
            if (($sourceMarkers[0] ?? []) !== ($outputMarkers[0] ?? [])) {
                throw new RuntimeException('LibreTranslate reconstruction changed the Flarum marker sequence.');
            }

            return $output;
        } catch (Throwable $e) {
            throw EngineException::wrap('LibreTranslate', $e);
        }
    }

    /**
     * Split a marker-free region into immutable fragments and text fragments.
     * Protected fragments are preserved byte-for-byte; only ordinary prose is
     * queued for LibreTranslate.
     *
     * @param array<int, array{type: string, value?: string, index?: int}> $rebuild
     * @param array<int, string> $requests
     */
    private function appendTextFragments(string $text, array &$rebuild, array &$requests): void
    {
        if ($text === '') {
            return;
        }

        $protectedPattern = $this->protectedFragmentPattern();
        $fragments = preg_split('~(' . $protectedPattern . ')~isu', $text, -1, PREG_SPLIT_DELIM_CAPTURE);
        if (!is_array($fragments)) {
            $fragments = [$text];
        }

        foreach ($fragments as $index => $fragment) {
            if ($fragment === '') {
                continue;
            }

            // Delimiters captured by preg_split are at odd indexes.
            if (($index % 2) === 1) {
                $rebuild[] = ['type' => 'literal', 'value' => $fragment];
                continue;
            }

            // Preserve newline runs locally. They represent paragraph/list
            // layout and do not need a translation model to reproduce them.
            $lines = preg_split('/(\r\n|\r|\n+)/u', $fragment, -1, PREG_SPLIT_DELIM_CAPTURE);
            if (!is_array($lines)) {
                $lines = [$fragment];
            }

            foreach ($lines as $lineIndex => $line) {
                if ($line === '') {
                    continue;
                }
                if (($lineIndex % 2) === 1) {
                    $rebuild[] = ['type' => 'literal', 'value' => $line];
                    continue;
                }

                // Keep leading/trailing horizontal whitespace exactly as-is.
                if (!preg_match('/^([ \t]*)(.*?)([ \t]*)$/us', $line, $matches)) {
                    $rebuild[] = ['type' => 'literal', 'value' => $line];
                    continue;
                }

                $leading = $matches[1] ?? '';
                $core = $matches[2] ?? '';
                $trailing = $matches[3] ?? '';

                if ($leading !== '') {
                    $rebuild[] = ['type' => 'literal', 'value' => $leading];
                }

                if ($core === '' || !preg_match('/[\p{L}]/u', $core)) {
                    if ($core !== '') {
                        $rebuild[] = ['type' => 'literal', 'value' => $core];
                    }
                } else {
                    foreach ($this->splitLongText($core) as $piece) {
                        if ($piece['text'] !== '') {
                            $requestIndex = count($requests);
                            $requests[] = $piece['text'];
                            $rebuild[] = ['type' => 'translation', 'index' => $requestIndex];
                        }
                        if ($piece['separator'] !== '') {
                            $rebuild[] = ['type' => 'literal', 'value' => $piece['separator']];
                        }
                    }
                }

                if ($trailing !== '') {
                    $rebuild[] = ['type' => 'literal', 'value' => $trailing];
                }
            }
        }
    }

    /**
     * Fragments that must not be translated by a plain-text provider.
     * The patterns intentionally do not include {I<number>}; those are split
     * before this method is called.
     */
    private function protectedFragmentPattern(): string
    {
        return '(?:'
            . '<!--.*?-->|'
            . '<pre\b[^>]*>.*?</pre\s*>|<code\b[^>]*>.*?</code\s*>|'
            . '<[^>]+>|'
            . '```[\s\S]*?```|\~\~\~[\s\S]*?\~\~\~|`[^`\r\n]+`|'
            . '&lt;[^&\r\n]+&gt;|&(?:#\d+|#x[0-9a-f]+|[a-z][a-z0-9]+);|'
            . '\[(?:/?[a-z][a-z0-9]*(?:[^\]]*)?)\]|'
            . 'https?://[^\s<>"\']+|'
            . '(?<![\pL\pN])!(?:rankmenu|rank|top10|bounty|join|block|hard)\b|'
            . '\b(?:sv_(?:minrate|maxrate|minupdaterate|maxupdaterate|mincmdrate|maxcmdrate|client_cmdrate_difference|forcepreload)|net_splitpacket_maxrate|fps_max|cl_(?:cmdrate|updaterate|interp|interp_ratio|forcepreload)|l4d_stats)\b(?:\s+[^\s]+)?|'
            . '\b(?:RBS\s+Rank|RBS\s+L4D2|RBS|Left\s+4\s+Dead\s+2|L4D2|Zonemod(?:\s+(?:Hunters|Retro))?|NeoMod|NextMod|Promod\s+Elite|Acemod\s+Revamped|Equilibrium|Steam(?:\s+Group)?)\b|'
            . '\b(?:VANILLA|REALISM|CASUAL|VERSUS|TANK|WITCH|SURVIVORS?|SPECIAL\s+INFECTED|SAFEROOM|STEAMID|GEOIP)\b'
            . ')';
    }

    /**
     * Split a prose fragment into provider-sized chunks while retaining the
     * exact whitespace separator outside the translation request.
     *
     * @return array<int, array{text: string, separator: string}>
     */
    private function splitLongText(string $text): array
    {
        if (!preg_match('/^.{'.(self::MAX_CHUNK_LENGTH + 1).'}/us', $text)) {
            return [['text' => $text, 'separator' => '']];
        }

        $parts = [];
        $remaining = $text;

        while (preg_match('/^.{'.(self::MAX_CHUNK_LENGTH + 1).'}/us', $remaining)) {
            preg_match('/^.{1,'.self::MAX_CHUNK_LENGTH.'}/us', $remaining, $windowMatch);
            $window = $windowMatch[0] ?? $remaining;
            $cutByte = null;
            $separator = '';

            foreach (["/\n{2,}/u", "/\n/u", '/(?<=[.!?])\s+/u', '/\s+/u'] as $pattern) {
                if (!preg_match_all($pattern, $window, $matches, PREG_OFFSET_CAPTURE)) {
                    continue;
                }
                $last = end($matches[0]);
                if (!$last) {
                    continue;
                }
                [$candidateSeparator, $offset] = $last;
                if ($offset >= (int) (strlen($window) * 0.45)) {
                    $cutByte = $offset;
                    $separator = $candidateSeparator;
                    break;
                }
            }

            if ($cutByte === null || $cutByte < 1) {
                // Find a UTF-8-safe boundary at the last complete word.
                $space = strrpos($window, ' ');
                $cutByte = ($space !== false && $space > 0) ? $space : strlen($window);
                $separator = ($space !== false && $space > 0) ? ' ' : '';
            }

            $chunk = substr($remaining, 0, $cutByte);
            $remaining = substr($remaining, $cutByte);
            if ($separator !== '' && str_starts_with($remaining, $separator)) {
                $remaining = substr($remaining, strlen($separator));
            } else {
                $separator = '';
            }

            if ($chunk === '') {
                throw new RuntimeException('Unable to split a long LibreTranslate text fragment safely.');
            }
            $parts[] = ['text' => $chunk, 'separator' => $separator];
        }

        $parts[] = ['text' => $remaining, 'separator' => ''];
        return $parts;
    }

    /**
     * @param array<int, string> $texts
     * @return array<int, string>
     */
    private function translateBatches(array $texts, string $targetLang, string $sourceLang): array
    {
        $translations = [];
        $deadline = microtime(true) + self::TOTAL_TIMEOUT;
        $batch = [];
        $bytes = 0;
        foreach ($texts as $text) {
            $length = strlen($text);
            if ($batch && (count($batch) >= self::MAX_BATCH_ITEMS || $bytes + $length > self::MAX_BATCH_BYTES)) {
                array_push($translations, ...$this->requestBatch($batch, $targetLang, $sourceLang, $deadline));
                $batch = [];
                $bytes = 0;
            }
            $batch[] = $text;
            $bytes += $length;
        }
        if ($batch) {
            array_push($translations, ...$this->requestBatch($batch, $targetLang, $sourceLang, $deadline));
        }
        return $translations;
    }

    /** Retry an empty/reset connection by reducing the batch, never by guessing markers. */
    private function requestBatch(array $batch, string $targetLang, string $sourceLang, float $deadline, bool $retriedSingle = false): array
    {
        $remaining = $deadline - microtime(true);
        if ($remaining <= 0) {
            throw new RuntimeException('LibreTranslate total translation time limit reached.');
        }
        $payload = [
            'q' => count($batch) === 1 ? $batch[0] : array_values($batch),
            'source' => $sourceLang === 'auto' ? 'auto' : $this->libreCode($sourceLang),
            'target' => $this->libreCode($targetLang),
            'format' => 'text',
        ];
        $apiKey = trim((string) ($this->settings->get('ani-nya-i18n.libre_key') ?? ''));
        $payload['api_key'] = $apiKey;

        try {
            $response = $this->client->post('translate', [
                'json' => $payload,
                'timeout' => min(45, $remaining),
                'connect_timeout' => min(10, $remaining),
            ]);
        } catch (Throwable $e) {
            $message = strtolower($e->getMessage());
            if (!str_contains($message, 'curl error 52') && !str_contains($message, 'curl error 56')
                && !str_contains($message, 'empty reply from server') && !str_contains($message, 'connection reset')) {
                throw $e;
            }
            // A persistent failure stops at the first unsuccessful single item.
            // No retry loop, and successful earlier fragments are not re-sent.
            if (count($batch) > 1) {
                $middle = intdiv(count($batch), 2);
                error_log('[ani-nya-i18n] LibreTranslate connection closed; retrying with smaller batches.');
                return array_merge(
                    $this->requestBatch(array_slice($batch, 0, $middle), $targetLang, $sourceLang, $deadline),
                    $this->requestBatch(array_slice($batch, $middle), $targetLang, $sourceLang, $deadline)
                );
            }
            if (!$retriedSingle && $deadline - microtime(true) > 0.25) {
                usleep(250000);
                return $this->requestBatch($batch, $targetLang, $sourceLang, $deadline, true);
            }
            throw $e;
        }

        $body = json_decode((string) $response->getBody(), true);
        if (!is_array($body) || !empty($body['error'])) {
            throw new RuntimeException((string) (is_array($body) ? ($body['error'] ?? 'Invalid API response') : 'Invalid JSON response'));
        }
        $batchTranslations = $body['translatedText'] ?? null;
        // Single-string requests return a string; batches return an array.
        if (count($batch) === 1 && is_string($batchTranslations)) {
            $batchTranslations = [$batchTranslations];
        }
        if (!is_array($batchTranslations) || !array_is_list($batchTranslations) || count($batchTranslations) !== count($batch)) {
            throw new RuntimeException('LibreTranslate returned an unexpected batch response.');
        }
        foreach ($batchTranslations as $translated) {
            if (!is_string($translated) || trim($translated) === '') {
                throw new RuntimeException('LibreTranslate returned an empty text fragment.');
            }
        }
        return $batchTranslations;
    }

    /**
     * LibreTranslate aliases Brazilian Portuguese as pb and Traditional
     * Chinese as zt internally. Its API accepts the public aliases pt-BR and
     * zh-Hant and converts them with iso2model().
     */
    private function libreCode(string $locale): string
    {
        $normalized = strtolower(str_replace('_', '-', trim($locale)));

        return match ($normalized) {
            'pt-br' => 'pt-BR',
            'zh-hans', 'zh-cn' => 'zh-Hans',
            'zh-hant', 'zh-tw' => 'zh-Hant',
            default => LanguageNames::providerCode($locale),
        };
    }


    public function getName(): string
    {
        return 'libre';
    }
}
