const assert = require('node:assert/strict');

// Hook contracts use the real source with simulated React state and transport.
async function runtime({ load, React }) {
  const user = { id: '7', username: 'QA Reader', avatar: '' };
  function harness() {
    const slots = [],
      requests = [];
    let cursor = 0,
      mutations = 0,
      finish,
      auth = 0;
    const hooks = {
      ...React,
      useState(initial) {
        const index = cursor++;
        if (!(index in slots)) slots[index] = typeof initial === 'function' ? initial() : initial;
        return [
          slots[index],
          (value) => {
            mutations++;
            slots[index] = typeof value === 'function' ? value(slots[index]) : value;
          },
        ];
      },
      useRef(initial) {
        const index = cursor++;
        return (slots[index] ||= { current: initial });
      },
      useCallback: (callback) => callback,
    };
    const seed = [{ id: '1', postId: '42', content: 'Existing comment', replies: [] }];
    const useComments = load('src/hooks/useComments.ts', hooks, {
      '../config/site.config': { API: { saveComments: '/fixture/comments' } },
      '../utils/security': { setCsrfToken() {} },
      '../utils/api': {
        vonFetch: async (url, options) => {
          requests.push({ url, ...JSON.parse(options.body) });
          return new Promise((resolve) => {
            finish = (result) =>
              resolve({ status: result.success ? 200 : 400, json: async () => result });
          });
        },
      },
    }).useComments;
    const draw = () => {
      cursor = 0;
      return useComments(seed);
    };
    const invoke = (kind, content, identity = user) =>
      kind === 'comment'
        ? draw().handleAddComment('42', content, identity, () => auth++)
        : draw().handleReplyComment('1', content, identity, () => auth++);
    return {
      draw,
      invoke,
      requests,
      finish: (result) => finish(result),
      mutations: () => mutations,
      auth: () => auth,
    };
  }
  let cases = 0;
  for (const kind of ['comment', 'reply']) {
    for (const content of ['', 'aa', '😀'.repeat(9), 'x'.repeat(5001), '😀'.repeat(5001)]) {
      const test = harness(),
        original = JSON.stringify(test.draw().comments);
      const rejection = assert.rejects(test.invoke(kind, content), /Comment is too (short|long)/);
      assert.equal(test.mutations(), 0, 'Invalid text cannot even schedule an optimistic update');
      assert.equal(test.requests.length, 0, 'Invalid text cannot call the server');
      await rejection;
      assert.equal(JSON.stringify(test.draw().comments), original);
      cases++;
    }
    for (const content of [
      '1234567890',
      '😀'.repeat(10),
      'x'.repeat(5000),
      '&<>"\'12345',
      '        aa',
    ]) {
      const test = harness(),
        pending = test.invoke(kind, content);
      assert.equal(test.requests.length, 1);
      assert.equal(test.requests[0].content, content, 'Do not trim or encode content differently');
      assert.equal(test.requests[0].postId, '42');
      if (kind === 'reply') assert.equal(test.requests[0].parentId, '1');
      test.finish({ success: true, id: '99' });
      await pending;
      const saved =
        kind === 'comment' ? test.draw().comments.at(-1) : test.draw().comments[0].replies[0];
      assert.equal(saved.id, '99');
      assert.equal(saved.content, content);
      cases++;
    }
    const denied = harness();
    await assert.rejects(denied.invoke(kind, '1234567890', null), /Please sign in/);
    assert.equal(denied.auth(), 1);
    assert.equal(denied.mutations(), 0);
    assert.equal(denied.requests.length, 0);
    const rejected = harness(),
      original = JSON.stringify(rejected.draw().comments);
    const pending = rejected.invoke(kind, 'Valid comment still rejected');
    rejected.finish({ success: false, error: 'Controlled rejection' });
    await assert.rejects(pending, /Controlled rejection/);
    assert.equal(
      JSON.stringify(rejected.draw().comments),
      original,
      'Other server failures still roll back'
    );
    cases += 2;
  }
  console.log(
    `PASS Comment validation runtime: ${cases} add/reply invalid, Unicode, exact limits, raw-text, auth and rejection cases. Hook simulation; no database.`
  );
}

