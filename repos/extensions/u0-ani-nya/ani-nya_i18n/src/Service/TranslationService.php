<?php

namespace aniNya\I18n\Service;

use Flarum\Settings\SettingsRepositoryInterface;
use aniNya\I18n\Models\I18nTranslation;
use aniNya\I18n\Service\Engine\EngineInterface;
use aniNya\I18n\Service\Engine\OpenAI;
use aniNya\I18n\Service\Engine\GoogleTranslate;
use aniNya\I18n\Service\Engine\DeepL;
use aniNya\I18n\Service\Engine\YandexTranslate;
use aniNya\I18n\Service\Engine\BaiduTranslate;
use aniNya\I18n\Service\Engine\LibreTranslate;
use aniNya\I18n\Service\Engine\FreeGoogleTranslate;
use RuntimeException;
use Throwable;

class TranslationService
{
    protected ?EngineInterface $engine = null;
    protected ?EngineInterface $lastUsedEngine = null;

    public function __construct(
        protected SettingsRepositoryInterface $settings,
    ) {}

    public function translate(
        int $discussionId,
        string $field,
        string $text,
        string $targetLang
    ): ?I18nTranslation {
        if (trim($text) === '' || SourceLanguage::matches($text, $targetLang)) {
            return null;
        }

        $existing = I18nTranslation::where('discussion_id', $discussionId)
            ->where('field', $field)
            ->where('target_lang', $targetLang)
            ->first();

        if ($existing && $existing->source_text === $text) {
            // Repair legacy OpenAI metadata envelopes without retaining any
            // source-language information.
            $existing->normalizeLegacyTranslationPayload();

            return $existing->fresh();
        }


        $this->lastUsedEngine = null;
        $translated = $this->translateText($text, $targetLang);
        if ($translated === null) {
            if ($existing) {
                $existing->delete();
            }

            return null;
        }

        $usedEngine = $this->lastUsedEngine ?? $this->getEngine();
        $attributes = [
            'discussion_id'   => $discussionId,
            'field'           => $field,
            'target_lang'     => $targetLang,
            'source_text'     => $text,
            'translated_text' => $translated,
            // Record the provider that actually returned the translation.
            'engine'          => $usedEngine->getName(),
        ];

        if ($existing) {
            $existing->fill($attributes);
            $existing->save();

            return $existing->fresh();
        }

        return I18nTranslation::create($attributes);
    }

    /**
     * Translate transient text (such as a shoutbox message) without trying to
     * persist it against a fake discussion ID.
     */
    public function translateText(
        string $text,
        string $targetLang,
        string $sourceLang = 'auto'
    ): ?string {
        if (trim($text) === ''
            || ($sourceLang === 'auto' ? SourceLanguage::matches($text, $targetLang) : SourceLanguage::same($sourceLang, $targetLang))) {
            return null;
        }

        $primaryEngine = $this->getEngine();
        $this->lastUsedEngine = $primaryEngine;

        try {
            $translated = $this->translateWithEngine($primaryEngine, $text, $targetLang, $sourceLang);
        } catch (Throwable $primaryError) {
            $fallbackEngine = $this->getFallbackEngine($primaryEngine, $primaryError);

            if ($fallbackEngine === null) {
                throw $primaryError;
            }

            error_log(
                '[ani-nya-i18n] Primary OpenAI translation failed integrity/availability checks; '
                . 'trying LibreTranslate fallback: ' . $primaryError->getMessage()
            );

            try {
                // Each provider gets its own input strategy. In particular,
                // LibreTranslate receives the original marker stream and splits
                // it into plain-text fragments internally; it never sees AI-style
                // placeholder tokens.
                $translated = $this->translateWithEngine($fallbackEngine, $text, $targetLang, $sourceLang);
                $this->lastUsedEngine = $fallbackEngine;
            } catch (Throwable $fallbackError) {
                throw new RuntimeException(
                    'OpenAI translation failed (' . $primaryError->getMessage()
                    . '). LibreTranslate fallback failed or was rejected (' . $fallbackError->getMessage() . ').',
                    0,
                    $fallbackError
                );
            }
        }

        $usedEngine = $this->lastUsedEngine ?? $primaryEngine;

        if (!is_string($translated) || trim($translated) === '') {
            throw new RuntimeException(
                $usedEngine->getName() . ' returned an empty translation.'
            );
        }


        // Returning the original text is a legitimate no-op (for example,
        // content already written in the target language), not an API success.
        if (trim($translated) === trim($text)) {
            return null;
        }

        return $translated;
    }


