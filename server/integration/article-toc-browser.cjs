// Automatic contents box in the real public app. Run by `server/test-public-routing.cjs --toc`.
// Add `--root` or `--subfolder` for one address base, so both can run side by side.
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { cases, h, turkishManual, turkishStripped } = require('./article-toc-cases.cjs');

const themes = ['default', 'digest', 'techpress', 'prism', 'portfolio', 'corporate-pro'];
const text = (times) =>
  `<p>${'A sentence long enough to give this section a real height on the page. '.repeat(times)}</p>`;
const picture =
  '<figure><img src="/qa-profile-avatar.svg" alt="Picture" width="800" height="450"></figure>';
const article =
  text(3) +
  h(2, 'First section') +
  text(20) +
  h(3, 'A detail of the first section') +
  picture +
  text(14) +
  h(2, 'Repeated') +
  text(20) +
  '<iframe src="https://www.youtube.com/embed/qa" width="560" height="315"></iframe>' +
  h(2, 'Repeated') +
  text(20) +
  h(2, '大标题：介绍') +
  text(40);
// WordPress block markup, and a contact form that splits the article into two parts.
const imported =
  `<!-- wp:paragraph -->${text(3)}<!-- /wp:paragraph -->` +
  `<!-- wp:heading --><h2 class="wp-block-heading" id="kept-id">Imported heading</h2><!-- /wp:heading -->` +
  text(20) +
  '<p>[von-contact id="qa-form"]</p>' +
  h(2, 'After the form') +
  text(20) +
  h(3, 'Last words') +
  text(40);
const post = (id, slug, title, content) => ({ id, slug, title, content, category: 'Business' });
const auto = post('801', 'toc-auto', 'Article with sections', article);
const manual = post('802', 'toc-manual', 'Article with its own list', turkishManual);
const stripped = post('803', 'toc-stripped', 'Article with a broken list', turkishStripped);
const short = post(
  '804',
  'toc-short',
  'Short article',
  text(3) + h(2, 'One') + text(3) + h(2, 'Two') + text(30)
);
const wordpress = post('805', 'toc-wordpress', 'Imported article', imported);
// The last title shares its id with the page, so the article is drawn a second time before the jump.
const clash = post(
  '806',
  'toc-clash',
  'Article with a taken id',
  text(3) +
    h(2, 'Before') +
    text(30) +
    h(2, 'In the middle') +
    text(40) +
    h(2, 'After', 'root') +
    text(30)
);
// A labelled list of the first three of seven titles, before and after the editor removed the ids.
const partial = (withIds) =>
  '<p><strong>Isi kandungan</strong></p><ol>' +
  ['Alpha', 'Beta', 'Gamma']
    .map((title) => `<li><a href="#${title.toLowerCase()}">${title}</a></li>`)
    .join('') +
  '</ol>' +
  ['Alpha', 'Beta', 'Gamma', 'Delta', 'Epsilon', 'Zeta', 'Eta']
    .map((title, i) => h(2, title, withIds && i < 3 && title.toLowerCase()) + text(20))
    .join('');
const partialLists = [
  post('807', 'toc-partial-ids', 'Article with a short list', partial(true)),
  post('808', 'toc-partial', 'Article with a short broken list', partial(false)),
];
exports.posts = [auto, manual, stripped, short, wordpress, clash, ...partialLists];

exports.applySettings = (settings, params) => {
  if (params.get('toc') !== 'unset') settings.autoTocEnabled = params.get('toc') === 'on';
  if (params.get('name') === 'long')
    settings.siteName = 'A very long name of a website that needs more than one line on phones';
  settings.activePlugins = ['vp_related_posts'];
  settings.pluginConfig = { vp_related_posts: { enabled: true, count: 6, orderBy: 'date' } };
  if (params.get('ai')) {
    settings.activePlugins.push('vp_ai_summary');
    settings.pluginConfig.vp_ai_summary = {
      enabled: true,
      maxBullets: 3,
      extractMethod: 'hybrid',
      showLabel: true,
      labelText: 'QA Summary',
      position: params.get('ai'),
    };
  }
};