// Actual browser form, hook and toast. Every comment response is synthetic.
const fixture = `
import React,{useLayoutEffect} from 'react';
import {createRoot} from 'react-dom/client';
import toast,{Toaster} from 'react-hot-toast';
import {VpComments} from '/src/plugins/von-core/features/public/components/Comments.tsx';
import {useComments} from '/src/hooks/useComments.ts';
import {setCsrfToken} from '/src/utils/security.ts';
import '/src/index.css';
const params=new URLSearchParams(location.search),dark=params.get('dark')==='1';
document.documentElement.classList.toggle('dark',dark);
document.body.style.background=dark?'#101217':'#fdfdfd';
document.body.style.color=dark?'#f5f5f5':'#202020';
setCsrfToken('isolated-comment-fixture');
window.__requests=[];window.__history=[];window.__clearToast=()=>toast.remove();
window.fetch=async(input,options={})=>{
 window.__requests.push({url:String(input),body:JSON.parse(options.body)});
 return new Promise(resolve=>{window.__finish=(success)=>resolve(new Response(JSON.stringify(success?{success:true,id:'99',...window.__reply}:{success:false,error:'Controlled server rejection'}),{status:success?200:400,headers:{'Content-Type':'application/json'}}));});
};
const user={id:'7',username:'QA Reader',email:'qa@example.invalid',avatar:'/qa-avatar.svg'};
const seed=Array.from({length:3},(_,i)=>({id:String(i+1),postId:'42',username:'QA Reader',content:'Existing fixture comment '+i,createdAt:'2026-11-30T00:00:00Z',likes:i?0:4,liked:i===0,replies:[],userAvatar:user.avatar}));
const settings={discussionEnabled:true,timeZone:'UTC',theme:{borderRadius:'12px',primaryColor:'#155dfc'}};
function Fixture(){
 const {comments,handleAddComment,handleReplyComment,handleLikeComment}=useComments(seed);
 useLayoutEffect(()=>{window.__history.push(comments.map(c=>({id:c.id,replies:c.replies?.length||0})));window.__ready=true;},[comments]);
 return <><Toaster position="top-right"/><article style={{height:1300}}>Fixture article</article>
 <section id="qa-comments" style={{maxWidth:900,margin:'0 auto'}}>
 <VpComments comments={comments} user={user} settings={settings} onLogin={()=>{throw Error('Unexpected auth')}} onAddComment={text=>handleAddComment('42',text,user,()=>{})} onReplyComment={(id,text)=>handleReplyComment(id,text,user,()=>{})} onLikeComment={handleLikeComment}/>
 </section><footer id="qa-footer" style={{height:260,background:dark?'#07090e':'#e8ebef'}}>Fixture footer</footer></>;
}
createRoot(document.getElementById('root')).render(<Fixture/>);
`;

function responseFor(value) {
  const url = new URL(value);
  if (url.hostname !== '127.0.0.1' || url.pathname !== '/qa-avatar.svg') return null;
  return {
    responseCode: 200,
    responseHeaders: [{ name: 'Content-Type', value: 'image/svg+xml' }],
    body: Buffer.from('<svg xmlns="http://www.w3.org/2000/svg" width="40" height="40"/>').toString(
      'base64'
    ),
  };
}

