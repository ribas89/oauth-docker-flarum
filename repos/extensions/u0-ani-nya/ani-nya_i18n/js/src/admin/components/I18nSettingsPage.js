import ExtensionPage from 'flarum/admin/components/ExtensionPage';
import Button from 'flarum/common/components/Button';

class TranslationSettingsPage extends ExtensionPage {
  oninit(vnode) {
    super.oninit(vnode);
    this.discussionId = '';
    this.loading = false;
    this.message = '';
  }

  formatError(error) {
    const response = error?.response || {};
    const payload = response.responseText ? (() => {
      try { return JSON.parse(response.responseText); } catch (_) { return {}; }
    })() : {};

    return payload.message
      || payload.error
      || response.errors?.[0]?.detail
      || error?.message
      || 'Unknown request error';
  }

  callAdmin(action, body = {}) {
    this.loading = true;
    this.message = '';
    m.redraw();

    app.request({
      method: 'POST',
      url: app.forum.attribute('apiUrl') + action,
      body,
    }).then((result) => {
      this.loading = false;
      this.message = JSON.stringify(result.data, null, 2);
      m.redraw();
    }).catch((error) => {
      this.loading = false;
      this.message = 'Error: ' + this.formatError(error);
      m.redraw();
    });
  }

  async fillAll() {
    if (this.loading) return;

    this.loading = true;
    this.message = 'Starting translation of all installed languages...';
    m.redraw();

    const totals = {
      discussions: 0,
      total: 0,
      tasks: 0,
      translated: 0,
      skipped: 0,
      failed: 0,
      errors: [],
      locales: [],
    };

    let afterId = 0;
    let taskOffset = 0;
    let hasMore = true;

    try {
      while (hasMore) {
        const result = await app.request({
          method: 'POST',
          url: app.forum.attribute('apiUrl') + '/i18n/admin/fill-all',
          body: { after_id: afterId, task_offset: taskOffset, limit: 1 },
        });

        const data = result?.data || {};
        totals.total = Number(data.total || totals.total);
        totals.discussions += Number(data.completed_discussions || 0);
        totals.tasks += Number(data.processed_tasks || 0);
        totals.translated += Number(data.translated || 0);
        totals.skipped += Number(data.skipped || 0);
        totals.failed += Number(data.failed || 0);
        totals.locales = data.locales || totals.locales;
        if (totals.errors.length < 100) {
          totals.errors.push(...(data.errors || []).slice(0, 100 - totals.errors.length));
        }

        afterId = Number(data.next_after_id || afterId);
        taskOffset = Number(data.next_task_offset || 0);
        hasMore = Boolean(data.has_more);

        this.message =
          'Progress: ' + totals.discussions + '/' + totals.total + ' discussions completed; ' +
          totals.tasks + ' translation tasks processed. ' +
          'Saved: ' + totals.translated + '. Skipped: ' + totals.skipped + '. ' +
          'Errors: ' + totals.failed + '. Languages: ' + totals.locales.join(', ');
        m.redraw();

        if (hasMore && Number(data.processed_tasks || 0) === 0
          && Number(data.completed_discussions || 0) === 0) {
          throw new Error('The server returned an empty batch while more translations remain.');
        }
      }

      this.message =
        'Completed. ' + totals.discussions + '/' + totals.total + ' discussions completed. ' +
        totals.tasks + ' translation tasks processed; ' + totals.translated +
        ' fields translated, ' + totals.skipped + ' skipped, ' + totals.failed +
        ' errors. Languages: ' + totals.locales.join(', ') +
        (totals.errors.length ? '\n\nFirst errors:\n' + JSON.stringify(totals.errors.slice(0, 10), null, 2) : '');
    } catch (error) {
      this.message = 'Translation stopped: ' + this.formatError(error);
    } finally {
      this.loading = false;
      m.redraw();
    }
  }

