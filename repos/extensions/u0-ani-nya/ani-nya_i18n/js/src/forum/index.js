import { extend } from 'flarum/common/extend';
import app from 'flarum/forum/app';
import DiscussionPage from 'flarum/forum/components/DiscussionPage';
import DiscussionListItem from 'flarum/forum/components/DiscussionListItem';
import CommentPost from 'flarum/forum/components/CommentPost';

const fetched = Object.create(null);
const pending = Object.create(null);
const retryAfter = Object.create(null);
const translationCache = Object.create(null);
const translatedAt = Object.create(null);
const commentPostIdsByDiscussion = Object.create(null);
const completeCommentLists = Object.create(null);
const translatingPostLocales = Object.create(null);
const uiLabelCache = Object.create(null);
const uiLabelPending = Object.create(null);
const uiLabelLoaded = Object.create(null);
const uiLabelRetryAfter = Object.create(null);

// Keep this browser tab from flooding PHP-FPM/ChatMock with parallel requests.
let translationRequestQueue = Promise.resolve();
function enqueueTranslationRequest(options, onStart) {
  const next = translationRequestQueue.then(() => {
    if (typeof onStart === 'function') onStart();
    return app.request(options);
  });
  translationRequestQueue = next.catch(() => undefined);
  return next;
}

let currentDiscussionId = null;
let lastActiveLocale = null;
let activeDiscussionKey = null;
const activeDiscussionTranslations = new Set();
let shoutboxRequestPending = false;
let refreshListTitles = () => {};

function targetLanguage() {
  // The forum object is not guaranteed to exist while extension initializers run.
  const locale = app.data?.locale
    || app.forum?.attribute?.('locale')
    || document.documentElement?.lang
    || 'en';

  return String(locale).trim() || 'en';
}

// This mirrors the server's locale comparison; don't collapse Chinese scripts.
function comparisonCode(locale) {
  const code = String(locale || '').trim().toLowerCase().replace(/_/g, '-');
  if (/^zh-(?:hans|cn|sg)(?:-|$)/.test(code)) return 'zh-hans';
  if (/^zh-(?:hant|tw|hk|mo)(?:-|$)/.test(code)) return 'zh-hant';
  return code.split('-')[0];
}

function sameLanguage(model, locale) {
  const source = model?.attribute?.('i18nSourceLanguage');
  return typeof source === 'string' && source !== '' && source !== 'auto'
    && comparisonCode(source) === comparisonCode(locale);
}

function sameLanguagePost(postId, locale) {
  return postId != null && sameLanguage(app.store.getById('posts', String(postId)), locale);
}

function apiEndpoint(path) {
  const apiUrl = app.forum?.attribute?.('apiUrl');
  if (typeof apiUrl !== 'string' || !apiUrl.trim()) return null;

  return apiUrl.replace(/\/+$/, '') + path;
}

// Visitor-facing labels are loaded from the shared database cache. English
// source strings are temporary fallbacks while a locale is being initialized.
function translatingLabel(locale) {
  return uiLabelCache[locale]?.translating_label || 'Translating...';
}

function translatedNoticeLabel(locale = targetLanguage()) {
  return uiLabelCache[locale]?.translated_notice || 'Translated content';
}

function originalLabel(locale = targetLanguage()) {
  return uiLabelCache[locale]?.original_label || 'Original';
}

const uiLabelKeys = ['translating_label', 'translated_notice', 'original_label'];

