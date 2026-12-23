# Patch notes - multilingual fill, visible provider errors, on-demand translation

## Changes

- `Fill Missing Translations` now discovers installed locales through Flarum's `LocaleManager::getLocales()` and always adds English (`en`).
- The per-discussion `Fill` action uses the same all-installed-locales behavior.
- Fill operations check each title and each comment-post field independently. A title already translated no longer causes the whole discussion to be skipped.
- Bulk fill is paginated by individual (discussion, field, locale) tasks, so even a discussion with many posts and several installed languages is processed through small HTTP requests.
- Translation counters count actual saved fields, not discussions for which a translation was merely attempted.
- Translation provider exceptions are no longer swallowed. Provider HTTP status and API error messages are logged and returned to the admin UI.
- OpenAI now uses the configured `openai_prompt`, replaces `{target_lang}` with a human-readable language name, and preserves the `/v1` path in custom base URLs.
- Provider language codes are normalized for regional Flarum locales such as `pt-BR`.
- Discussion HTML, links, BBCode and HTML tags use one shared protection/restore implementation for both admin fill and on-demand translation.
- Opening a discussion requests translations in the viewing user's current locale. Discussion lists request title-only translations; opening a discussion requests comment posts in small sequential batches so long threads do not require one enormous translation request.
- Translation cache and request guards are keyed by both discussion and locale, so changing the forum language can request a different translation.
- Guests can generate translations when the new **Allow Guest On-Demand Translation** setting is enabled. If disabled, they can only see translations already in the cache.
- The old eager translation hook on discussion creation was removed; translation now happens when a visitor requests it or an administrator fills the cache.
- Shoutbox raw-text translation no longer attempts to insert a fake discussion ID into the translations table (which has a foreign key to real discussions).

## Files changed

- `extend.php`
- `src/Controller/AdminController.php`
- `src/Controller/TranslateController.php`
- `src/Service/TranslationService.php`
- `src/Service/ContentProtector.php` (new)
- `src/Service/LanguageNames.php` (new)
- `src/Service/Engine/EngineException.php` (new)
- All translation engine classes under `src/Service/Engine/`
- `js/src/admin/components/I18nSettingsPage.js`
- `js/src/forum/index.js`
- `js/dist/admin.js`
- `js/dist/forum.js`

## Validation

- PHP syntax check passed for all PHP files.
- Node syntax check passed for the edited forum/admin source files and generated browser bundles.
- Live translation-provider calls and live Flarum integration were not run in this environment. Verify with the selected provider API key and your forum before enabling guest generation on a public forum.


## Hotfix - LanguageNames namespace (2026-12-21)

- Fixed all translation engines importing `LanguageNames` from their own `Engine` namespace. The class is located at `src/Service/LanguageNames.php`, under `aniNya\\I18n\\Service`.
- Added the explicit PSR-4 import to OpenAI, Google, Free Google, DeepL, Yandex, Baidu, and LibreTranslate engines.
- This resolves the `Class "aniNya\\I18n\\Service\\Engine\\LanguageNames" not found` failure before provider requests are made.


## Slow OpenAI-compatible gateways (2026-12-21)

- Increased the OpenAI-compatible HTTP total timeout from 45 to 180 seconds. This covers local gateways that return a valid HTTP 200 only after longer model inference. Connection timeout remains 10 seconds.
- Reduced admin fill batches to one translation task per HTTP request to avoid combining multiple slow model calls into a single long PHP/FastCGI request.
- Reduced on-demand post translation batches to one post per HTTP request. The title is requested separately before post translation, so a title and first post cannot make one PHP request wait for two slow model calls. Posts are still requested progressively, so each completed translation can be displayed before the next one finishes.
- Updated both shipped JavaScript bundles alongside their source files.


## Forum load-safety hotfix (2026-12-21)

- Discussion list items no longer generate OpenAI translations for every title in parallel. They only display translations already cached in the current page. A title is generated when a visitor opens that discussion.
- Removed the redundant global MutationObserver that could restart failed discussion translations after DOM redraws; the DiscussionPage lifecycle remains the on-demand trigger.
- Serialized frontend translation API requests per browser tab to prevent request bursts.
- Added a 60-second retry cooldown after failed discussion or shoutbox requests to prevent rapid retry loops.
- Reduced shoutbox polling from every 2 seconds to every 10 seconds.
- Optimized post retrieval to fetch only the requested post batch rather than loading every comment into PHP on each batch request.
- Reduced the OpenAI-compatible request timeout from 180 to 90 seconds. This is above the observed ~46-second ChatMock response time while bounding PHP-FPM worker occupancy.


