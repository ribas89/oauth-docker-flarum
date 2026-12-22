<?php

namespace aniNya\I18n\Controller;

use Flarum\Http\RequestUtil;
use Flarum\Locale\LocaleManager;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use aniNya\I18n\Models\I18nTranslation;
use aniNya\I18n\Service\ContentProtector;
use aniNya\I18n\Service\TranslationService;
use Flarum\Discussion\Discussion;
use Flarum\Settings\SettingsRepositoryInterface;
use Throwable;

class AdminController implements RequestHandlerInterface
{
    private const DEFAULT_TASK_BATCH_SIZE = 1;
    private const MAX_TASK_BATCH_SIZE = 1;

    public function handle(ServerRequestInterface $request): \Psr\Http\Message\ResponseInterface
    {
        $path = $request->getUri()->getPath();

        if (str_contains($path, 'clear-all')) {
            return $this->clearAll($request);
        }
        if (str_contains($path, 'clear-discussion')) {
            return $this->clearDiscussion($request);
        }
        if (str_contains($path, 'fill-all')) {
            return $this->fillAll($request);
        }
        if (str_contains($path, 'fill-discussion')) {
            return $this->fillDiscussion($request);
        }

        return new \Laminas\Diactoros\Response\JsonResponse(['error' => 'Not found'], 404);
    }

    private function clearAll(ServerRequestInterface $request): \Psr\Http\Message\ResponseInterface
    {
        $actor = RequestUtil::getActor($request);
        $actor->assertAdmin();

        $count = I18nTranslation::query()->count();
        I18nTranslation::query()->delete();

        return new \Laminas\Diactoros\Response\JsonResponse([
            'data' => ['cleared' => $count],
        ]);
    }

    private function clearDiscussion(ServerRequestInterface $request): \Psr\Http\Message\ResponseInterface
    {
        $actor = RequestUtil::getActor($request);
        $actor->assertAdmin();

        $body = json_decode((string) $request->getBody(), true) ?? [];
        $discussionId = (int) ($body['discussion_id'] ?? 0);

        if ($discussionId < 1) {
            return new \Laminas\Diactoros\Response\JsonResponse(
                ['error' => 'discussion_id required'], 422
            );
        }

        $count = I18nTranslation::where('discussion_id', $discussionId)->count();
        I18nTranslation::where('discussion_id', $discussionId)->delete();

        return new \Laminas\Diactoros\Response\JsonResponse([
            'data' => ['cleared' => $count],
        ]);
    }

    /**
     * Work is paged by individual (discussion, field, locale) translation tasks,
     * not by whole discussions. This keeps each HTTP request short even when a
     * discussion has many posts or the forum has many installed languages.
     */
    private function fillAll(ServerRequestInterface $request): \Psr\Http\Message\ResponseInterface
    {
        $actor = RequestUtil::getActor($request);
        $actor->assertAdmin();

        $body = json_decode((string) $request->getBody(), true) ?? [];
        $cursorDiscussionId = max(0, (int) ($body['after_id'] ?? 0));
        $cursorTaskOffset = max(0, (int) ($body['task_offset'] ?? 0));
        $limit = $this->taskBatchLimit($body);

        $targetLanguages = $this->getTargetLanguages();
        $totalDiscussions = Discussion::query()->count();
        $translator = app(TranslationService::class);
        $stats = $this->emptyStats();

        $processedTasks = 0;
        $completedDiscussions = 0;
        $hasMore = true;

        while ($processedTasks < $limit) {
            if ($cursorTaskOffset > 0) {
                $discussion = Discussion::find($cursorDiscussionId);

                // If the discussion was deleted while a batch was running,
                // resume at the next ID rather than getting stuck.
                if (!$discussion) {
                    $cursorTaskOffset = 0;
                    continue;
                }
            } else {
                $discussion = Discussion::query()
                    ->where('id', '>', $cursorDiscussionId)
                    ->orderBy('id')
                    ->first();
            }

            if (!$discussion) {
                $hasMore = false;
                break;
            }

            $fields = $this->getDiscussionFields($discussion, $request);
            $tasks = $this->buildTasks($fields, $targetLanguages);

            if ($tasks === []) {
                $completedDiscussions++;
                $cursorDiscussionId = (int) $discussion->id;
                $cursorTaskOffset = 0;
                continue;
            }

            if ($cursorTaskOffset >= count($tasks)) {
                $completedDiscussions++;
                $cursorDiscussionId = (int) $discussion->id;
                $cursorTaskOffset = 0;
                continue;
            }

            while ($cursorTaskOffset < count($tasks) && $processedTasks < $limit) {
                $task = $tasks[$cursorTaskOffset];

                $this->translateTask(
                    (int) $discussion->id,
                    $task['field'],
                    $task['text'],
                    $task['target_lang'],
                    $translator,
                    $stats
                );

                $cursorTaskOffset++;
                $processedTasks++;
            }

            if ($cursorTaskOffset >= count($tasks)) {
                $completedDiscussions++;
                $cursorDiscussionId = (int) $discussion->id;
                $cursorTaskOffset = 0;
            } else {
                // Continue this same discussion on the next HTTP request.
                $cursorDiscussionId = (int) $discussion->id;
                break;
            }
        }

        if ($hasMore) {
            $hasMore = $cursorTaskOffset > 0
                || Discussion::query()->where('id', '>', $cursorDiscussionId)->exists();
        }

        return new \Laminas\Diactoros\Response\JsonResponse([
            'data' => [
                'total' => $totalDiscussions,
                'completed_discussions' => $completedDiscussions,
                'processed_tasks' => $processedTasks,
                'translated' => $stats['translated'],
                'skipped' => $stats['skipped'],
                'failed' => $stats['failed'],
                'errors' => $stats['errors'],
                'locales' => $targetLanguages,
                'next_after_id' => $cursorDiscussionId,
                'next_task_offset' => $cursorTaskOffset,
                'has_more' => $hasMore,
            ],
        ]);
    }