async function verify({ send, evaluate, evaluateFunction, wait, port, errors }) {
  let cases = 0;
  await send('Fetch.enable', { patterns: [{ urlPattern: '*' }] });
  const frame = () =>
    evaluate('new Promise(resolve=>requestAnimationFrame(()=>requestAnimationFrame(resolve)))');
  const click = async (selector) => {
    const point = await evaluateFunction(
      "function(selector){const e=document.querySelector(selector);e.scrollIntoView({block:'center'});const r=e.getBoundingClientRect();return {x:r.x+r.width/2,y:r.y+r.height/2};}",
      selector
    );
    await send('Input.dispatchMouseEvent', {
      type: 'mousePressed',
      button: 'left',
      clickCount: 1,
      ...point,
    });
    await send('Input.dispatchMouseEvent', {
      type: 'mouseReleased',
      button: 'left',
      clickCount: 1,
      ...point,
    });
  };
  const fill = async (selector, text) => {
    await evaluateFunction(
      "function(selector,text){const input=document.querySelector(selector);Object.getOwnPropertyDescriptor(input.tagName==='TEXTAREA'?HTMLTextAreaElement.prototype:HTMLInputElement.prototype,'value').set.call(input,text);input.dispatchEvent(new Event('input',{bubbles:true}));}",
      selector,
      text
    );
    await frame();
  };
  const valueOf = (selector) =>
    evaluateFunction(
      'function(selector){return document.querySelector(selector).value;}',
      selector
    );
  const geometry = () =>
    evaluate(
      `({footer:document.querySelector('#qa-footer').getBoundingClientRect().top+scrollY,history:window.__history.length,requests:window.__requests.length,navigations:performance.getEntriesByType('navigation').length,retained:window.__form===document.querySelector('form')&&window.__form.isConnected})`
    );
  for (const base of ['', '/zangetsu'])
    for (const dark of [false, true]) {
      await send('Page.navigate', {
        url: 'http://127.0.0.1:' + port + base + '/admin/qa-avatar?dark=' + (dark ? '1' : '0'),
      });
      await wait('Boolean(window.__ready&&document.querySelector("textarea"))');
      await frame();
      await evaluate('window.__form=document.querySelector("form");true');
      const literalText =
        '</script><script>window.__qaCodeInjection=true</script>\n' +
        String.fromCharCode(39, 34, 96, 92, 0x2028, 0x2029) +
        ' 😀';
      await fill('textarea', literalText);
      assert.equal(await valueOf('textarea'), literalText, 'Browser arguments retain literal text');
      assert.equal(
        await evaluate('window.__qaCodeInjection'),
        undefined,
        'Text cannot become code'
      );
      await fill('textarea', '');
      for (const kind of ['comment', 'reply']) {
        if (kind === 'reply') {
          await evaluate(
            `(()=>{const buttons=[...document.querySelectorAll('#qa-comments button')];buttons.find(b=>b.textContent.trim()==='Reply').click();})()`
          );
          await wait('Boolean(document.querySelector("input[aria-label=Reply]"))');
        }
        const input = kind === 'comment' ? 'textarea' : 'input[aria-label=Reply]';
        const button =
          kind === 'comment' ? 'button[type=submit]' : 'input[aria-label=Reply] + button';
        for (const text of ['aa', '😀'.repeat(9), 'x'.repeat(5001)]) {
          await evaluate('window.__clearToast()');
          await fill(input, text);
          const before = await geometry();
          await click(button);
          await wait('document.body.textContent.includes("Comment is too")');
          await frame();
          const after = await geometry();
          assert.equal(after.history, before.history, 'Rejected text must not alter comments');
          assert.equal(
            after.requests,
            before.requests,
            'Rejected text must not contact the server'
          );
          assert.equal(after.footer, before.footer, 'Rejected text must not shift footer');
          assert.equal(after.navigations, before.navigations);
          assert.equal(after.retained, true);
          assert.equal(await valueOf(input), text);
          cases++;
        }
        await fill(input, '😀'.repeat(10));
        const before = await geometry();
        await click(button);
        await wait('window.__requests.length===' + (before.requests + 1));
        await evaluate('window.__finish(false)');
        await wait('document.body.textContent.includes("Controlled server rejection")');
        await frame();
        assert.equal(await valueOf(input), '😀'.repeat(10));
        assert.equal((await geometry()).footer, before.footer, 'Other failures restore geometry');
        await fill(input, '1234567890');
        await click(button);
        await wait('window.__requests.length===' + (before.requests + 2));
        await evaluate('window.__finish(true)');
        if (kind === 'comment') {
          await wait('document.querySelector("textarea").value===""');
          await frame();
          assert.equal(
            await evaluate(
              'document.querySelector("#qa-comments").innerText.includes("1234567890")'
            ),
            true,
            'The author sees a new comment even when it starts another page'
          );
        } else await wait('!document.querySelector("input[aria-label=Reply]")');
        cases += 2;
      }
      // The heart belongs to the signed-in account and follows the server's answer.
      const likes = () =>
        evaluate(
          `[...document.querySelectorAll('#qa-comments button')].filter(b=>/Like/.test(b.textContent)&&b.querySelector('svg')).map(b=>b.textContent.trim()+(b.querySelector('svg').classList.contains('fill-current')?'*':''))`
        );
      const like = async (reply) => {
        const sent = (await geometry()).requests;
        await evaluate('window.__reply=' + JSON.stringify(reply));
        await evaluate(
          `[...document.querySelectorAll('#qa-comments button')].find(b=>/Like/.test(b.textContent)&&b.querySelector('svg')).click()`
        );
        await wait('window.__requests.length===' + (sent + 1));
        const delta = await evaluate('window.__requests.at(-1).body.delta');
        await evaluate('window.__finish(true)');
        await frame();
        return delta;
      };
      await evaluate(
        "localStorage.setItem('voncms_liked_comments',JSON.stringify(['1','2','3','99']));[...document.querySelectorAll('#qa-comments button')].find(b=>b.textContent.trim()==='1').click()"
      );
      await frame();
      assert.deepEqual(await likes(), ['4 Likes*', 'Like', 'Like']);
      assert.equal(await like({ likes: 3, liked: false }), -1);
      assert.deepEqual(await likes(), ['3 Likes', 'Like', 'Like']);
      assert.equal(await like({ likes: 9, liked: true }), 1);
      assert.deepEqual(await likes(), ['9 Likes*', 'Like', 'Like'], 'The server count wins');
      await evaluate('window.__clearToast()');
      await fill('textarea', 'A comment held for review');
      await evaluate(
        "window.__reply={id:'100',status:'pending',message:'Comment submitted for review'}"
      );
      const held = (await geometry()).requests;
      await click('button[type=submit]');
      await wait('window.__requests.length===' + (held + 1));
      await evaluate('window.__finish(true)');
      await wait('document.body.textContent.includes("Comment submitted for review")');
      cases += 4;
    }
  assert.deepEqual(errors, []);
  console.log(
    `PASS Comment browser: ${cases} real add/reply cases across root/subfolder and light/dark; invalid text retains draft/form/footer with no request, valid text still submits and other server failures retain drafts. Synthetic transport; no installed CMS writes.`
  );
}