## DOM rendering hotfix (2026-12-21)

- Removed the `CommentPost.onbeforeupdate` override that returned `true` for every translated post and defeated the existing `subtree.check` version guard.
- Replaced the per-response full-page post invalidation with targeted invalidation of only the post whose translation changed.
- Removed the per-post global discussion-list title refresh; list titles are refreshed only when a title translation changes.
- Avoided assigning identical text to discussion hero and list title nodes, preventing unnecessary MutationObserver notifications.
- Moved edit checks to discussion/locale entry rather than running a DOM scan on every Mithril redraw.
- Started on-demand translation only once per discussion/locale lifecycle, rather than re-running setup on every `DiscussionPage.onupdate`.
- Limited shoutbox translation to one outstanding message at a time and paused it while discussion translation is active, avoiding a large queue of slow requests.
- Changed post version invalidation to a monotonically increasing counter, avoiding same-millisecond collisions.

Validation: PHP lint and JavaScript syntax checks passed. This patch has not been live-tested against the production Flarum instance.


## Ten-minute provider timeout and live post status (2026-12-21)

- Increased the OpenAI-compatible Guzzle request timeout to 600 seconds (10 minutes); the connection timeout remains 10 seconds.
- The title response now includes ordered comment-post IDs so the forum can identify the exact post currently being translated without guessing from the visible DOM.
- Added a spinner and localized "Translating to <locale>" status beside each post's metadata while that post's request is in progress. The status clears on success or failure.
- Added status wording for common forum locales, including Portuguese (`pt-BR`), with an English fallback.
- Updated the shipped forum JavaScript bundle and forum styles.

Server note: PHP execution, PHP-FPM request termination, and Nginx FastCGI read timeouts must also be set above 600 seconds (for example 660 seconds), or the server may terminate the request before the provider timeout is reached.

Validation: PHP lint and JavaScript syntax checks passed. Live Flarum rendering and live provider calls were not run in this environment.


## Simplified status icon and tag/list discussion-title translation (2026-12-22)

- Removed the visible destination-language text from the post header indicator. The animated spinner remains, with an accessible status label and tooltip.
- Updated the `DiscussionListItem` lifecycle hook to request the title-only translation for each listed discussion. This loads existing `title` rows from `i18n_translations` and generates a title on demand when permitted by the existing auto-translate settings.
- Reuses the existing request deduplication and sequential queue, so repeated Mithril redraws do not create duplicate requests and translation calls are not fired in parallel.
- Updated both the forum source and the shipped `js/dist/forum.js` bundle.

Validation: JavaScript syntax checks and ZIP integrity checks passed. The live Flarum tag page and production API were not available for end-to-end testing.

## Completed translation source-language status (2026-12-22)

- Kept the animated spinner while an individual comment post is being translated.
- After a post translation is available, the same metadata area now shows a persistent language icon and a localized label such as `Traduzido do inglês` / `Translated from English`.
- Uses the browser's `Intl.DisplayNames` to display the detected source language in the visitor's active forum locale.
- Added localized status strings for English, Portuguese (including Brazilian Portuguese), Spanish, French, and Chinese.
- The OpenAI-compatible engine now asks for the detected source language and translated text in one JSON response, avoiding an additional model request. Plain-text responses from older compatible gateways still work, but do not provide a detected source language.
- Google Cloud Translate, DeepL, Yandex, Baidu, LibreTranslate, and Free Google now retain source-language metadata when their API response supplies it.
- Newly generated translation rows store the detected source language. Existing cached rows with `source_lang = auto` are not retranslated automatically; their completed status says they were translated from the original language until those rows are regenerated.

Validation: PHP lint, JavaScript syntax checks, locale YAML parsing, and ZIP integrity checks passed. Live provider responses and production Flarum rendering were not tested here.

## Visible pending translation label hotfix (2026-12-22)

- Restored the visible localized text next to the animated spinner while a post translation request is in progress.
- The pending status now renders both the spinner and a text span, matching the structure already used by the completed translation indicator.
- Updated Spanish to `Traduciendo`, Brazilian/European Portuguese to `Traduzindo`, and English to `Translating`.
- Kept the accessible `aria-label` and tooltip on the status element.

Validation: JavaScript syntax checks and ZIP integrity checks passed. Live Flarum rendering was not tested.


## Hotfix - translation envelope repair and restored status rendering (2026-12-22)

