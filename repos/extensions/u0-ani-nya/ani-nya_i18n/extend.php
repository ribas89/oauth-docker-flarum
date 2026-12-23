<?php

use Flarum\Extend;
use aniNya\I18n\Console\TranslateCommand;
use aniNya\I18n\Models\I18nTranslation;
use Illuminate\Database\Schema\Blueprint;

$schema = app('db')->getSchemaBuilder();
if (! $schema->hasTable('i18n_translations')) {
    $schema->create('i18n_translations', function (Blueprint $table) {
        $table->id();
        $table->unsignedBigInteger('discussion_id');
        $table->string('field');
        $table->string('target_lang', 10);
        $table->text('source_text');
        $table->text('translated_text');
        $table->string('engine', 50)->nullable();
        $table->timestamps();

        $table->foreign('discussion_id')
              ->references('id')
              ->on('discussions')
              ->onDelete('cascade');
        $table->unique(['discussion_id', 'field', 'target_lang']);
    });
}

// UI labels are cached independently from discussion translations because they
// are shared by the whole forum and do not belong to a discussion.
if (! $schema->hasTable('i18n_ui_labels')) {
    $schema->create('i18n_ui_labels', function (Blueprint $table) {
        $table->id();
        $table->string('label_key', 64);
        $table->string('target_lang', 10);
        $table->string('source_text', 255);
        $table->string('translated_text', 255);
        $table->timestamps();
        $table->unique(['label_key', 'target_lang']);
    });
}

// source_lang was used only for the old "translated from {language}" label.
// It is no longer part of the translation model or API, so remove it from
// existing installations as well as omitting it from newly created tables.
if ($schema->hasTable('i18n_translations') && $schema->hasColumn('i18n_translations', 'source_lang')) {
    try {
        $schema->table('i18n_translations', function (Blueprint $table) {
            $table->dropColumn('source_lang');
        });
    } catch (\Throwable $e) {
        // Two PHP workers can bootstrap at the same time after deployment.
        // If another worker already dropped the column, this is a harmless race.
        if ($schema->hasColumn('i18n_translations', 'source_lang')) {
            throw $e;
        }
    }
}

return [
    (new Extend\Frontend('forum'))
        ->js(__DIR__ . '/js/dist/forum.js')
        ->css(__DIR__ . '/less/forum.less'),

    (new Extend\Frontend('admin'))
        ->js(__DIR__ . '/js/dist/admin.js')
        ->css(__DIR__ . '/less/admin.less'),

    new Extend\Locales(__DIR__ . '/locale'),

    new Extend\ApiResource(\aniNya\I18n\Api\Resource\I18nTranslationResource::class),

    // Identify the original language as part of the normal Flarum payload.
    // The browser can skip known same-language posts without a translation POST.
    (new Extend\ApiResource(\Flarum\Api\Resource\PostResource::class))
        ->fields(fn () => [
            \Flarum\Api\Schema\Str::make('i18nSourceLanguage')
                ->visible(fn ($post) => $post instanceof \Flarum\Post\CommentPost)
                ->get(fn ($post, $context) => \aniNya\I18n\Service\SourceLanguage::detectPost($post, $context->request)),
        ]),

    (new Extend\ApiResource(\Flarum\Api\Resource\DiscussionResource::class))
        ->fields(fn () => [
            \Flarum\Api\Schema\Str::make('i18nSourceLanguage')
                ->get(fn ($discussion) => \aniNya\I18n\Service\SourceLanguage::detect((string) $discussion->title) ?? ''),
        ]),

    (new Extend\Model(\Flarum\Discussion\Discussion::class))
        ->relationship('i18nTranslations', function ($modelClass) {
            return $modelClass->hasMany(I18nTranslation::class);
        }),

    (new Extend\Settings())
        ->default('ani-nya-i18n.engine', 'openai')
        ->default('ani-nya-i18n.target_lang', 'zh-Hans')
        ->default('ani-nya-i18n.auto_translate', true)
        ->default('ani-nya-i18n.guest_translate', true)
        ->default('ani-nya-i18n.openai_key', '')
        ->default('ani-nya-i18n.openai_model', 'gpt-4o-mini')
        ->default('ani-nya-i18n.openai_base_url', 'https://api.openai.com/v1')
        ->default('ani-nya-i18n.openai_prompt', "Translate the following text into {target_lang}.\n\nRules:\n1. Translate into the exact requested language.\n2. Preserve all formatting, Markdown, HTML/BBCode placeholders, links, code blocks and line breaks.\n3. Keep URLs, names and technical identifiers unchanged.\n4. Output only the translation, without explanations.\n5. If the text is already in the target language, return it unchanged.\n\nText:\n{text}")
        ->default('ani-nya-i18n.google_key', '')
        ->default('ani-nya-i18n.deepl_key', '')
        ->default('ani-nya-i18n.baidu_appid', '')
        ->default('ani-nya-i18n.baidu_secret', '')
        ->default('ani-nya-i18n.libre_url', 'https://libretranslate.com')
        ->default('ani-nya-i18n.libre_key', '')
        ->default('ani-nya-i18n.yandex_key', '')
        ->serializeToForum('ani-nya-i18n.engine', 'ani-nya-i18n.engine')
        ->serializeToForum('ani-nya-i18n.target_lang', 'ani-nya-i18n.target_lang')
        ->serializeToForum('ani-nya-i18n.auto_translate', 'ani-nya-i18n.auto_translate', 'boolval')
        ->serializeToForum('ani-nya-i18n.guest_translate', 'ani-nya-i18n.guest_translate', 'boolval')
        ->serializeToForum('ani-nya-i18n.openai_model', 'ani-nya-i18n.openai_model')
        ->serializeToForum('ani-nya-i18n.openai_base_url', 'ani-nya-i18n.openai_base_url')
        ->serializeToForum('ani-nya-i18n.openai_prompt', 'ani-nya-i18n.openai_prompt'),

    (new Extend\Console())
        ->command(TranslateCommand::class),

    (new Extend\Routes('api'))
        ->post('/i18n/translate', 'ani-nya-i18n.translate', \aniNya\I18n\Controller\TranslateController::class)
        ->post('/i18n/ui-labels', 'ani-nya-i18n.ui-labels', \aniNya\I18n\Controller\UiLabelsController::class)
        ->post('/i18n/admin/clear-all', 'ani-nya-i18n.admin.clear-all', \aniNya\I18n\Controller\AdminController::class)
        ->post('/i18n/admin/clear-discussion', 'ani-nya-i18n.admin.clear-discussion', \aniNya\I18n\Controller\AdminController::class)
        ->post('/i18n/admin/fill-all', 'ani-nya-i18n.admin.fill-all', \aniNya\I18n\Controller\AdminController::class)
        ->post('/i18n/admin/fill-discussion', 'ani-nya-i18n.admin.fill-discussion', \aniNya\I18n\Controller\AdminController::class),
];