function loadUiLabels(locale = targetLanguage()) {
  const endpoint = apiEndpoint('/i18n/ui-labels');
  if (!endpoint || typeof app.request !== 'function' || !locale) return Promise.resolve();
  if (uiLabelLoaded[locale] || uiLabelPending[locale]) return uiLabelPending[locale] || Promise.resolve();
  if (uiLabelRetryAfter[locale] > Date.now()) return Promise.resolve();

  // English needs no provider call. Other locales first read the database only.
  if (/^en(?:[-_]|$)/i.test(locale)) {
    uiLabelLoaded[locale] = true;
    return Promise.resolve();
  }

  const requestLabels = (attributes) => app.request({
    method: 'POST',
    url: endpoint,
    background: true,
    body: { data: { type: 'i18n-ui-labels', attributes: { target_lang: locale, ...attributes } } },
  });

  // The microtask also prevents a synchronous request exception from escaping
  // a Flarum initializer or component lifecycle hook.
  uiLabelPending[locale] = Promise.resolve().then(() => requestLabels({ cache_only: true }))
    .then(async (result) => {
      const attrs = result?.data?.attributes;
      if (!attrs || typeof attrs.labels !== 'object' || attrs.labels === null) {
        throw new Error('Invalid UI label cache response.');
      }
      const labels = attrs.labels;
      const missing = uiLabelKeys.filter((key) => typeof labels[key] !== 'string' || !labels[key].trim());
      if (!missing.length) {
        uiLabelCache[locale] = labels;
        uiLabelLoaded[locale] = true;
        if (locale === targetLanguage()) {
          bumpVisiblePosts();
          m.redraw();
        }
        return;
      }

      // Freeze English labels for this page load. Warm missing rows separately
      // (at most one provider call per HTTP request) without awaiting them in
      // the post-translation flow or applying them to the current visitor.
      uiLabelLoaded[locale] = true;
      if (!attrs.may_generate) return;
      for (const key of missing) {
        const reply = await requestLabels({ label_key: key });
        if (reply?.data?.attributes?.failed?.length) {
          console.warn('[ani-nya-i18n] UI label generation failed:', key);
        }
      }
    }).catch((error) => {
      uiLabelRetryAfter[locale] = Date.now() + 300000;
      console.warn('[ani-nya-i18n] Could not load translated UI labels:', error);
    }).finally(() => {
      delete uiLabelPending[locale];
    });

  return uiLabelPending[locale];
}

let uiLabelBootAttempts = 0;
function startUiLabelLoadWhenReady() {
  if (apiEndpoint('/i18n/ui-labels')) {
    return loadUiLabels(targetLanguage());
  }
  if (uiLabelBootAttempts < 40) {
    uiLabelBootAttempts += 1;
    setTimeout(startUiLabelLoadWhenReady, 250);
  }
}

function translationsFor(discussionId, locale = targetLanguage()) {
  return translationCache[discussionId]?.[locale] || {};
}

function requestKey(discussionId, locale, titleOnly) {
  return `${discussionId}:${locale}:${titleOnly ? 'title' : 'full'}`;
}

function setPostTranslating(postId, locale) {
  if (!postId) return;

  const id = String(postId);
  translatingPostLocales[id] = locale;
  bumpPostVersion(id);
  m.redraw();
}

function clearPostTranslating(postId, locale) {
  if (!postId) return;

  const id = String(postId);
  if (translatingPostLocales[id] !== locale) return;

  delete translatingPostLocales[id];
  bumpPostVersion(id);
  m.redraw();
}

function loadedCommentPostIds(discussion) {
  return (discussion.postIds?.() || [])
    .filter((id) => {
      const post = app.store.getById('posts', String(id));
      return post?.contentType?.() === 'comment';
    })
    .map(String);
}

function bumpPostVersion(postId) {
  const post = app.store.getById('posts', String(postId));
  if (!post) return false;

  // A monotonically increasing value avoids same-millisecond Date.now collisions.
  post.__i18nVersion = (Number(post.__i18nVersion) || 0) + 1;
  return true;
}

function bumpVisiblePosts() {
  // Used only once when the viewer changes locale while staying on a discussion.
  // Normal translation responses update only the post that was just translated.
  document.querySelectorAll('.PostStream-item[data-id]').forEach((element) => {
    bumpPostVersion(element.getAttribute('data-id'));
  });
}

