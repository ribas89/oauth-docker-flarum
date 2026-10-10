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

class TranslationService
{
    public function __construct(
        protected SettingsRepositoryInterface $settings,
    ) {}

    public function translate(
        int $discussionId,
        string $field,
        string $text,
        string $targetLang,
        string $sourceLang = 'auto'
    ): ?I18nTranslation {
        if (empty(trim($text))) {
            return null;
        }

        $existing = I18nTranslation::where('discussion_id', $discussionId)
            ->where('field', $field)
            ->where('target_lang', $targetLang)
            ->first();

        if ($existing && $existing->source_text === $text) {
            return $existing;
        }

        if ($existing) {
            $existing->delete();
        }

        if ($sourceLang === 'auto') {
            $sourceLang = $this->detectLanguage($text);
        }

        if ($sourceLang === $targetLang) {
            return null;
        }

        $sourceBase = explode('-', $sourceLang)[0];
        $targetBase = explode('-', $targetLang)[0];
        if ($sourceBase === $targetBase) {
            return null;
        }

        $engine = $this->getEngine();
        $translated = $engine->translate($text, $targetLang, $sourceLang);

        if (
            !is_string($translated) ||
            trim($translated) === '' ||
            trim($translated) === trim($text)
        ) {
            return null;
        }

        $result = I18nTranslation::create([
            'discussion_id'   => $discussionId,
            'field'           => $field,
            'source_lang'     => $sourceLang,
            'target_lang'     => $targetLang,
            'source_text'     => $text,
            'translated_text' => $translated,
            'engine'          => $this->settings->get('ani-nya-i18n.engine'),
        ]);

        return $result;
    }

    protected function detectLanguage(string $text): string
    {
        return 'auto';
    }

    protected function stripSystemTags(string $text): string
    {
        $text = preg_replace('/@\S+/u', '', $text);
        $text = preg_replace('/\{I\d+\}/', '', $text);
        $text = preg_replace('/\[[^\]]*\]/', '', $text);
        $text = preg_replace('/:[a-z0-9_]+:/i', '', $text);
        $text = preg_replace('/<[^>]+>/', '', $text);
        $text = preg_replace('/https?:\/\/\S+/', '', $text);
        $text = preg_replace('/\s+/', ' ', $text);
        return trim($text);
    }

    protected function getEngine(): EngineInterface
    {
        $engine = $this->settings->get('ani-nya-i18n.engine');

        return match ($engine) {
            'openai' => new OpenAI($this->settings),
            'google' => new GoogleTranslate($this->settings),
            'deepl' => new DeepL($this->settings),
            'yandex' => new YandexTranslate($this->settings),
            'baidu' => new BaiduTranslate($this->settings),
            'libre' => new LibreTranslate($this->settings),
            'free_google' => new FreeGoogleTranslate($this->settings),
            default => new OpenAI($this->settings),
        };
    }
}