    /**
     * Provider-specific formatting strategy.
     *
     * OpenAI-compatible engines retain the established protected-token path.
     * LibreTranslate is deliberately different: it gets the original content
     * and preserves Flarum markers by translating only the text between them.
     */
    private function translateWithEngine(
        EngineInterface $engine,
        string $text,
        string $targetLang,
        string $sourceLang = 'auto'
    ): ?string {
        if ($engine instanceof LibreTranslate) {
            return $engine->translate($text, $targetLang, $sourceLang);
        }

        [$providerText, $protected] = ContentProtector::extract($text);
        $translated = $engine->translate($providerText, $targetLang, $sourceLang);

        if (!is_string($translated)) {
            return $translated;
        }

        if (!ContentProtector::validate($providerText, $translated)) {
            throw new RuntimeException(
                $engine->getName() . ' changed or omitted protected formatting fragments.'
            );
        }

        return ContentProtector::restore($translated, $protected);
    }

    /**
     * LibreTranslate is a fallback only for OpenAI failures that are likely
     * temporary (rate limits, server errors, or network/timeout failures).
     * It is enabled by supplying a LibreTranslate URL in extension settings.
     */
    protected function getFallbackEngine(
        EngineInterface $primaryEngine,
        Throwable $primaryError
    ): ?EngineInterface {
        if (!$primaryEngine instanceof OpenAI || !$this->shouldFallbackToLibre($primaryError)) {
            return null;
        }

        $libreUrl = trim((string) $this->settings->get('ani-nya-i18n.libre_url', ''));
        if ($libreUrl === '' || filter_var($libreUrl, FILTER_VALIDATE_URL) === false) {
            return null;
        }

        return new LibreTranslate($this->settings);
    }

    protected function shouldFallbackToLibre(Throwable $error): bool
    {
        if (method_exists($error, 'getStatusCode')) {
            $status = $error->getStatusCode();

            if (is_int($status)) {
                return in_array($status, [408, 425, 429], true)
                    || ($status >= 500 && $status <= 599);
            }
        }

        // Guzzle connection/timeout errors do not carry an HTTP response code.
        // Avoid fallback for configuration/authentication errors such as a
        // missing API key or HTTP 401/403.
        $message = strtolower($error->getMessage());

        if (str_contains($message, 'protected-token validation failed')
            || str_contains($message, 'protected formatting fragments')) {
            return true;
        }

        foreach ([
            'timed out',
            'timeout',
            'curl error 6',
            'curl error 7',
            'curl error 28',
            'could not resolve host',
            'failed to connect',
            'connection refused',
            'connection reset',
            'network is unreachable',
        ] as $transientMarker) {
            if (str_contains($message, $transientMarker)) {
                return true;
            }
        }

        return false;
    }


    protected function getEngine(): EngineInterface
    {
        if ($this->engine) {
            return $this->engine;
        }

        $engine = $this->settings->get('ani-nya-i18n.engine');

        $this->engine = match ($engine) {
            'openai' => new OpenAI($this->settings),
            'google' => new GoogleTranslate($this->settings),
            'deepl' => new DeepL($this->settings),
            'yandex' => new YandexTranslate($this->settings),
            'baidu' => new BaiduTranslate($this->settings),
            'libre' => new LibreTranslate($this->settings),
            'free_google' => new FreeGoogleTranslate($this->settings),
            default => new OpenAI($this->settings),
        };

        return $this->engine;
    }
}