function invalidateEditedPosts(discussionId, locale) {
  const known = translatedAt[discussionId]?.[locale];
  if (!known) return false;

  let edited = false;

  Object.keys(known).forEach((postId) => {
    const post = app.store.getById('posts', String(postId));
    if (!post) return;

    const editedAt = post.editedAt();
    const currentTimestamp = editedAt ? editedAt.valueOf() : 0;
    if (currentTimestamp > known[postId]) edited = true;
  });

  if (edited) {
    delete translationCache[discussionId]?.[locale];
    delete translatedAt[discussionId]?.[locale];
    delete fetched[requestKey(discussionId, locale, true)];
    delete fetched[requestKey(discussionId, locale, false)];
    delete retryAfter[requestKey(discussionId, locale, true)];
    delete retryAfter[requestKey(discussionId, locale, false)];
    bumpVisiblePosts();
  }

  return edited;
}

function applyDiscussionHero(discussion, locale = targetLanguage()) {
  const hero = document.querySelector('.DiscussionHero-title');
  if (!hero) return;

  if (!hero.dataset.i18nOriginal) {
    hero.dataset.i18nOriginal = discussion.data?.attributes?.title || hero.textContent;
  }

  const translated = sameLanguage(discussion, locale) ? null : translationsFor(discussion.id(), locale).title?.translated_text;
  const nextText = translated || hero.dataset.i18nOriginal;

  // Avoid replacing the text node on every Mithril redraw.
  if (hero.textContent !== nextText) hero.textContent = nextText;
}

