<?php

namespace aniNya\I18n\Controller;

use Flarum\Http\RequestUtil;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use aniNya\I18n\Models\UiLabelTranslation;
use aniNya\I18n\Service\TranslationService;
use Flarum\Settings\SettingsRepositoryInterface;
use Laminas\Diactoros\Response\JsonResponse;
use Throwable;

class UiLabelsController implements RequestHandlerInterface
{
    // Canonical English source strings. Visitor-facing translations are cached
    // per locale in i18n_ui_labels and reused across the forum.
    private const LABELS = [
        'translating_label' => 'Translating...',
        'translated_notice' => 'Translated content',
        'original_label' => 'Original',
    ];

    public function __construct(
        private TranslationService $translator,
        private SettingsRepositoryInterface $settings
    ) {}

    public function handle(ServerRequestInterface $request): \Psr\Http\Message\ResponseInterface
    {
        $actor = RequestUtil::getActor($request);
        $body = json_decode((string) $request->getBody(), true) ?? [];
        $attributes = $body['data']['attributes'] ?? $body['attributes'] ?? [];

        $targetLang = trim((string) ($attributes['target_lang'] ?? $this->settings->get('default_locale', 'en')));
        if ($targetLang === '' || strlen($targetLang) > 10) {
            return new JsonResponse(['error' => 'A valid target_lang is required.'], 422);
        }

        $autoTranslate = (bool) $this->settings->get('ani-nya-i18n.auto_translate', true);
        $guestTranslate = (bool) $this->settings->get('ani-nya-i18n.guest_translate', true);
        $mayGenerate = $autoTranslate && (!$actor->isGuest() || $guestTranslate);

        $cacheOnly = filter_var($attributes['cache_only'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $requestedKey = $attributes['label_key'] ?? null;
        if ($requestedKey !== null && (!is_string($requestedKey) || !array_key_exists($requestedKey, self::LABELS))) {
            return new JsonResponse(['error' => 'Invalid label_key.'], 422);
        }
        $labels = [];
        $generatedLabels = [];
        $failed = [];

        foreach (self::LABELS as $key => $sourceText) {
            $record = UiLabelTranslation::where('label_key', $key)
                ->where('target_lang', $targetLang)
                ->first();

            if ($record && $record->source_text === $sourceText && trim((string) $record->translated_text) !== '') {
                $labels[$key] = $record->translated_text;
                continue;
            }

            if ($cacheOnly || !$mayGenerate || ($requestedKey !== null && $requestedKey !== $key)) {
                continue;
            }

            try {
                $translated = $this->translator->translateText($sourceText, $targetLang, sourceLang: 'en');
                $translated = is_string($translated) && trim($translated) !== ''
                    ? trim($translated)
                    : $sourceText;

                if (!$record) {
                    $record = new UiLabelTranslation();
                    $record->label_key = $key;
                    $record->target_lang = $targetLang;
                }

                $record->source_text = $sourceText;
                $record->translated_text = $translated;

                try {
                    $record->save();

                    // Do not switch the current visitor's labels mid-session.
                    // This request warms the database cache; the translated
                    // labels are returned on the visitor's next page visit.
                    $generatedLabels[] = $key;
                } catch (Throwable $saveError) {
                    // Another request may have generated the same locale label
                    // at the same time. Reuse its row instead of failing.
                    $winner = UiLabelTranslation::where('label_key', $key)
                        ->where('target_lang', $targetLang)
                        ->first();

                    if (
                        !$winner
                        || $winner->source_text !== $sourceText
                        || trim((string) $winner->translated_text) === ''
                    ) {
                        throw $saveError;
                    }

                    // A concurrent request has already populated this cache,
                    // so it is safe to return the cached translation now.
                    $labels[$key] = $winner->translated_text;
                }
            } catch (Throwable $e) {
                $failed[] = $key;
                error_log(
                    '[ani-nya-i18n] UI label translation failed for '
                    . $key . ' (' . $targetLang . '): ' . $e->getMessage()
                );

                // Keep any older valid cached label if a refresh failed.
                if (
                    $record
                    && $record->source_text === $sourceText
                    && trim((string) $record->translated_text) !== ''
                ) {
                    $labels[$key] = $record->translated_text;
                }
            }
        }

        return new JsonResponse([
            'data' => [
                'type' => 'i18n-ui-labels',
                'id' => $targetLang,
                'attributes' => [
                    'target_lang' => $targetLang,
                    'labels' => (object) $labels,
                    'may_generate' => $mayGenerate,
                    'failed' => $failed,
                    'generated' => $generatedLabels,
                ],
            ],
        ]);
    }
}
