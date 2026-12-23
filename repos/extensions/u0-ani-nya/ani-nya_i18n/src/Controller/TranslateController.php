<?php

namespace aniNya\I18n\Controller;

use Flarum\Http\RequestUtil;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use aniNya\I18n\Service\ContentProtector;
use aniNya\I18n\Service\TranslationService;
use aniNya\I18n\Service\SourceLanguage;
use aniNya\I18n\Models\I18nTranslation;
use Flarum\Discussion\Discussion;
use Flarum\Settings\SettingsRepositoryInterface;
use Throwable;

class TranslateController implements RequestHandlerInterface
{
    private const DEFAULT_POST_BATCH_SIZE = 1;
    private const MAX_POST_BATCH_SIZE = 1;

    public function handle(ServerRequestInterface $request): \Psr\Http\Message\ResponseInterface
    {
        try {
            $actor = RequestUtil::getActor($request);
            $body = json_decode((string) $request->getBody(), true) ?? [];
            $attributes = $body['data']['attributes'] ?? [];
            $settings = app(SettingsRepositoryInterface::class);
            $isGuest = $actor->isGuest();

            $targetLang = (string) (
                $body['target_lang']
                ?? $attributes['target_lang']
                ?? $settings->get('default_locale', 'en')
            );

            $autoTranslate = (bool) $settings->get('ani-nya-i18n.auto_translate', true);
            $guestTranslate = (bool) $settings->get('ani-nya-i18n.guest_translate', true);
            $mayGenerate = $autoTranslate && (!$isGuest || $guestTranslate);

            $rawText = $body['raw_text'] ?? $attributes['raw_text'] ?? null;

            if (is_string($rawText) && trim($rawText) !== '') {
                if (!$mayGenerate) {
                    return $this->rawTextResponse($rawText);
                }

                $translated = app(TranslationService::class)->translateText(
                    $rawText,
                    $targetLang
                );

                return $this->rawTextResponse($translated ?? $rawText);
            }

            $discussionId = (int) (
                $body['discussion_id']
                ?? $attributes['discussion_id']
                ?? 0
            );

            if ($discussionId < 1) {
                return new \Laminas\Diactoros\Response\JsonResponse(
                    ['error' => 'discussion_id required'], 422
                );
            }

            $discussion = Discussion::find($discussionId);
            if (!$discussion) {
                return new \Laminas\Diactoros\Response\JsonResponse(
                    ['error' => 'Discussion not found'], 404
                );
            }

            $titleOnly = filter_var(
                $body['title_only'] ?? $attributes['title_only'] ?? false,
                FILTER_VALIDATE_BOOLEAN
            );

            $postOffset = max(0, (int) (
                $body['post_offset'] ?? $attributes['post_offset'] ?? 0
            ));
            $postLimit = min(
                self::MAX_POST_BATCH_SIZE,
                max(1, (int) (
                    $body['post_limit'] ?? $attributes['post_limit'] ?? self::DEFAULT_POST_BATCH_SIZE
                ))
            );

            $postsQuery = $discussion->posts()->where('type', 'comment');
            $commentPostIds = $titleOnly
                ? array_map('strval', (clone $postsQuery)->orderBy('number')->pluck('id')->all())
                : [];
            $totalPosts = $titleOnly ? 0 : (clone $postsQuery)->count();
            $postsChunk = $titleOnly
                ? collect()
                : $postsQuery->orderBy('number')->skip($postOffset)->take($postLimit)->get();
            $nextPostOffset = $postOffset + $postsChunk->count();
            $hasMorePosts = !$titleOnly && $nextPostOffset < $totalPosts;

            $shouldProcessTitle = $titleOnly;
            $errors = [];

            if ($mayGenerate) {
                $translator = app(TranslationService::class);

                if ($shouldProcessTitle) {
                    try {
                        $translator->translate(
                            discussionId: $discussion->id,
                            field: 'title',
                            text: (string) $discussion->title,
                            targetLang: $targetLang
                        );
                    } catch (Throwable $e) {
                        $errors[] = [
                            'field' => 'title',
                            'target_lang' => $targetLang,
                            'message' => $e->getMessage(),
                        ];

                        error_log(
                            '[ani-nya-i18n] On-demand title translation failed for discussion '
                            . $discussion->id . ': ' . $e->getMessage()
                        );
                    }
                }

                foreach ($postsChunk as $post) {
                    $rawContent = (string) ($post->formatContent($request) ?? '');
                    if (trim($rawContent) === '') {
                        continue;
                    }

                    if (!ContentProtector::hasTranslatableText($rawContent)) {
                        continue;
                    }

                    try {
                        $translator->translate(
                            discussionId: $discussion->id,
                            field: 'post_' . $post->id,
                            text: $rawContent,
                            targetLang: $targetLang
                        );
                    } catch (Throwable $e) {
                        $errors[] = [
                            'field' => 'post_' . $post->id,
                            'target_lang' => $targetLang,
                            'message' => $e->getMessage(),
                        ];

                        error_log(
                            '[ani-nya-i18n] On-demand post translation failed for discussion '
                            . $discussion->id . ', post ' . $post->id . ': ' . $e->getMessage()
                        );
                    }
                }
            }

            $postsById = [];
            foreach ($postsChunk as $post) {
                $postsById[(int) $post->id] = $post;
            }

            $cachedTranslations = I18nTranslation::where('discussion_id', $discussionId)
                ->where('target_lang', $targetLang)
                ->get();

            $translations = [];

            foreach ($cachedTranslations as $cached) {
                // Repair old rows that contain the AI metadata JSON envelope
                // before exposing their text to the browser.
                $cached->normalizeLegacyTranslationPayload();

                if ($cached->field === 'title') {
                    if (!$shouldProcessTitle || $cached->source_text !== (string) $discussion->title
                        || SourceLanguage::matches((string) $discussion->title, $targetLang)) {
                        continue;
                    }

                    $translations[] = [
                        'field' => 'title',
                        'post_id' => null,
                        'target_lang' => $cached->target_lang,
                        'source_text' => $cached->source_text,
                        'translated_text' => $cached->translated_text,
                    ];

                    continue;
                }

                if (!str_starts_with($cached->field, 'post_')) {
                    continue;
                }

                $postId = (int) substr($cached->field, 5);
                $post = $postsById[$postId] ?? null;
                if (!$post) {
                    continue;
                }

                $rawContent = (string) ($post->formatContent($request) ?? '');
                // source_text stores the exact original formatted content. This
                // also invalidates rows written by older builds that stored
                // provider placeholder tokens instead.
                if ($cached->source_text !== $rawContent || SourceLanguage::matches($rawContent, $targetLang)) {
                    continue;
                }

                $translations[] = [
                    'field' => $cached->field,
                    'post_id' => $postId,
                    'target_lang' => $cached->target_lang,
                    'source_text' => $rawContent,
                    'translated_text' => $cached->translated_text,
                ];
            }

            return new \Laminas\Diactoros\Response\JsonResponse([
                'data' => [
                    'type' => 'i18n-translations',
                    'id' => (string) $discussionId,
                    'attributes' => [
                        'target_lang' => $targetLang,
                        'translations' => $translations,
                        'errors' => $errors,
                        'generated' => $mayGenerate,
                        'title_only' => $titleOnly,
                        'total_posts' => $totalPosts,
                        'comment_post_ids' => $commentPostIds,
                        'post_offset' => $postOffset,
                        'next_post_offset' => $nextPostOffset,
                        'has_more_posts' => $hasMorePosts,
                    ],
                ],
            ]);
        } catch (Throwable $e) {
            error_log('[ani-nya-i18n] Translate request failed: ' . $e->getMessage());

            return new \Laminas\Diactoros\Response\JsonResponse(
                [
                    'error' => 'Translation request failed',
                    'message' => $e->getMessage(),
                ],
                500
            );
        }
    }

    private function rawTextResponse(string $translated): \Psr\Http\Message\ResponseInterface
    {
        return new \Laminas\Diactoros\Response\JsonResponse([
            'data' => [
                'type' => 'i18n-translations',
                'id' => '0',
                'attributes' => [
                    'translated_text' => $translated,
                ],
            ],
        ]);
    }
}