function doTranslate(discussion, titleOnly = false, afterTitle = false) {
  if (!discussion) return Promise.resolve();

  const discussionId = String(discussion.id());
  const locale = targetLanguage();
  loadUiLabels(locale);

  // The list only needs the title. A discussion's title request also supplies
  // the ordered comment IDs, so retain it when the full post list is needed.
  if (titleOnly && !afterTitle && sameLanguage(discussion, locale)) return Promise.resolve();

  // Translate the title separately, then request posts one at a time. This keeps
  // slow local model calls out of long PHP/FastCGI requests.
  if (!titleOnly && !afterTitle) {
    const activeKey = `${discussionId}:${locale}`;
    activeDiscussionTranslations.add(activeKey);

    // If every comment is loaded and already in the target language, no
    // post request or spinner is necessary. Do not infer the source language
    // from the author's account locale or from a different post.
    const loadedIds = loadedCommentPostIds(discussion);
    const commentCount = Number(discussion.commentCount?.());
    if (sameLanguage(discussion, locale) && Number.isFinite(commentCount)
        && loadedIds.length === commentCount
        && loadedIds.every((id) => sameLanguagePost(id, locale))) {
      activeDiscussionTranslations.delete(activeKey);
      return Promise.resolve();
    }

    return doTranslate(discussion, true, true)
      .then(() => doTranslate(discussion, false, true))
      .finally(() => activeDiscussionTranslations.delete(activeKey));
  }

  const endpoint = apiEndpoint('/i18n/translate');
  if (!endpoint) return Promise.resolve();

  const key = requestKey(discussionId, locale, titleOnly);
  if (retryAfter[key] && retryAfter[key] > Date.now()) {
    return pending[key] || Promise.resolve();
  }

  if (fetched[key]) return pending[key] || Promise.resolve();

  fetched[key] = true;

  const requestChunk = async (postOffset) => {
    // Advance locally over known same-language posts. Offsets still refer to
    // the complete server-ordered list, so mixed-language threads work.
    if (!titleOnly && completeCommentLists[discussionId]) {
      const ids = commentPostIdsByDiscussion[discussionId];
      while (postOffset < ids.length && sameLanguagePost(ids[postOffset], locale)) postOffset += 1;
      if (postOffset >= ids.length) return;
    }
    const postId = titleOnly
      ? null
      : commentPostIdsByDiscussion[discussionId]?.[postOffset];

    let result;
    try {
      result = await enqueueTranslationRequest({
        method: 'POST',
        url: endpoint,
        body: {
          data: {
            type: 'i18n-translations',
            attributes: {
              discussion_id: Number(discussionId),
              target_lang: locale,
              title_only: titleOnly,
              post_offset: postOffset,
              post_limit: 1,
            },
          },
        },
      }, () => {
        if (postId && !sameLanguagePost(postId, locale)) setPostTranslating(postId, locale);
      });
    } finally {
      if (postId) clearPostTranslating(postId, locale);
    }

    const attrs = result?.data?.attributes;
    if (!attrs || !Array.isArray(attrs.translations)) {
      throw new Error('Translation endpoint returned an invalid response.');
    }

    if (titleOnly) {
      if (Array.isArray(attrs.comment_post_ids)) {
        commentPostIdsByDiscussion[discussionId] = attrs.comment_post_ids.map(String);
        completeCommentLists[discussionId] = true;
      } else if (!commentPostIdsByDiscussion[discussionId]) {
        // Compatibility fallback for an older server response: use comment posts
        // already loaded in Flarum's discussion store.
        commentPostIdsByDiscussion[discussionId] = loadedCommentPostIds(discussion);
      }
    }

    translationCache[discussionId] = translationCache[discussionId] || Object.create(null);
    const localeCache = translationCache[discussionId][locale] =
      translationCache[discussionId][locale] || Object.create(null);

    let changedPost = false;
    let titleChanged = false;

    attrs.translations.forEach((translation) => {
      const field = translation.post_id
        ? 'post_' + translation.post_id
        : translation.field;
      if (!field) return;

      const previous = localeCache[field];
      const changed = !previous
        || previous.translated_text !== translation.translated_text
        || previous.source_text !== translation.source_text;

      localeCache[field] = translation;
      if (!changed) return;

      if (translation.post_id) {
        // Only invalidate the model for the post whose translation changed.
        if (changed) changedPost = bumpPostVersion(translation.post_id) || changedPost;

        const post = app.store.getById('posts', String(translation.post_id));
        if (post) {
          const editedAt = post.editedAt();
          translatedAt[discussionId] = translatedAt[discussionId] || Object.create(null);
          translatedAt[discussionId][locale] = translatedAt[discussionId][locale] || Object.create(null);
          translatedAt[discussionId][locale][translation.post_id] = editedAt ? editedAt.valueOf() : 0;
        }
      } else if (field === 'title') {
        titleChanged = true;
      }
    });

    if (Array.isArray(attrs.errors) && attrs.errors.length) {
      console.error('[ani-nya-i18n] Some translations failed:', attrs.errors);
    }

    if (titleOnly) {
      if (titleChanged) {
        applyDiscussionHero(discussion, locale);
        refreshListTitles();
      }
    } else {
      // Do not bump every visible post or rewrite every list title for each
      // one-post response. Only the translated post is invalidated above.
      if (changedPost) m.redraw();

      const nextOffset = Number(attrs.next_post_offset || 0);
      if (attrs.has_more_posts) {
        if (nextOffset <= postOffset) {
          throw new Error('The server did not advance the post translation cursor.');
        }
        return requestChunk(nextOffset);
      }
    }
  };

  const request = requestChunk(0).then(() => {
    delete retryAfter[key];
  }).catch((error) => {
    // Do not retry immediately on every Mithril redraw after a slow provider failure.
    delete fetched[key];
    retryAfter[key] = Date.now() + 60000;
    console.error('[ani-nya-i18n] Translation request failed; retry suppressed for 60s:', error);
  });

  pending[key] = request.finally(() => {
    delete pending[key];
  });

  return pending[key];
}

