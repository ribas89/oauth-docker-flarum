const assert = require('node:assert/strict');
const vm = require('node:vm');
const fs = require('node:fs');
const path = require('node:path');
const code = fs.readFileSync(path.join(__dirname, '../js/dist/forum.js'), 'utf8');
async function test(locale, titleLanguage, sources, expectedOffsets, expectedTitleRequests) {
  const calls = [], hooks = new Map(), posts = {};
  const ids = sources.map((_, i) => String(i + 1));
  const discussion = { id: () => '14', attribute: () => titleLanguage, postIds: () => ids, commentCount: () => ids.length };
  ids.forEach((id, i) => posts[id] = { id: () => id, attribute: () => sources[i], contentType: () => 'comment', discussion: () => discussion, editedAt: () => null });
  class DiscussionPage {} class DiscussionListItem {} class CommentPost {}
  let init;
  const app = { data: {locale}, forum: {attribute: () => '/api'}, initializers: {add: (_, fn) => init = fn}, store: {getById: (type, id) => type === 'posts' ? posts[id] : discussion}, request: async ({body}) => {
    const a = body.data.attributes; calls.push(a);
    if (a.title_only) return {data:{attributes:{translations:[], comment_post_ids:ids}}};
    if (a.label_key || a.cache_only) return {data:{attributes:{labels:{},may_generate:false}}};
    const next = a.post_offset + 1;
    return {data:{attributes:{translations:[], next_post_offset:next, has_more_posts:next < ids.length}}};
  }};
  const modules = {'common/extend': {extend: (proto, names, fn) => { for (const name of [names].flat()) hooks.set(proto.constructor.name + ':' + name, fn); }}, 'forum/app':app,'forum/components/DiscussionPage':DiscussionPage,'forum/components/DiscussionListItem':DiscussionListItem,'forum/components/CommentPost':CommentPost};
  const m = (...args) => args; m.redraw = () => {};
  const sandbox = {flarum:{reg:{get:(_, key)=>modules[key]}}, module:{exports:{}}, document:{querySelector:()=>null, querySelectorAll:()=>[]}, m, console, setTimeout:()=>{}, setInterval:()=>{}};
  vm.runInNewContext(code, sandbox); init();
  hooks.get('DiscussionPage:oncreate').call({discussion});
  await new Promise(resolve => setImmediate(resolve));
  const postCalls = calls.filter(a => a.title_only === false);
  assert.deepEqual(postCalls.map(a => a.post_offset), expectedOffsets);
  assert.equal(calls.filter(a => a.title_only === true).length, expectedTitleRequests);
  for (const id of ids.filter((id, i) => sources[i] === 'en')) {
    if (!locale.startsWith('en')) continue;
    const items = {add:()=>{throw Error('same-language spinner or badge shown');}};
    hooks.get('CommentPost:headerItems').call({attrs:{post:posts[id]}}, items);
  }
}
(async()=>{
  await test('en','en',['en'],[],0);
  await test('en-US','en',['en','es','en','fr'],[1,3],1);
  await test('en','',['en'],[],1); // short/unknown title, matching post
  await test('en','en',['','es'],[0,1],1); // unknown must not be skipped
  console.log('Frontend same-language and mixed-offset tests passed.');
})().catch(e=>{console.error(e);process.exitCode=1;});
