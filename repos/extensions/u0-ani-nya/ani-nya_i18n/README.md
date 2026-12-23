# Ani-Nya i18n (Native Multilingual Discussion Translation for Flarum 2.0)
[![Flarum 2.0 Compatible](https://img.shields.io/badge/Flarum-2.0%2B-brightgreen)](#)
[![License: AGPL-3.0](https://img.shields.io/badge/License-AGPL--3.0-blue.svg)](LICENSE)

Ani-Nya i18n is a **native** Flarum 2.0 extension that provides 
AI-powered multilingual discussion translation.

It automatically detects when a discussion or post language differs 
from the user's preferred forum locale, generates a translated version,
and displays it together with the original content.

Unlike browser-based translation solutions, Ani-Nya i18n integrates with
Flarum's API and Mithril rendering system, using database-backed
translation caching to reduce API usage.






## Features

- **Auto-translate posts** - posts are translated
- **mutiple translation engines** - choose the one that fits your needs, Google, yandex, Baidu, Deepl, LLM (Openai form) is okay.
- **Multi-language support** - translates on demand into the viewing user's selected forum locale
- **Homepage title translation** - discussion list titles are translated
- **Shoutbox translation** - third-party shoutbox widget messages are translated
- **User profile page** - posts on user profiles are translated
- **Original text preserved** - translated content shown with original text below

## Supported Engines

| Engine | API Key Required | Free Tier | Notes |
|--------|:---:|:---:|-------|
| **OpenAI / DeepSeek** | Yes | No | Best quality, supports custom prompts and base URL |
| **DeepL** | Yes | Yes (Free API) | High quality, auto-detects Free vs Pro from key suffix |
| **Google Cloud Translate** | Yes | Yes (500K chars/mo) | V2 API, reliable |
| **Free Google Translate** | No | Yes | No key needed, rate limited (~100 req/min) |
| **Yandex Translate** | Yes | Yes (1M chars/mo) | Cloud API |
| **Baidu Translate** | Yes | Yes (50K chars/mo) | Requires AppID + Secret |
| **LibreTranslate** | Optional | Yes (self-hosted) | Open source, supports custom instances |

I tested OAI Deepl Google Free-Google Yandex and Baidu
Libre is not tested due to is costs expensive. 

## Requirements

- PHP 8.3+ with `mbstring` (required by local language detection)
- Flarum 2.0.0-beta+

## Installation

```bash
composer require u0-ani-nya/ani-nya_i18n
```

Then enable the extension in the Flarum admin dashboard.

For an existing installation updated by copying files manually, install the new
local detector from the Flarum root and clear the frontend asset cache:

```bash
composer require patrickschur/language-detection:^5.3
php flarum cache:clear
```

The detector runs locally. Posts confidently identified as already in the
viewer’s language are not sent to a translation engine. Loaded posts with a
known matching language are skipped by the frontend as well. Short, ambiguous,
or undetected content retains the normal translation path rather than risking
silently suppressing a needed translation. Regional locales such as `en-US`
and `pt-BR` match their base languages; explicit Chinese script variants remain
separate. No database migration or provider configuration change is needed.

## Configuration

1. Go to Admin → Extensions → Auto Translate
2. Enable auto-translation
3. Select your preferred translation engine
4. Fill in the API key / credentials for the selected engine
5. Save settings

Target language for on-demand translations is taken from the viewing user's selected forum locale. The admin **Fill Missing Translations** action enumerates every locale registered with Flarum and always includes English (`en`). For the language packs supplied with this patch, Flarum registers Brazilian Portuguese as `pt-BR` and Spanish as `es`.

## Engine Setup Guides

### OpenAI / DeepSeek
- **API Key**: Your OpenAI or compatible API key
- **Model**: Default `gpt-4o-mini`, or use DeepSeek (`deepseek-chat`), etc.
- **Base URL**: Default `https://api.openai.com/v1`. Change for compatible providers (e.g., `https://api.deepseek.com` for DeepSeek)
- **Prompt**: Customize translation instructions

### DeepL
- **API Key**: Get from [DeepL](https://www.deepl.com/pro-api). Free API keys end with `:fx`
- Free and Pro endpoints are auto-detected from the key

### Google Cloud Translate
- **API Key**: Create at [Google Cloud Console](https://console.cloud.google.com/) → APIs & Services → Credentials → Create API Key
- Enable "Cloud Translation API" first
- Free tier: 500,000 characters/month

### Free Google Translate
- **No configuration needed**
- Uses Google Translate internal API (free, no key required)
- Rate limited (~100 requests/min)
- Best for low-traffic forums or testing

### Yandex Translate
- **API Key**: Get from [Yandex Cloud Console](https://console.yandex.cloud/) → API Keys
- Enable Yandex Translate service first
- Free tier: 1,000,000 characters/month

### Baidu Translate
- **App ID** + **Secret**: Get from [Baidu Fanyi API](https://fanyi-api.baidu.com/) → Developer Console
- Free tier: 50,000 characters/month (standard)
- Note: Uses Baidu-specific language codes internally (e.g., `jp` for Japanese, `kor` for Korean)

### LibreTranslate
- **URL**: Default `https://libretranslate.com` (public instance)
- Change URL for self-hosted instances
- **API Key**: Optional for public instance, may be required for self-hosted
- When used for formatted Flarum posts, the adapter splits content around Flarum `{I<number>}` renderer markers and sends only prose fragments as JSON batches. Markers, markup, code, links, commands, and line breaks are reconstructed locally and are never delegated to the translation model.
- When OpenAI is selected as the primary provider, a configured LibreTranslate URL is used automatically for eligible transient OpenAI failures (including HTTP 429 and 5xx).

## How It Works

1. **Translation is triggered on demand** when:
   - A user opens a discussion (title and comment posts)
   - A discussion appears in a list (title only)
   - A user views a profile page with embedded posts
   - A shoutbox message is displayed

   Guests can generate translations when **Allow Guest On-Demand Translation** is enabled. Otherwise, guests receive cached translations only.

2. **Translations are cached** in the `i18n_translations` database table
   - Repeated views don't consume API quota
   - Cache keys are per discussion/post and target locale
   - Post edits trigger re-translation automatically
   - The admin fill action processes small batches and reports provider errors instead of counting failed requests as successful

3. **Frontend rendering**:
   - Discussion pages: VDOM injection (Mithril native)
   - Homepage titles: DOM injection
   - User profiles: VDOM injection
   - Shoutbox: DOM injection with periodic polling


## CLI Commands

```bash
# Translate a specific discussion
php flarum i18n:translate {discussion_id} --lang={lang_code}

# Translate all recent discussions (last 100)
php flarum i18n:translate --lang={lang_code}
```


## License

This project uses a **dual license**:

- **Non-commercial use**: [AGPL-3.0](LICENSE) - Free for personal projects, education, and open source. Modifications must be open-sourced.
- **Commercial use**: Requires a paid license. Contact mark#mail.ani-nya.com (replace # for @ ) for details.

See [LICENSE](LICENSE) for full terms.


## Donate
If you find this extension useful, consider supporting its development:
- **BNB Chain**: `0xEef952A66bd9116236E9C23Ca6f12272FA53c7Ce`
- [爱发电](https://ifdian.net/a/u0_ani-nya)
- looking for my forum [f.ani-nya.com](https://f.ani-nya.com)（ACGN related）
- or donate to charity organizations



## Database-cached interface labels

The forum-facing labels `Translating...`, `Translated content`, and `Original` are
translated into the active forum locale and cached in the `i18n_ui_labels` database
table. On the first visit, visitors see English while a background request warms
the cache. On the next visit, the translated labels are loaded from the database.
The admin settings panel remains English-only.