function translateIndexTitles(root = document) {
  const items = root.matches?.('.DiscussionListItem')
    ? [root]
    : Array.from(root.querySelectorAll('.DiscussionListItem'));

  const locale = targetLanguage();

  items.forEach((item) => {
    const link = item.querySelector('.DiscussionListItem-main');
    const href = link?.getAttribute('href');
    const match = href?.match(/\/d\/(\d+)/);
    if (!match) return;

    const discussionId = match[1];
    const title = item.querySelector('.DiscussionListItem-title');
    if (!title) return;

    if (!title.dataset.i18nOriginal) title.dataset.i18nOriginal = title.textContent;

    const discussion = app.store.getById('discussions', discussionId);
    const translation = sameLanguage(discussion, locale) ? null : translationsFor(discussionId, locale).title;
    const translated = translation?.translated_text;
    const original = translation?.source_text || title.dataset.i18nOriginal;
    const nextTitle = translated || title.dataset.i18nOriginal;

    // Reassigning textContent creates DOM mutations even when the text is equal.
    if (title.textContent !== nextTitle) title.textContent = nextTitle;

    let subtitle = link.querySelector('.I18n-original-title');

    if (translated && original && original !== translated) {
      if (!subtitle) {
        subtitle = document.createElement('span');
        subtitle.className = 'I18n-original-title';
        subtitle.style.cssText = 'font-size:0.75em;color:#999;display:block;margin-top:2px';
        title.parentNode.insertBefore(subtitle, title.nextSibling);
      }

      if (subtitle.textContent !== original) subtitle.textContent = original;
    } else if (subtitle) {
      subtitle.remove();
    }
  });
}

function translateShoutbox() {
  // Discussion translation has priority; do not build a backlog of shoutbox
  // requests while a long discussion is being translated.
  if (activeDiscussionTranslations.size || shoutboxRequestPending) return;

  const locale = targetLanguage();
  const endpoint = apiEndpoint('/i18n/translate');
  if (!endpoint) return;

  const elements = document.querySelectorAll('.ShoutboxWidget-message-text');

  // Process at most one message per completed request. The previous forEach
  // queued every message at once, which could create a large slow-request backlog.
  for (const element of elements) {
    if (element.dataset.i18nLocale === locale || element.dataset.i18nPending === locale) continue;
    if (Number(element.dataset.i18nRetryAfter || 0) > Date.now()) continue;

    const original = element.dataset.i18nOriginal || element.textContent.trim();
    if (!original || original.length < 2) continue;

    element.dataset.i18nOriginal = original;
    element.dataset.i18nPending = locale;

    const oldSubtitle = element.parentNode?.querySelector('.I18n-shoutbox-original');
    if (oldSubtitle) oldSubtitle.remove();

    if (element.textContent !== original) element.textContent = original;

    shoutboxRequestPending = true;
    enqueueTranslationRequest({
      method: 'POST',
      url: endpoint,
      body: {
        data: {
          type: 'i18n-translations',
          attributes: {
            raw_text: original,
            target_lang: locale,
          },
        },
      },
    }).then((result) => {
      const translated = result?.data?.attributes?.translated_text;
      if (typeof translated !== 'string' || !translated.trim()) {
        element.dataset.i18nRetryAfter = String(Date.now() + 60000);
        return;
      }

      // Mark even unchanged results as completed, otherwise they are requested forever.
      element.dataset.i18nLocale = locale;
      if (translated === original) return;

      if (element.textContent !== translated) element.textContent = translated;

      if (element.parentNode) {
        const subtitle = document.createElement('span');
        subtitle.className = 'I18n-shoutbox-original';
        subtitle.style.cssText = 'font-size:0.75em;color:#999;display:block;margin-top:2px';
        subtitle.textContent = original;
        element.parentNode.insertBefore(subtitle, element.nextSibling);
      }
    }).catch((error) => {
      element.dataset.i18nRetryAfter = String(Date.now() + 60000);
      console.error('[ani-nya-i18n] Shoutbox translation failed; retry suppressed for 60s:', error);
    }).finally(() => {
      delete element.dataset.i18nPending;
      shoutboxRequestPending = false;
    });

    break;
  }
}

export default [];