// Actual moderation UI, with an isolated endpoint and disposable comments.
const discussionFixture = `
import React from 'react';
import {createRoot} from 'react-dom/client';
import DiscussionManager from '/src/plugins/von-core/features/discussion/DiscussionManager.tsx';
import '/src/index.css';
const statuses=['pending','approved','spam'];
const rows=Array.from({length:23},(_,i)=>({
 id:String(i+1),postId:'42',status:i===22?'pending':statuses[i%3],username:'QA Reader',userAvatar:'/qa-avatar.svg',
 content:i===22?'Separate comment':'Archive fixture '+(i+1),createdAt:'2026-11-30T00:00:00Z',likes:0
}));
window.__discussionReads=[];
window.fetch=async(input)=>{
 const url=new URL(String(input),location.href);
 if(url.origin!==location.origin||!url.pathname.endsWith('/api/get_comments.php')){
   throw Error('Unexpected request in the moderation fixture');
 }
 const search=url.searchParams.get('search'),status=url.searchParams.get('status');
 const page=Number(url.searchParams.get('page')),limit=Number(url.searchParams.get('limit'));
 window.__discussionReads.push({search,status,page,limit});
 if(window.__discussionHold){
   window.__discussionHold=false;
   const statusCode=await new Promise(resolve=>{window.__discussionRespond=resolve;});
   if(statusCode!==200)return Response.json({success:false},{status:statusCode});
 }
 if(window.__discussionReject){
   window.__discussionReject=false;
   return Response.json({success:false});
 }
 const matches=rows.filter(row=>search?row.content.toLowerCase().includes(search.toLowerCase()):row.status===status);
 const total=matches.length,totalPages=Math.max(1,Math.ceil(total/limit));
 const resolvedPage=Math.min(page,totalPages),offset=(resolvedPage-1)*limit;
 return Response.json({success:true,comments:matches.slice(offset,offset+limit),
   meta:{total,totalPages,page:resolvedPage,limit,hasMore:resolvedPage<totalPages}});
};
createRoot(document.getElementById('root')).render(<DiscussionManager
 comments={[]} posts={[]} settings={{siteName:'Discussion QA',timeZone:'UTC'}}
 onUpdateCommentStatus={(id,status)=>{rows.find(row=>row.id===id).status=status;return true;}}
 onDeleteComment={id=>rows.splice(rows.findIndex(row=>row.id===id),1)}
/>);
`;