  async fillDiscussion() {
    if (this.loading || !this.discussionId) return;

    this.loading = true;
    this.message = 'Starting translation for discussion #' + this.discussionId + '...';
    m.redraw();

    const totals = { tasks: 0, translated: 0, skipped: 0, failed: 0, errors: [], locales: [] };
    let taskOffset = 0;
    let hasMore = true;

    try {
      while (hasMore) {
        const result = await app.request({
          method: 'POST',
          url: app.forum.attribute('apiUrl') + '/i18n/admin/fill-discussion',
          body: {
            discussion_id: Number(this.discussionId),
            task_offset: taskOffset,
            limit: 1,
          },
        });

        const data = result?.data || {};
        totals.tasks += Number(data.processed_tasks || 0);
        totals.translated += Number(data.translated || 0);
        totals.skipped += Number(data.skipped || 0);
        totals.failed += Number(data.failed || 0);
        totals.locales = data.locales || totals.locales;
        if (totals.errors.length < 100) {
          totals.errors.push(...(data.errors || []).slice(0, 100 - totals.errors.length));
        }

        taskOffset = Number(data.next_task_offset || 0);
        hasMore = Boolean(data.has_more);

        this.message =
          'Discussion #' + this.discussionId + ': ' + totals.tasks +
          ' tasks processed. Saved: ' + totals.translated + '. Skipped: ' +
          totals.skipped + '. Errors: ' + totals.failed + '. Languages: ' +
          totals.locales.join(', ');
        m.redraw();

        if (hasMore && Number(data.processed_tasks || 0) === 0) {
          throw new Error('The server returned an empty batch while more translations remain.');
        }
      }

      this.message =
        'Completed discussion #' + this.discussionId + '. ' + totals.translated +
        ' fields translated, ' + totals.skipped + ' skipped, ' + totals.failed +
        ' errors. Languages: ' + totals.locales.join(', ') +
        (totals.errors.length ? '\n\nFirst errors:\n' + JSON.stringify(totals.errors.slice(0, 10), null, 2) : '');
    } catch (error) {
      this.message = 'Translation stopped: ' + this.formatError(error);
    } finally {
      this.loading = false;
      m.redraw();
    }
  }