- Restored the original working spinner + visible text DOM structure in the post header. The pending label is now simply localized "Translating" (for example, "Traduciendo" or "Traduzindo"), without appending the destination locale.
- Kept the completed translation label beside the author/timestamp, using the detected source language when available (for example, "Traducido del inglés").
- Added a shared translation-payload normalizer for OpenAI-compatible responses. It unwraps the `source_language` / `translation` JSON envelope, including fenced or malformed-newline variants, before any translated text is stored.
- Existing database rows containing the JSON envelope are repaired in place when they are next read by the translation endpoint. Their `source_lang` is updated from `auto` to the detected language when the metadata is available.
- Added a second normalization guard in the general translation service so a provider-specific parsing miss cannot leak the metadata JSON into a post body or shoutbox message.
- Preserved on-demand title translation in discussion/tag lists and the 600-second OpenAI timeout.

## Validation for this hotfix

- PHP syntax checks passed for all extension PHP files.
- JavaScript syntax checks passed for the forum source and shipped forum bundle.
- Translation-payload tests passed for valid JSON, fenced JSON, JSON with literal line breaks, JSON with surrounding text, and ordinary plain-text translations.
- ZIP integrity checked. Live Flarum rendering and live provider calls still require deployment testing.


## OpenAI → LibreTranslate automatic fallback (2026-12-22)

- Kept the selected translation engine as the primary provider. When OpenAI is selected and a valid LibreTranslate URL is configured, transient OpenAI failures automatically retry once through LibreTranslate.
- Fallback triggers on HTTP 408, 425, 429, and 5xx responses, plus common cURL/network connection and timeout failures. Invalid credentials, missing OpenAI API keys, and other non-transient 4xx responses do not trigger fallback.
- LibreTranslate is used only when OpenAI is the selected primary engine. Other selected providers retain their existing behavior.
- Successful fallback translations are saved normally and the translation row's `engine` field records `libre`, not `openai`.
- Detected source-language metadata is read from whichever provider actually completed the translation.
- If LibreTranslate also fails, the returned error includes both the primary OpenAI failure and the fallback failure. No empty or malformed translation is stored.
- The LibreTranslate client now preserves the regional aliases used by the supplied LibreTranslate build: `pt-BR`, `zh-Hans`, and `zh-Hant`. This avoids silently selecting the wrong Portuguese or Chinese variant.
- The admin settings page explains when the configured LibreTranslate URL is used as the automatic fallback.
- The supplied LibreTranslate build was inspected: its `/translate` endpoint accepts form fields (`q`, `source`, `target`, `format`, `api_key`) and returns `translatedText` plus `detectedLanguage`; this matches the plugin's existing HTTP request/response handling.

Validation: PHP lint, JavaScript syntax checks, ZIP integrity, provider fallback decision tests, and LibreTranslate locale-code mapping tests passed. Live HTTP connectivity and real model translation still need to be tested from the Flarum container.

## LibreTranslate formatting-integrity hotfix (2026-12-22)

- Replaced the old `{I0}`, `{I1}`, ... protection placeholders with deterministic `ZXQANINYA...QXZ` tokens, avoiding collisions with Flarum/s9e `{I123}` structural markers already present in formatted discussion content.
- Explicitly protects existing Flarum/s9e markers, HTML tags/comments, complete code blocks, inline code, HTML entities, BBCode tags, URLs, RBS chat commands, Source engine cvars, and common RBS/game configuration names.
- Removed whitespace collapsing from content extraction. Paragraph breaks and line boundaries are retained.
- Added a protected-token integrity check after provider responses. A provider response that changes, drops, or duplicates a protected token is rejected and is never stored.
- If OpenAI returns a structurally damaged translation, the configured LibreTranslate fallback is attempted. If LibreTranslate also damages protected tokens, the request fails safely rather than saving broken content.
- LibreTranslate now splits long text into chunks at paragraph/sentence/whitespace boundaries and keeps the original separators outside translation requests. Chunking does not split protected tokens.
- Increased the LibreTranslate request timeout to 45 seconds per chunk; OpenAI remains at 600 seconds.
- Existing cached post translations generated with the previous `{I0}` protection format will be regenerated because their stored source text no longer matches the new deterministic tokenized source.

Validation: all PHP files passed `php -l`; deterministic token, restoration, placeholder-integrity, whitespace-preservation, and LibreTranslate chunk reconstruction tests passed. No live LibreTranslate or production Flarum request was available in this environment.


## Provider-specific LibreTranslate marker reconstruction (2026-12-22)