    private function fillDiscussion(ServerRequestInterface $request): \Psr\Http\Message\ResponseInterface
    {
        $actor = RequestUtil::getActor($request);
        $actor->assertAdmin();

        $body = json_decode((string) $request->getBody(), true) ?? [];
        $discussionId = (int) ($body['discussion_id'] ?? 0);
        $taskOffset = max(0, (int) ($body['task_offset'] ?? 0));
        $limit = $this->taskBatchLimit($body);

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

        $targetLanguages = $this->getTargetLanguages();
        $tasks = $this->buildTasks(
            $this->getDiscussionFields($discussion, $request),
            $targetLanguages
        );

        $stats = $this->emptyStats();
        $processedTasks = 0;
        $taskCount = count($tasks);
        $translator = app(TranslationService::class);

        while ($taskOffset < $taskCount && $processedTasks < $limit) {
            $task = $tasks[$taskOffset];

            $this->translateTask(
                (int) $discussion->id,
                $task['field'],
                $task['text'],
                $task['target_lang'],
                $translator,
                $stats
            );

            $taskOffset++;
            $processedTasks++;
        }

        return new \Laminas\Diactoros\Response\JsonResponse([
            'data' => [
                'discussion_id' => $discussionId,
                'locales' => $targetLanguages,
                'total_tasks' => $taskCount,
                'processed_tasks' => $processedTasks,
                'next_task_offset' => $taskOffset,
                'translated' => $stats['translated'],
                'skipped' => $stats['skipped'],
                'failed' => $stats['failed'],
                'errors' => $stats['errors'],
                'has_more' => $taskOffset < $taskCount,
            ],
        ]);
    }

    private function getDiscussionFields(
        Discussion $discussion,
        ServerRequestInterface $request
    ): array {
        $fields = [
            [
                'field' => 'title',
                'text' => (string) $discussion->title,
            ],
        ];

        $posts = $discussion->posts()
            ->where('type', 'comment')
            ->orderBy('number')
            ->get();

        foreach ($posts as $post) {
            $rawContent = (string) ($post->formatContent($request) ?? '');
            if (trim($rawContent) === '') {
                continue;
            }

            if (!ContentProtector::hasTranslatableText($rawContent)) {
                continue;
            }

            $fields[] = [
                'field' => 'post_' . $post->id,
                'text' => $rawContent,
            ];
        }

        return $fields;
    }

    private function buildTasks(array $fields, array $targetLanguages): array
    {
        $tasks = [];

        foreach ($targetLanguages as $targetLang) {
            foreach ($fields as $field) {
                if (trim($field['text']) === '') {
                    continue;
                }

                $tasks[] = [
                    'field' => $field['field'],
                    'text' => $field['text'],
                    'target_lang' => $targetLang,
                ];
            }
        }

        return $tasks;
    }

    private function translateTask(
        int $discussionId,
        string $field,
        string $text,
        string $targetLang,
        TranslationService $translator,
        array &$stats
    ): void {
        $existing = I18nTranslation::where('discussion_id', $discussionId)
            ->where('field', $field)
            ->where('target_lang', $targetLang)
            ->first();

        if ($existing && $existing->source_text === $text) {
            $stats['skipped']++;
            return;
        }

        try {
            $result = $translator->translate(
                discussionId: $discussionId,
                field: $field,
                text: $text,
                targetLang: $targetLang
            );

            if ($result) {
                $stats['translated']++;
            } else {
                $stats['skipped']++;
            }
        } catch (Throwable $e) {
            $stats['failed']++;

            $error = [
                'discussion_id' => $discussionId,
                'field' => $field,
                'target_lang' => $targetLang,
                'message' => $e->getMessage(),
            ];

            if (count($stats['errors']) < 30) {
                $stats['errors'][] = $error;
            }

            error_log(
                '[ani-nya-i18n] ' . json_encode($error, JSON_UNESCAPED_UNICODE)
            );
        }
    }

    private function getTargetLanguages(): array
    {
        /** @var LocaleManager $localeManager */
        $localeManager = app(LocaleManager::class);
        $languages = array_keys($localeManager->getLocales());

        // English is Flarum's fallback language and must always be a target.
        $languages[] = 'en';

        $settings = app(SettingsRepositoryInterface::class);
        $defaultLocale = $settings->get('default_locale');
        if (is_string($defaultLocale) && $defaultLocale !== '') {
            $languages[] = $defaultLocale;
        }

        $languages = array_values(array_unique(array_filter(
            $languages,
            static fn ($locale) => is_string($locale) && trim($locale) !== ''
        )));

        sort($languages, SORT_NATURAL | SORT_FLAG_CASE);

        return $languages;
    }

    private function taskBatchLimit(array $body): int
    {
        return min(
            self::MAX_TASK_BATCH_SIZE,
            max(1, (int) ($body['limit'] ?? self::DEFAULT_TASK_BATCH_SIZE))
        );
    }

    private function emptyStats(): array
    {
        return [
            'translated' => 0,
            'skipped' => 0,
            'failed' => 0,
            'errors' => [],
        ];
    }
}