async function helperCases({ evaluate }) {
  const results = await evaluate(`(async()=>{
    const {buildArticleToc}=await import('/src/utils/articleToc.ts');
    const {sanitizeHtml}=await import('/src/utils/security.ts');
    return (${JSON.stringify(cases).replace(/</g, '\\u003c')}).map(item=>{
      const input=sanitizeHtml(item.html);
      const result=buildArticleToc(input,{pageUrl:'https://qa.test/blog/post',reservedIds:new Set(item.reserved||[])});
      // The page sanitizes the result once more, so the ids have to survive that too.
      const output=sanitizeHtml(result.html);
      const page=document.createElement('template');page.innerHTML=output;
      const headings=[...page.content.querySelectorAll('h1,h2,h3,h4,h5,h6')];
      const ids=[...page.content.querySelectorAll('[id]')].map(e=>e.id);
      return {
        items:result.items.map(entry=>entry.level+' '+entry.id+' '+entry.text),
        ids:headings.map(e=>e.id),
        same:result.html===input,
        unique:new Set(result.items.map(entry=>entry.id)).size===result.items.length&&
          result.items.every(entry=>ids.filter(id=>id===entry.id).length===1),
        includes:!item.includes||output.includes(item.includes)};
    });
  })()`);
  const wrong = [];
  for (const [index, result] of results.entries()) {
    const expected = cases[index];
    try {
      assert.deepEqual(result.items, expected.items);
      if (expected.ids) assert.deepEqual(result.ids, expected.ids);
      if ('same' in expected) assert.equal(result.same, expected.same, 'markup changed');
      assert.ok(result.unique, 'a target is missing or repeated');
      assert.ok(result.includes, 'expected markup is missing');
    } catch (error) {
      wrong.push(`${expected.name}: ${error.message}\n${JSON.stringify(result)}`);
    }
  }
  assert.equal(wrong.length, 0, `${wrong.length}/${cases.length} cases:\n${wrong.join('\n\n')}`);
  console.log(`  ${cases.length} article shapes`);
}

// Runs in the page: what a visitor sees around one heading.
const inPage = `
  const sleep=ms=>new Promise(resolve=>setTimeout(resolve,ms));
  const body=()=>document.querySelector('[data-voncms-article-body]');
  const box=()=>document.querySelector('[data-voncms-toc]');
  const settle=async()=>{let last=-1;for(let i=0;i<40;i++){await sleep(60);if(scrollY===last)return;last=scrollY;}};
  const view=heading=>{
    const r=heading.getBoundingClientRect();
    // Every corner of the title must be the title itself, not a sticky menu above it.
    const range=document.createRange();range.selectNodeContents(heading);
    const t=range.getBoundingClientRect();
    const clear=[[t.left+2,t.top+2],[t.left+2,t.bottom-2],[t.right-2,t.top+2]].every(([x,y])=>{
      const hit=document.elementFromPoint(Math.min(x,innerWidth-1),y);return hit===heading||heading.contains(hit);});
    return {top:Math.round(r.top),clear,near:r.top>=0&&r.top<innerHeight/2};
  };`;