async function verifyDiscussion({ send, evaluate, evaluateFunction, wait, port, errors }) {
  await send('Fetch.enable', { patterns: [{ urlPattern: '*' }] });
  const bodyContains = (value) =>
    wait('document.body.textContent.includes(' + JSON.stringify(value) + ')');
  const fill = (value) =>
    evaluateFunction(
      `function(value){
        const input=document.querySelector('input[aria-label="Search comments"]');
        Object.getOwnPropertyDescriptor(HTMLInputElement.prototype,'value').set.call(input,value);
        input.dispatchEvent(new Event('input',{bubbles:true}));
      }`,
      value
    );
  const click = (selector) =>
    evaluateFunction('function(selector){document.querySelector(selector).click();}', selector);
  const clickButton = (label, selector = 'button') =>
    evaluateFunction(
      'function(label,selector){[...document.querySelectorAll(selector)].find(button=>button.textContent.trim()===label).click();}',
      label,
      selector
    );
  const reads = () => evaluate('window.__discussionReads.splice(0)');
  const read = (search = null, status = null, page = 1, limit = 20) => ({
    search,
    status,
    page,
    limit,
  });
  const search = 'Archive fixture';
  const countReads = ['pending', 'approved', 'spam'].map((status) => read(null, status, 1, 1));
  const header = 'document.querySelector("h2").nextElementSibling?.textContent';
  const alert = 'document.querySelector("[role=alert]")?.textContent';
  for (const base of ['', '/zangetsu']) {
    await send('Page.navigate', { url: 'http://127.0.0.1:' + port + base + '/admin/discussion' });
    await bodyContains('(23 total)');
    await bodyContains('Separate comment');
    assert.deepEqual(await reads(), [...countReads, read(null, 'pending')]);

    await fill(search);
    await bodyContains('22 matches');
    assert.deepEqual(await reads(), [read(search)]);

    await evaluate('window.__discussionHold=true');
    await click('button[title="Next Page"]');
    await wait(
      'Boolean(window.__discussionRespond)&&document.body.textContent.includes("Loading...")'
    );
    assert.equal(await evaluate(header), '22 matches', 'Keep the known total while paging');
    await evaluate('window.__discussionRespond(503)');
    await wait(alert + '==="Could not load search results."');
    assert.equal(
      await evaluate(header),
      undefined,
      'Avoid a false result count after HTTP failure'
    );
    assert.deepEqual(await reads(), [read(search, null, 2)]);

    await clickButton('Try again');
    await bodyContains('Archive fixture 22');
    assert.equal(await evaluate(header), '22 matches');
    assert.deepEqual(await reads(), [read(search, null, 2)]);
    await click('button[title="Previous Page"]');
    await wait('Boolean(document.querySelector(\'button[title="Mark as Spam"]\'))');
    assert.deepEqual(await reads(), [read(search)]);

    await click('button[title="Mark as Spam"]');
    await wait(
      'Boolean(document.querySelector(\'button[title="Delete"]\'))&&!document.querySelector(\'[aria-label="Updating comment status"]\')'
    );
    assert.equal(await evaluate(header), '22 matches');
    assert.deepEqual(
      await reads(),
      [read(search)],
      'Moderating during search refreshes results only'
    );
    await click('button[title="Delete"]');
    await wait('Boolean(document.querySelector(\'[role="dialog"][aria-label="Delete comment"]\'))');
    await clickButton('Delete Comment', '[role="dialog"] button');
    await bodyContains('21 matches');
    assert.deepEqual(
      await reads(),
      [read(search)],
      'Deleting during search refreshes results only'
    );

    await evaluate('window.__discussionReject=true');
    await fill('No matching words');
    await wait(alert + '==="Could not load search results."');
    assert.equal(await evaluate(header), undefined, 'Avoid a false zero on success:false');
    assert.deepEqual(await reads(), [read('No matching words')]);
    await clickButton('Try again');
    await bodyContains('No comments found');
    assert.equal(await evaluate(header), '0 matches');
    assert.deepEqual(await reads(), [read('No matching words')]);

    await clickButton('Clear');
    await bodyContains('(22 total)');
    await bodyContains('Separate comment');
    assert.deepEqual(await reads(), [...countReads, read(null, 'pending')]);
    await evaluate(`Array.from(document.querySelectorAll('button'))
      .find(button=>button.firstChild.textContent==='Spam / Banned').click()`);
    await bodyContains('Archive fixture 21');
    assert.equal(await evaluate(header), 'Manage user comments and discussions (22 total).');
    assert.deepEqual(await reads(), [read(null, 'spam')]);
  }
  assert.deepEqual(errors, []);
  console.log(
    'PASS Discussion browser: single search read, retained count, page-two retry, moderation, delete, true zero, clear and normal tabs at root and subfolder. Synthetic transport.'
  );
}

module.exports = { runtime, fixture, responseFor, verify, discussionFixture, verifyDiscussion };
