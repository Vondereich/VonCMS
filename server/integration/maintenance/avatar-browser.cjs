const assert = require('node:assert/strict');
const { createHash } = require('node:crypto');

// Actual image components; remote image responses are synthetic and never leave the QA browser.
const fixture = [
  "import React,{useState} from 'react';",
  "import {createRoot} from 'react-dom/client';",
  "import {SafeImage} from '/src/components/SafeImage.tsx';",
  "import Gravatar from '/src/components/Gravatar.tsx';",
  "import '/src/index.css';",
  'function Fixture(){',
  "const [url,setUrl]=useState('https://avatar.qa.invalid/primary.png');",
  "const [identity,setIdentity]=useState(' User@Example.com ');",
  "const [hash,setHash]=useState('');",
  'window.__avatarSetUrl=setUrl;window.__avatarSetIdentity=setIdentity;window.__avatarSetHash=setHash;',
  'return <main>{[32,48,160].map(size=><section key={size} data-avatar-size={size} style={{width:size,height:size,overflow:"hidden",borderRadius:"50%"}}>',
  '<SafeImage src={url} alt="QA Reader" className="h-full w-full object-cover" fallback={<Gravatar email={identity} md5={hash} alt="QA Reader" size={size} default="identicon" className="h-full w-full object-cover"/>}/>',
  '</section>)}</main>;',
  '}',
  "createRoot(document.getElementById('root')).render(<Fixture/>);",
].join('\n');

const imageBody = Buffer.from(
  '<svg xmlns="http://www.w3.org/2000/svg" width="16" height="16"><rect width="16" height="16" fill="green"/></svg>'
).toString('base64');
function responseFor(value) {
  const url = new URL(value);
  const localFixture =
    url.hostname === '127.0.0.1' && url.pathname.endsWith('/uploads/qa-avatar-local.svg');
  if (
    !localFixture &&
    url.origin !== 'https://avatar.qa.invalid' &&
    url.origin !== 'https://www.gravatar.com'
  )
    return null;
  const missing = url.pathname === '/missing.png';
  return {
    responseCode: missing ? 404 : 200,
    responseHeaders: [
      { name: 'Content-Type', value: 'image/svg+xml' },
      { name: 'Cache-Control', value: 'no-store' },
    ],
    body: missing ? '' : imageBody,
  };
}

async function verify({ send, evaluate, evaluateFunction, wait, metrics, port, errors, requests }) {
  let checks = 0;
  const check = (value, message) => {
    assert.ok(value, message);
    checks++;
  };
  const update = (method, value) =>
    evaluateFunction(
      'function(method,value){window[method](value);return new Promise(resolve=>requestAnimationFrame(()=>requestAnimationFrame(resolve)));}',
      method,
      value
    );
  const images = () =>
    evaluate(
      '[...document.querySelectorAll("[data-avatar-size] img")].map(image=>({src:image.src,alt:image.alt,loaded:image.complete&&image.naturalWidth>0,width:image.getBoundingClientRect().width,height:image.getBoundingClientRect().height}))'
    );
  const waitFor = (host) =>
    wait(
      '[...document.querySelectorAll("[data-avatar-size] img")].length===3&&[...document.querySelectorAll("[data-avatar-size] img")].every(image=>new URL(image.src).hostname===' +
        JSON.stringify(host) +
        '&&image.complete&&image.naturalWidth>0)'
    );
  await send('Fetch.enable', { patterns: [{ urlPattern: '*' }] });
  for (const base of ['', '/zangetsu']) {
    const before = requests.length;
    await send('Page.navigate', { url: 'http://127.0.0.1:' + port + base + '/admin/qa-avatar' });
    await waitFor('avatar.qa.invalid');
    check(
      !requests.slice(before).some((url) => new URL(url).hostname === 'www.gravatar.com'),
      'A working custom URL must not request Gravatar'
    );
    await update('__avatarSetUrl', 'uploads/qa-avatar-local.svg');
    await waitFor('127.0.0.1');
    check(
      (await images()).every(
        (image) => new URL(image.src).pathname === base + '/uploads/qa-avatar-local.svg'
      ),
      'Relative local avatars must retain their installation base'
    );
    await update('__avatarSetUrl', base + '/uploads/qa-avatar-local.svg');
    await waitFor('127.0.0.1');
    check(
      (await images()).every(
        (image) => new URL(image.src).pathname === base + '/uploads/qa-avatar-local.svg'
      ),
      'Root-relative local avatars must retain the supplied path'
    );
    await update('__avatarSetUrl', '');
    await waitFor('www.gravatar.com');
    const expected = createHash('sha256').update('user@example.com').digest('hex');
    check(
      (await images()).every((image) => new URL(image.src).pathname === '/avatar/' + expected),
      'Empty URL must use the normalized SHA-256 lookup'
    );
    check(
      (await images()).every((image) => image.alt === 'QA Reader'),
      'Avatar alt exposed lookup email'
    );
    for (const source of [
      'javascript:window.__avatarUnsafe=true',
      'data:text/html,bad',
      '//wrong.invalid/avatar',
    ]) {
      await update('__avatarSetUrl', source);
      await waitFor('www.gravatar.com');
      check(!(await evaluate('Boolean(window.__avatarUnsafe)')), 'Unsafe URL executed');
    }
    for (const width of [375, 768, 1440]) {
      await metrics(width, 800);
      for (const dark of [false, true]) {
        await evaluate('document.documentElement.classList.toggle("dark",' + dark + ')');
        const rows = await images();
        check(
          rows.every(
            (image, index) => image.width === [32, 48, 160][index] && image.height === image.width
          ),
          'Avatar frame size changed with mode/viewport'
        );
      }
    }
    await update('__avatarSetUrl', 'https://avatar.qa.invalid/missing.png');
    await waitFor('www.gravatar.com');
    check(
      (await images()).every((image) => new URL(image.src).hostname === 'www.gravatar.com'),
      'Failed custom URL must fall back to Gravatar'
    );
    await update('__avatarSetUrl', 'https://avatar.qa.invalid/replacement.png');
    await waitFor('avatar.qa.invalid');
    check(
      (await images()).every((image) => image.src.endsWith('/replacement.png')),
      'A replacement custom URL must recover after an error'
    );
    await update('__avatarSetUrl', '');
    await waitFor('www.gravatar.com');
    for (const hash of ['a'.repeat(32), 'b'.repeat(64)]) {
      await update('__avatarSetHash', hash);
      await waitFor('www.gravatar.com');
      check(
        (await images()).every((image) => new URL(image.src).pathname === '/avatar/' + hash),
        'Existing precomputed hash changed'
      );
    }
    await update('__avatarSetHash', '');
    await update('__avatarSetIdentity', ' Second@Example.com ');
    await waitFor('www.gravatar.com');
    check(
      (await images()).every(
        (image) =>
          new URL(image.src).pathname ===
          '/avatar/' + createHash('sha256').update('second@example.com').digest('hex')
      ),
      'Changed identity was stale'
    );
  }
  check(
    requests.length > 0 &&
      requests
        .filter((url) => new URL(url).hostname !== '127.0.0.1')
        .every((url) => url.startsWith('https://')),
    'Avatar network requests must use HTTPS'
  );
  check(errors.length === 0, errors.join('\n'));
  console.log(
    'PASS Avatar Chrome: ' +
      checks +
      ' checks; real image load/error/recovery, SHA-256 and legacy hashes, root/subfolder and light/dark phone/tablet/desktop. Remote images are synthetic responses; no installed data.'
  );
}

module.exports = { fixture, responseFor, verify };