  content() {
    return m('div', { className: 'I18nSettingsPage' },
      m('div', { className: 'container' },
        m('h2', null, 'Auto Translate Settings'),

        this.buildSettingComponent({
          setting: 'ani-nya-i18n.auto_translate',
          label: 'Enable On-Demand Translation',
          type: 'switch',
          help: 'When enabled, a discussion is translated into the language selected by the person viewing it.',
        }),

        this.buildSettingComponent({
          setting: 'ani-nya-i18n.guest_translate',
          label: 'Allow Guest On-Demand Translation',
          type: 'switch',
          help: 'Allow visitors who are not logged in to generate translations. Disable this to serve cached translations to guests only.',
        }),

        this.buildSettingComponent({
          setting: 'ani-nya-i18n.engine',
          label: 'Translation Engine',
          type: 'select',
          options: {
            openai: 'OpenAI',
            deepl: 'DeepL',
            google: 'Google Cloud Translate',
            yandex: 'Yandex Translate',
            baidu: 'Baidu Translate',
            libre: 'LibreTranslate',
            free_google: 'Free Google Translate',
          },
        }),

        m('div', { className: 'helpText' },
          'Target language is auto-detected from each user\'s language preference (forum language dropdown).'
        ),

        m('hr'),

        m('h3', null, 'OpenAI'),

        this.buildSettingComponent({
          setting: 'ani-nya-i18n.openai_key',
          label: 'OpenAI API Key',
          type: 'text',
        }),

        this.buildSettingComponent({
          setting: 'ani-nya-i18n.openai_model',
          label: 'OpenAI Model',
          type: 'text',
        }),

        this.buildSettingComponent({
          setting: 'ani-nya-i18n.openai_base_url',
          label: 'OpenAI Base URL',
          type: 'text',
        }),

        this.buildSettingComponent({
          setting: 'ani-nya-i18n.openai_prompt',
          label: 'Translation Prompt',
          type: 'textarea',
          help: 'Use {target_lang} for the target language name and {text} for the text to translate',
        }),

        m('h3', null, 'Google Cloud Translate'),

        this.buildSettingComponent({
          setting: 'ani-nya-i18n.google_key',
          label: 'Google API Key',
          type: 'text',
        }),

        m('h3', null, 'DeepL'),

        this.buildSettingComponent({
          setting: 'ani-nya-i18n.deepl_key',
          label: 'DeepL API Key',
          type: 'text',
        }),

        m('h3', null, 'Yandex Translate'),

        this.buildSettingComponent({
          setting: 'ani-nya-i18n.yandex_key',
          label: 'Yandex API Key',
          type: 'text',
        }),

        m('h3', null, 'Baidu Translate'),

        this.buildSettingComponent({
          setting: 'ani-nya-i18n.baidu_appid',
          label: 'App ID',
          type: 'text',
        }),

        this.buildSettingComponent({
          setting: 'ani-nya-i18n.baidu_secret',
          label: 'Secret Key',
          type: 'text',
        }),

        m('h3', null, 'LibreTranslate'),

        this.buildSettingComponent({
          setting: 'ani-nya-i18n.libre_url',
          label: 'LibreTranslate URL',
          type: 'text',
          help: 'Default: https://libretranslate.com',
        }),

        this.buildSettingComponent({
          setting: 'ani-nya-i18n.libre_key',
          label: 'API Key (optional)',
          type: 'text',
          help: 'Required for managed instances, optional for self-hosted. When OpenAI is selected, this URL is also used automatically as a fallback for rate limits (429), temporary server errors (5xx), and connection/timeouts.',
        }),

        m('h3', null, 'Free Google Translate'),

        m('div', { className: 'helpText' },
          'No configuration needed. Uses Google Translate internal API (free, no key required). Rate limited (~100 req/min).'
        ),

        this.submitButton(),

        m('hr'),

        m('h3', null, 'Manage Translations'),

        m('div', { className: 'helpText' },
          'Fill Missing Translations processes every installed Flarum language and always includes English (en).'
        ),

        m('div', { className: 'I18nAdminActions' },
          m('div', { className: 'I18nAdminRow' },
            Button.component({
              className: 'Button Button--primary',
              loading: this.loading,
              onclick: () => this.callAdmin('/i18n/admin/clear-all'),
            }, 'Clear All Translations'),
            Button.component({
              className: 'Button Button--primary',
              loading: this.loading,
              onclick: () => this.fillAll(),
            }, 'Fill Missing Translations')
          ),
          m('div', { className: 'I18nAdminRow' },
            m('input', {
              className: 'FormControl',
              type: 'number',
              placeholder: 'Discussion ID',
              value: this.discussionId,
              oninput: (e) => { this.discussionId = e.target.value; },
            }),
            Button.component({
              className: 'Button Button--danger',
              loading: this.loading,
              disabled: !this.discussionId,
              onclick: () => this.callAdmin('/i18n/admin/clear-discussion', { discussion_id: Number(this.discussionId) }),
            }, 'Clear'),
            Button.component({
              className: 'Button Button--primary',
              loading: this.loading,
              disabled: !this.discussionId,
              onclick: () => this.fillDiscussion(),
            }, 'Fill')
          ),
          this.message ? m('div', { className: 'I18nAdminMessage' }, this.message) : null
        ),

        m('hr'),

        m('div', { className: 'I18nCopyright' },
          m('p', null, 'Plugin developed by ', m('a', { href: 'https://f.ani-nya.com', target: '_blank' }, 'https://f.ani-nya.com')),
          m('p', null, 'BNB Chain: ', m('code', null, '0xEef952A66bd9116236E9C23Ca6f12272FA53c7Ce'))
        )
      )
    );
  }
}

export default TranslationSettingsPage;