This patch supersedes the previous LibreTranslate protected-token strategy.

- OpenAI-compatible engines keep their own prompt-based workflow: the formatted source is passed through `ContentProtector`, protected fragments are validated, and the original fragments are restored after the model responds.
- LibreTranslate no longer receives synthetic `ZXQANINYA...` placeholders or Flarum `{I<number>}` markers. Its adapter splits the original formatted content at each `{I<number>}` marker and retains every marker as a literal fragment.
- Only ordinary prose between markers is sent to LibreTranslate. The provider's JSON `/translate` batch mode (`q` as an array) is used to translate up to 20 text fragments per request; this matches the supplied LibreTranslate `app.py` implementation.
- Newlines, leading/trailing horizontal whitespace, HTML tags/comments/entities, BBCode, URLs, inline/fenced code, RBS commands, Source cvars, and known RBS/game names are kept outside translation requests and reinserted byte-for-byte. Long prose fragments are split into provider-sized chunks while retaining their separators.
- The plugin rebuilds the translated post in original order and verifies that the complete `{I<number>}` marker sequence is unchanged before returning it. LibreTranslate is therefore responsible only for translating text, never for reproducing Flarum's renderer structure.
- The translation service now stores the exact original formatted post as `source_text` and stores the fully reconstructed translation as `translated_text`. Existing rows from earlier tokenized builds fail the source comparison and are regenerated on the next request; no manual SQL cleanup is required.
- The generic AI JSON-envelope normalizer now runs only for OpenAI-compatible responses. LibreTranslate output is always treated as plain text, so legitimate JSON content in a forum post is not unwrapped.
- The 600-second OpenAI timeout and OpenAI-to-LibreTranslate fallback rules are unchanged.

Validation: all 20 PHP files pass `php -l`. A standalone PHP test against the actual 21 KB FAQ confirmed that all 618 Flarum markers are excluded from provider requests and reconstructed in the exact original sequence; 305 prose fragments were queued, while URLs, RBS commands and server cvars remained untouched. UTF-8 long-chunk reconstruction and marker-order tests passed. The supplied LibreTranslate source was inspected and confirms that `/translate` accepts JSON `q` arrays and returns `translatedText` arrays. No live HTTP request to the user's Docker instance or production Flarum integration test was possible in this environment.


## Source-language metadata removal

- Removed source-language detection output handling from OpenAI, LibreTranslate, Google, DeepL, Yandex, Baidu, and Free Google adapters. Providers may still receive `source=auto` where required to perform translation, but detected-source responses are ignored.
- Removed `source_lang` from translation persistence, model fillable fields, API resource fields, translation API responses, and the forum model. Existing databases drop the obsolete column idempotently during extension bootstrap; new tables are created without it.
- Replaced the source-specific completion label with a localized generic notice explaining that the content is translated and the original appears below.
- OpenAI now requests plain translated text, not a JSON source-language envelope. A narrow legacy-envelope repair remains for old rows and ignores the source-language value entirely.
- LibreTranslate continues to translate text fragments between original Flarum markers; its per-response detected-language metadata is no longer read or used to alter subsequent requests.


## Database-backed UI labels

- Added a dedicated `i18n_ui_labels` table for shared interface labels.
- The `Translating...` and `Translated content` labels are translated once per target locale using the configured translation engine.
- OpenAI remains primary and the existing LibreTranslate fallback remains available.
- UI labels are cached by label key and target locale, independently of discussion content.
- The browser requests cached labels once per locale and refreshes the visible status when the response arrives.
- English source strings are used only as a temporary fallback while a locale is first generated.
- No source-language detection or em dashes are used.


## Database-backed forum labels expanded

- Added `original_label` to the shared `i18n_ui_labels` cache alongside `translating_label` and `translated_notice`.
- The post's expandable Original control now reads its label from the same database-backed locale cache.
- Removed forum-facing `app.translator.trans(...)` lookups. The forum uses database-cached translations for all three visible labels, with temporary English source-string fallbacks while the locale cache is loading or if translation generation is unavailable.
- Removed hardcoded non-English forum label resources. The extension now ships only the English locale resource for the admin settings panel, as requested.
- Admin settings remain English-only and do not invoke UI label translation.
- UI labels continue to be translated through the configured translation service, including the OpenAI to LibreTranslate fallback, and stored once per target locale.

Validation: PHP syntax, forum JavaScript syntax, locale YAML structure, label-key coverage, and ZIP integrity checked. Live Flarum and provider integration still require deployment testing.


