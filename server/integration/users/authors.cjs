const assert = require('node:assert/strict');

async function runtime({ load, React, shared, base, posts, renderToStaticMarkup }) {
  const AuthorLink = load('src/themes/shared/components/AuthorLink.tsx').default;
  const { getContentAuthorUsername } = load('src/utils/profileUtils.ts');
  let cases = 0;
  for (const hasProfile of [true, false, undefined]) {
    const author = {
      author: 'Nama & <Penulis>',
      author_data: { username: 'qa_writer', hasProfile },
    };
    const html = renderToStaticMarkup(
      React.createElement(
        AuthorLink,
        {
          author,
          href: '/profile/qa_writer',
          onClick() {},
          className: 'font-bold cursor-pointer hover:text-blue-600 dark:text-white',
        },
        author.author
      )
    );
    assert.match(html, /Nama &amp; &lt;Penulis&gt;/);
    if (hasProfile === false) {
      assert.doesNotMatch(html, /<a\b|href=|cursor-pointer|hover:/);
      assert.equal(getContentAuthorUsername(author), '');
    } else {
      assert.match(html, /<a\b[^>]*href="\/profile\/qa_writer"/);
      assert.equal(getContentAuthorUsername(author), 'qa_writer');
    }
    cases++;
  }
  const previousLink = shared.AuthorLink;
  shared.AuthorLink = AuthorLink;
  try {
    for (const theme of ['default', 'techpress', 'digest', 'prism', 'portfolio', 'corporate-pro']) {
      const Component = load('src/themes/' + theme + '/Layout.tsx').default;
      const post = {
        ...posts[0],
        author: 'Historic author',
        author_data: { username: '', avatar: '', hasProfile: false },
      };
      const html = renderToStaticMarkup(
        React.createElement(Component, {
          ...base,
          currentView: 'single-post',
          posts: [post],
          selectedPost: post,
          allUsers: [
            {
              id: '77',
              username: 'Historic author',
              email: 'different@example.invalid',
              avatar: 'https://different.invalid/avatar.png',
            },
          ],
        })
      );
      assert.doesNotMatch(
        html,
        /href="[^"]*\/profile\/(?:Historic|undefined)/,
        theme + ' retained a removed author link'
      );
      assert.doesNotMatch(
        html,
        /different\.invalid\/avatar\.png/,
        theme + ' reused a later account avatar'
      );
      if (theme !== 'corporate-pro')
        assert.match(html, /Historic author/, theme + ' lost visible credit');
      cases++;
    }
  } finally {
    shared.AuthorLink = previousLink;
  }
  const profile = load(
    'src/hooks/usePublicProfile.ts',
    React,
    {},
    {},
    'exports.__cache = publicProfileCache;'
  );
  const account = { id: '77', username: 'cached_writer', role: 'Writer' };
  let users = [account],
    accepted = false;
  const useUsers = load(
    'src/hooks/useUsers.ts',
    {
      ...React,
      useState: () => [
        users,
        (next) => {
          users = typeof next === 'function' ? next(users) : next;
        },
      ],
      useCallback: (callback) => callback,
    },
    {
      './usePublicProfile': profile,
      '../config/site.config': { API: { deleteUser: '/fixture/delete-user' } },
      '../utils/api': {
        vonFetch: async () => ({
          ok: accepted,
          json: async () => ({ message: 'Controlled rejection' }),
        }),
      },
    }
  ).useUsers;
  profile.updatePublicProfileCache(account.username, account);
  await useUsers().handleDeleteUser(account.id);
  assert.equal(
    profile.__cache.has(account.username),
    true,
    'Failed deletion must retain profile cache'
  );
  assert.equal(users.length, 1);
  accepted = true;
  await useUsers().handleDeleteUser(account.id);
  assert.equal(
    profile.__cache.has(account.username),
    false,
    'Successful deletion must invalidate profile cache'
  );
  assert.equal(users.length, 0);
  cases += 2;
  console.log(
    `PASS Author rendering: ${cases} actual shared-link and six-theme static renders; live/legacy links remain, removed authors retain escaped text without reusing another account avatar. Not installed-site proof.`
  );
}

const fixture = `
import React,{useState} from 'react';
import {createRoot} from 'react-dom/client';
import AuthorLink from '/src/themes/shared/components/AuthorLink.tsx';
import {getContentAuthorUsername} from '/src/utils/profileUtils.ts';
import '/src/index.css';
window.__clicks=0;
const params=new URLSearchParams(location.search),dark=params.get('dark')==='1';
document.documentElement.classList.toggle('dark',dark);
document.body.style.background=dark?'#101217':'#fdfdfd';
document.body.style.color=dark?'#f5f5f5':'#202020';
function Fixture(){
 const [exists,setExists]=useState(true);window.__setExists=setExists;
 const author={author:'Nama & <Penulis>',author_data:{username:exists?'qa_writer':'',hasProfile:exists}};
 const username=getContentAuthorUsername(author);
 return <main style={{padding:40}}><AuthorLink author={author} className="font-bold cursor-pointer hover:text-blue-600" href={'/profile/'+username} onClick={event=>{event.preventDefault();window.__clicks++}}><span id="qa-credit">{author.author}</span></AuthorLink></main>;
}
createRoot(document.getElementById('root')).render(<Fixture/>);
`;
const responseFor = () => null;
async function verify({ send, evaluate, wait, port, errors }) {
  let cases = 0;
  await send('Fetch.enable', { patterns: [{ urlPattern: '*' }] });
  for (const base of ['', '/zangetsu'])
    for (const dark of [false, true]) {
      await send('Page.navigate', {
        url: 'http://127.0.0.1:' + port + base + '/admin/qa-authors?dark=' + (dark ? '1' : '0'),
      });
      await wait('Boolean(document.querySelector("#qa-credit"))');
      const click = async () => {
        const point = await evaluate(
          '(()=>{const r=document.querySelector("#qa-credit").getBoundingClientRect();return {x:r.x+r.width/2,y:r.y+r.height/2};})()'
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
      assert.equal(
        await evaluate('document.querySelector("#qa-credit").textContent'),
        'Nama & <Penulis>'
      );
      await click();
      assert.equal(await evaluate('window.__clicks'), 1);
      await evaluate('window.__setExists(false)');
      await wait('!document.querySelector("#qa-credit").closest("a")');
      const color = await evaluate('getComputedStyle(document.querySelector("#qa-credit")).color');
      assert.equal(color, dark ? 'rgb(245, 245, 245)' : 'rgb(32, 32, 32)');
      await click();
      assert.equal(await evaluate('window.__clicks'), 1);
      assert.equal(await evaluate('document.querySelectorAll("a[href*=profile]").length'), 0);
      await evaluate('window.__setExists(true)');
      await wait('Boolean(document.querySelector("#qa-credit").closest("a"))');
      await click();
      assert.equal(await evaluate('window.__clicks'), 2);
      cases++;
    }
  assert.deepEqual(errors, []);
  console.log(
    `PASS Author Chrome: ${cases} root/subfolder light/dark transitions; live Member link works, deleted credit remains theme-colored non-interactive text. Isolated component fixture only.`
  );
}
module.exports = { runtime, fixture, responseFor, verify };