exports.run = async (tools) => {
  const { navigate, wait, evaluate, send, pause } = tools;
  // Report every broken journey of a run, not only the first one.
  const broken = [];
  let visits = 0;
  const check = (condition, message) => {
    tools.check(true);
    if (!condition) broken.push(message);
  };
  const page = (code) => evaluate(`(async()=>{${inPage}${code}})()`);
  const size = (width, height = 800) =>
    send('Emulation.setDeviceMetricsOverride', {
      width,
      height,
      deviceScaleFactor: 1,
      mobile: width < 700,
    });
  const key = async (name, code) => {
    for (const type of ['keyDown', 'keyUp'])
      await send('Input.dispatchKeyEvent', {
        type,
        key: name,
        code: name,
        windowsVirtualKeyCode: code,
        ...(type === 'keyDown' && name === 'Enter' ? { text: '\r' } : {}),
      });
  };
  const shots = process.env.VONCMS_TOC_SHOTS;
  const shot = async (name) => {
    if (!shots) return;
    const { data } = await send('Page.captureScreenshot', { format: 'png' });
    fs.writeFileSync(path.join(shots, `${name}.png`), Buffer.from(data, 'base64'));
  };
  const single = process.argv.includes('--root') || process.argv.includes('--subfolder');
  const bases = ['', '/blog'].filter(
    (base) => !single || process.argv.includes(base ? '--subfolder' : '--root')
  );

  await navigate('/?toc=on');
  if (bases.includes('')) await helperCases(tools);

  for (const base of bases) {
    for (const theme of themes) {
      const where = `${theme} ${base || '/'}`;
      const open = async (item, query = 'toc=on', hash = '') => {
        // A new query makes every visit a new document, also when only the #target differs.
        visits += 1;
        await navigate(
          `${base}/business/${item.slug}?theme=theme-${theme}&${query}&visit=${visits}${hash}`
        );
        await wait(
          `document.querySelector('[data-voncms-article-body] h2') && !document.querySelector('[data-voncms-skeleton]')`
        );
        await pause(250);
      };
      const markup = `const copy=body().cloneNode(true);copy.querySelectorAll('[data-voncms-toc],style').forEach(e=>e.remove());return {toc:!!box(),marked:body().hasAttribute('data-voncms-article-toc'),html:copy.innerHTML};`;

      // OFF, and a site that never saw the setting: nothing of this feature in the page.
      await size(1366);
      await open(auto, 'toc=off');
      const off = await page(markup);
      check(
        !off.toc && !off.marked && !/<h[23][^>]* id=/.test(off.html),
        `${where}: OFF changed the article`
      );
      await open(auto, 'toc=unset');
      check((await page(markup)).html === off.html, `${where}: a missing setting is not OFF`);

      for (const width of [1366, 375]) {
        await size(width);
        await open(auto, 'toc=on&ai=top');
        const state = await page(`
          const list=box().querySelector('ol');
          const before=(a,b)=>!!(a.compareDocumentPosition(b)&Node.DOCUMENT_POSITION_FOLLOWING);
          const first=body().querySelector('p');
          return {
            links:[...box().querySelectorAll('a')].map(a=>a.textContent),
            nested:[...list.children].map(li=>li.querySelectorAll(':scope > ol a').length),
            order:before(document.querySelector('.ai-summary'),box())&&before(box(),first),
            boxes:document.querySelectorAll('[data-voncms-toc]').length,
            wide:document.documentElement.scrollWidth>innerWidth,
            label:box().getAttribute('aria-labelledby')&&document.getElementById(box().getAttribute('aria-labelledby')).textContent,
            unique:[...document.querySelectorAll('[id]')].map(e=>e.id).filter((id,i,all)=>all.indexOf(id)!==i),
          };`);
        check(
          JSON.stringify(state.links) ===
            JSON.stringify([
              'First section',
              'A detail of the first section',
              'Repeated',
              'Repeated',
              '大标题：介绍',
            ]) &&
            JSON.stringify(state.nested) === '[1,0,0,0]' &&
            state.order &&
            state.boxes === 1 &&
            !state.wide &&
            state.label &&
            state.unique.length === 0,
          `${where} ${width}px: wrong contents box ${JSON.stringify(state)}`
        );
        for (const scheme of ['dark', 'light']) {
          await page(`localStorage.setItem('von_dark_mode','${scheme === 'dark'}');`);
          await open(auto, 'toc=on&ai=top');
          const contrast = await page(`
            box().scrollIntoView({block:'center',behavior:'instant'});await sleep(250);
            const pen=document.createElement('canvas').getContext('2d',{willReadFrequently:true});
            const rgba=color=>{pen.clearRect(0,0,1,1);pen.fillStyle=color;pen.fillRect(0,0,1,1);const d=pen.getImageData(0,0,1,1).data;return [d[0],d[1],d[2],d[3]/255];};
            const over=(top,under)=>top.slice(0,3).map((v,i)=>v*top[3]+under[i]*(1-top[3]));
            const light=rgb=>{const [r,g,b]=rgb.map(v=>{v/=255;return v<=0.03928?v/12.92:((v+0.055)/1.055)**2.4;});return 0.2126*r+0.7152*g+0.0722*b;};
            return [...box().querySelectorAll('button,a')].map(e=>{
              const layers=[];for(let n=e;n;n=n.parentElement){const c=rgba(getComputedStyle(n).backgroundColor);layers.push(c);if(c[3]===1)break;}
              const back=layers.reduceRight((under,top)=>over(top,under),[255,255,255]);
              const a=light(over(rgba(getComputedStyle(e).color),back)),b=light(back);
              return Math.round((Math.max(a,b)+0.05)/(Math.min(a,b)+0.05)*10)/10;
            });`);
          check(
            contrast.length === 6 && Math.min(...contrast) >= 4.5,
            `${where} ${width}px ${scheme}: contrast ${contrast}`
          );
          await shot(`${theme}-${width}-${scheme}`);
        }
        const clicks = await page(`
          const out=[];
          const headings=[...body().querySelectorAll('.voncms-content :is(h2,h3)')];
          for(let i=0;i<box().querySelectorAll('a').length;i++){
            window.scrollTo({top:0,behavior:'instant'});await sleep(40);
            const before=window.__qaFetches.length;
            box().querySelectorAll('a')[i].click();await settle();
            out.push({i,...view(headings[i]),requests:window.__qaFetches.length-before});
          }
          return out;`);
        for (const result of clicks)
          check(
            result.clear && result.near && result.requests === 0,
            `${where} ${width}px: click ${JSON.stringify(result)}`
          );
      }

      // Keyboard, reload, direct address, Back and Forward.
      await open(auto, 'toc=on', '#toc-repeated-2');
      const at = (index) =>
        page(
          `await settle();return {...view(body().querySelectorAll('.voncms-content :is(h2,h3)')[${index}]),hash:decodeURIComponent(location.hash)};`
        );
      const expectAt = async (index, hash, step) => {
        const result = await at(index);
        check(
          result.clear && result.near && result.hash === hash,
          `${where}: ${step} ${JSON.stringify(result)}`
        );
      };
      await expectAt(3, '#toc-repeated-2', 'direct address');
      await page(`window.__beforeReload=true;`);
      await send('Page.reload');
      await wait(`!window.__beforeReload && !!document.querySelector('[data-voncms-toc]')`);
      await expectAt(3, '#toc-repeated-2', 'reload');
      await page(`box().querySelector('button').focus();`);
      const toggle = () =>
        page(
          `const b=box().querySelector('button');return {expanded:b.getAttribute('aria-expanded'),shown:!!box().querySelector('ol').getClientRects().length,focus:document.activeElement===b,outline:getComputedStyle(b).outlineStyle+getComputedStyle(b).outlineWidth,controls:!!document.getElementById(b.getAttribute('aria-controls'))};`
        );
      await key('Enter', 13);
      const closed = await toggle();
      check(
        closed.expanded === 'false' &&
          !closed.shown &&
          closed.focus &&
          closed.controls &&
          closed.outline !== 'none0px',
        `${where}: keyboard close ${JSON.stringify(closed)}`
      );
      await key('Enter', 13);
      check((await toggle()).expanded === 'true', `${where}: keyboard open`);
      await key('Tab', 9);
      await key('Enter', 13);
      await expectAt(0, '#toc-first-section', 'keyboard link');
      await page(`box().querySelectorAll('a')[4].click();await settle();`);
      await expectAt(4, '#toc-大标题-介绍', 'Unicode link');
      await page(`history.back();await sleep(200);`);
      await expectAt(0, '#toc-first-section', 'Back');
      await page(`history.forward();await sleep(200);`);
      await expectAt(4, '#toc-大标题-介绍', 'Forward');

      await open(clash, 'toc=on', '#toc-in-the-middle');
      const redrawn = await page(
        `return {ids:document.querySelectorAll('#root').length,...view(body().querySelectorAll('.voncms-content h2')[1])};`
      );
      check(
        redrawn.ids === 1 && redrawn.clear && redrawn.near,
        `${where}: direct address of an article with a taken id ${JSON.stringify(redrawn)}`
      );

      // The narrowest phone with a site name that makes the menu taller. The name does not wrap in
      // the Digest menu, which widens that page with or without a contents box.
      if (theme !== 'digest') {
        await size(320, 640);
        await open(auto, 'toc=on&name=long');
        const narrow = await page(
          `box().querySelectorAll('a')[1].click();await settle();return {wide:innerWidth,...view(body().querySelectorAll('.voncms-content :is(h2,h3)')[1])};`
        );
        check(
          narrow.wide === 320 && narrow.clear && narrow.near,
          `${where} 320px: long site name ${JSON.stringify(narrow)}`
        );
        await size(1366);
      }

      // A broken or unknown target does nothing.
      for (const hash of ['#%E0%A4%A', '#missing', '#"]', '#root']) {
        await open(auto, 'toc=on', hash);
        check(
          await page(`await settle();return scrollY===0&&!!box();`),
          `${where}: target ${hash}`
        );
      }

      // SPA: article A -> B -> C through the links of the page, then Back to A.
      await open(auto, 'toc=on', '#toc-repeated');
      const follow = async (item) => {
        await wait(
          `[...document.querySelectorAll('a[href*="${item.slug}"]')].some(e=>e.getClientRects().length)`
        );
        await page(
          `[...document.querySelectorAll('a[href*="${item.slug}"]')].find(e=>e.getClientRects().length).click();`
        );
        await wait(
          `location.pathname.endsWith('${item.slug}') && !document.querySelector('[data-voncms-skeleton]') && [...document.querySelectorAll('h1')].some(e=>e.textContent.includes(${JSON.stringify(item.title)})) && !!document.querySelector('[data-voncms-article-body] h2')`
        );
        await pause(150);
      };
      await follow(short);
      const c = await page(
        `await settle();return {toc:!!box(),ids:body().querySelectorAll('.voncms-content [id]').length,top:scrollY};`
      );
      check(
        !c.toc && c.ids === 0 && c.top === 0,
        `${where}: short article after A ${JSON.stringify(c)}`
      );
      await follow(stripped);
      const b = await page(`
        const links=[...body().querySelectorAll('.voncms-content a[href^="#"]')];const out=[];
        for(const [i,a] of links.entries()){window.scrollTo({top:0,behavior:'instant'});await sleep(20);a.click();await settle();out.push(view(body().querySelectorAll('.voncms-content h2')[i]));}
        return {toc:!!box(),links:links.length,out,ids:[...body().querySelectorAll('h3')].filter(e=>e.id).length};`);
      check(
        !b.toc && b.links === 7 && b.ids === 0 && b.out.every((v) => v.clear),
        `${where}: repaired list ${JSON.stringify(b)}`
      );
      await follow(wordpress);
      const w = await page(`
        const out=[];for(const [i,a] of [...box().querySelectorAll('a')].entries()){a.click();await settle();out.push(view(body().querySelectorAll('.voncms-content :is(h2,h3)')[i]));}
        return {links:[...box().querySelectorAll('a')].map(a=>a.hash),out};`);
      check(
        JSON.stringify(w.links) === '["#kept-id","#toc-after-the-form","#toc-last-words"]' &&
          w.out.every((v) => v.clear),
        `${where}: imported article ${JSON.stringify(w)}`
      );
      // Back to an article returns to where the reader left it, as without this feature.
      const left = [];
      for (const state of ['off', 'on']) {
        await open(manual, `toc=${state}`);
        await page(
          `body().querySelectorAll('.voncms-content a[href^="#"]')[1].click();await settle();window.dispatchEvent(new WheelEvent('wheel'));window.scrollTo({top:500,behavior:'instant'});await sleep(200);`
        );
        await follow(short);
        await page(`history.back();`);
        await wait(
          `location.pathname.endsWith('${manual.slug}') && !document.querySelector('[data-voncms-skeleton]') && document.querySelectorAll('[data-voncms-article-body] .voncms-content h2').length===7`
        );
        left.push(
          await page(
            `await sleep(400);await settle();return {y:Math.round(scrollY),title:Math.round(body().querySelectorAll('.voncms-content h2')[1].getBoundingClientRect().top+scrollY-112),hash:!!location.hash,left:500};`
          )
        );
      }
      check(
        left[1].hash && Math.abs(left[1].y - left[0].y) < 60 && Math.abs(left[1].title - 500) > 100,
        `${where}: Back to where the reader was ${JSON.stringify(left)}`
      );

      for (const item of partialLists) {
        await open(item);
        const list = await page(`
          const out=[];for(const [i,a] of [...body().querySelectorAll('.voncms-content ol a')].entries()){window.scrollTo({top:0,behavior:'instant'});await sleep(20);a.click();await settle();out.push(view(body().querySelectorAll('.voncms-content h2')[i]));}
          return {boxes:document.querySelectorAll('[data-voncms-toc]').length,out};`);
        check(
          list.boxes === 0 && list.out.length === 3 && list.out.every((v) => v.clear && v.near),
          `${where}: ${item.title} ${JSON.stringify(list)}`
        );
      }
      await open(manual, 'toc=off');
      const manualOff = await page(markup);
      await open(manual);
      const manualOn = await page(markup);
      check(
        !manualOn.toc && manualOn.html === manualOff.html,
        `${where}: complete manual list changed`
      );

      // Other views never show the box.
      await navigate(`${base}/?theme=theme-${theme}&toc=on`);
      await pause(300);
      check(!(await page(`return !!box();`)), `${where}: box on the homepage`);
    }
  }
  assert.equal(broken.length, 0, `${broken.length} broken:\n${broken.join('\n')}`);
  console.log(`  ${themes.length} themes on ${bases.map((base) => base || '/').join(' and ')}`);
};