app.initializers.add('ani-nya-i18n', () => {
  setTimeout(startUiLabelLoadWhenReady, 0);

  extend(DiscussionPage.prototype, ['oncreate', 'onupdate'], function () {
    const discussion = this.discussion;
    if (!discussion) return;

    const discussionId = String(discussion.id());
    const locale = targetLanguage();
    const key = `${discussionId}:${locale}`;

    // onupdate fires on every Mithril redraw. Start translation and scan edits
    // only when entering a different discussion or changing the selected locale.
    if (activeDiscussionKey === key) return;

    const localeChanged = currentDiscussionId === discussionId
      && lastActiveLocale !== null
      && lastActiveLocale !== locale;

    currentDiscussionId = discussionId;
    activeDiscussionKey = key;
    lastActiveLocale = locale;

    const invalidated = invalidateEditedPosts(discussionId, locale);
    if (localeChanged && !invalidated) bumpVisiblePosts();
    if (localeChanged || invalidated) m.redraw();
    applyDiscussionHero(discussion, locale);
    doTranslate(discussion, false);
  });

  extend(CommentPost.prototype, 'oninit', function () {
    if (!this.subtree) return;
    this.subtree.check(() => this.attrs?.post?.__i18nVersion || 0);
  });

  // Do not override CommentPost.onbeforeupdate here. The subtree.check hook above
  // already tracks __i18nVersion; returning true for every translated post forced
  // all translated posts through every global redraw and caused heavy DOM churn.

  extend(CommentPost.prototype, 'headerItems', function (items) {
    const post = this.attrs?.post;
    if (!post) return;

    const postId = String(post.id());
    const locale = targetLanguage();
    if (sameLanguage(post, locale)) return;
    const translatingLocale = translatingPostLocales[postId];

    if (translatingLocale === locale) {
      const label = translatingLabel(locale);
      items.add('i18n-translation-status', m('span', {
        className: 'I18n-translation-status I18n-translation-pending',
        role: 'status',
        'aria-live': 'polite',
        'aria-label': label,
        title: label,
      }, [
        m('i.fas.fa-spinner.fa-spin', { 'aria-hidden': 'true' }),
        m('span', label),
      ]));
      return;
    }

    const discussionId = post.discussion()?.id() || currentDiscussionId;
    if (!discussionId) return;

    const translation = translationsFor(String(discussionId), locale)['post_' + postId];
    if (!translation?.translated_text) return;

    const label = translatedNoticeLabel(locale);
    items.add('i18n-translation-status', m('span', {
      className: 'I18n-translation-status I18n-translation-complete',
      role: 'note',
      'aria-label': label,
      title: label,
    }, [
      m('i.fas.fa-language', { 'aria-hidden': 'true' }),
      m('span', label),
    ]));
  });

  extend(CommentPost.prototype, 'content', function (items) {
    if (this.isEditing()) return;

    const post = this.attrs.post;
    if (!post) return;

    const postId = post.id();
    const discussionId = post.discussion()?.id() || currentDiscussionId;
    if (!discussionId) return;

    if (sameLanguage(post, targetLanguage())) return;
    const translation = translationsFor(discussionId)['post_' + postId];
    if (!translation?.translated_text) return;

    let originalHtml = '';

    items.forEach((item) => {
      if (item?.attrs && 'contentHtml' in item.attrs) {
        originalHtml = item.attrs.contentHtml || '';
        item.attrs.contentHtml = translation.translated_text;
      }
    });

    if (originalHtml) {
      items.push(
        m('details', {
          className: 'I18n-original',
          style: 'border-left:3px solid #ccc;padding:8px;margin-top:8px;font-size:0.9em;color:#999',
        }, [
          m('summary', {
            style: 'cursor:pointer;user-select:none',
          }, originalLabel(targetLanguage())),
          m('div', {
            style: 'margin-top:8px',
            innerHTML: originalHtml,
          }),
        ])
      );
    }
  });

  refreshListTitles = translateIndexTitles;

  extend(DiscussionListItem.prototype, ['oncreate', 'onupdate'], function () {
    const discussion = this.attrs?.discussion;

    // DiscussionPage requests its own title, but tag/index lists do not. Request
    // the title here as well so cached DB translations are loaded and missing
    // titles are generated on demand. doTranslate deduplicates repeated redraws.
    if (discussion) doTranslate(discussion, true);

    translateIndexTitles(this.element);
  });

  setTimeout(() => {
    setInterval(translateShoutbox, 10000);
  }, 1000);
});