## First-visit UI label warm-up and safe Flarum initialization

- Fixed the initialization crash caused by reading `app.forum` before Flarum has constructed the forum object. Locale and API URL access now use guarded optional access.
- The initial UI-label request waits in the background until the forum API URL is available. The extension keeps its English fallback and never blocks or aborts forum initialization.
- On a locale's first visit, the UI-label endpoint generates missing labels through the configured translation engine and its existing fallback chain, then stores them in `i18n_ui_labels`.
- Newly generated labels are not returned to the visitor who triggered generation. That visit continues using English. On the next page visit, the endpoint reads the completed database cache and returns the translated labels.
- The frontend applies a locale's UI labels only when all three keys are present, preventing mixed English and translated labels.
- If the API is still unavailable when the initial request is attempted, the frontend retries safely for up to 10 seconds. Discussion and list lifecycle hooks also request labels when available.

Validation: all PHP files pass `php -l`; forum source and production bundle pass `node --check`; a simulated Flarum initializer with `app.forum` deliberately undefined completes without an exception; a controller test confirms that the first request generates and stores all three labels without returning them, while the second request returns all three cached translations. ZIP integrity checked. Live production Flarum testing is still required.

## Initialization recursion and LibreTranslate transport recovery

- Fixed the recursive ready branch of the UI-label startup function. It now calls the label loader and defers initial startup until after the initializer.
- A cache-only UI request returns immediately without provider calls. Missing labels are warmed individually in the background; the current page stays in English and a subsequent page load uses the complete cached set. English locales skip label translation.
- Cached label application invalidates visible post subtrees so the header and Original control update.
- LibreTranslate batches now contain at most eight prose fragments, normally no more than 6000 UTF-8 bytes total (a single long Unicode fragment can exceed this). Empty/reset connection errors split the failed batch; a single fragment gets one retry. A 600-second LibreTranslate budget bounds the operation. No partial translation is returned on failure.
- OpenAI timeout, marker reconstruction, translation notice wording, admin settings and database schema are unchanged. A slow OpenAI attempt followed by a slow fallback can exceed the server's existing request limit.

## Explicit English source for UI labels

- UI label generation passes `sourceLang: 'en'` to the translation service; titles, posts and shoutbox messages keep the default `auto` source.
- The source hint is forwarded to all seven provider adapters and retained on OpenAI to LibreTranslate fallback and LibreTranslate retries. Providers without an explicit auto value omit the source field for automatic detection. OpenAI receives an English source instruction for labels only.
- LibreTranslate sends a JSON string for one fragment and an array for multiple fragments, accepting the matching `translatedText` response. No alternatives are requested or consumed.
- Existing database schema, cached labels, first-visit behaviour, marker reconstruction and provider timeouts are unchanged.
- Validated PHP syntax and mocked HTTP requests for all engines, single/batch LibreTranslate responses, batch split recovery and HTTP 429 fallback. No live provider requests were made.

## Same-language translation bypass (2026-12-23)

- Added local n-gram language detection via `patrickschur/language-detection:^5.3`, independent of the configured translation provider.
- Normal Flarum post/discussion API payloads include transient `i18nSourceLanguage` metadata, not a database column. The frontend skips matching loaded posts and suppresses their pending/completed translation indicators. It keeps server post offsets for mixed-language discussions and falls back to normal requests when source language is unknown. A title-only lookup may still be necessary for short/ambiguous titles or to obtain the complete post list.
- The translation service checks matching languages before reading cached translations or constructing a provider; raw text and admin generation use the same guard. The controller filters existing matching-language cached translations, including cache-only responses. Original post HTML is retained.
- Region codes are normalized, except explicit Chinese script distinctions. Short or ambiguous text is not confidently identified and follows the existing translation path. The detector's score/margin thresholds are conservative heuristics, not calibrated confidence scores.
- Replaced the shipped forum bundle with a source-equivalent unminified Flarum registry wrapper (webpack dependencies were unavailable offline), and removed its obsolete source map. A normal `npm run build` in `js/` can regenerate webpack output.
- Deployment: install the added Composer dependency and clear Flarum's cache. No database migration needed.

Validation: all PHP files lint successfully; JS source and bundle pass syntax checks; standalone PHP provider-call control-flow tests with mocked detector scores and simulated Flarum frontend tests pass, including mixed-language offsets, locale aliases, and ambiguous text fallback. The real Composer detector and production Flarum installation could not be exercised here (network/dependency and PHP mbstring unavailable), so real detection accuracy and deployment integration still require verification.
