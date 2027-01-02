// Maintained routing boundary regression. Browser mode runs the actual App with
// synthetic API responses; it never connects to an installed CMS or writes records.
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const os = require('node:os');
const vm = require('node:vm');
const { spawn, spawnSync } = require('node:child_process');
const net = require('node:net');
const ts = require('typescript');
const { matchRoutes } = require('react-router');
const root = path.resolve(__dirname, '..');
const articleToc = process.argv.includes('--toc')
  ? require('./integration/article-toc-browser.cjs')
  : null;
// A value placed inside code for the test browser: JSON, with the characters that could end a script escaped.
const jsValue = (value) =>
  String(JSON.stringify(value)).replace(
    /[<>\u2028\u2029]/g,
    (char) => '\\u' + char.charCodeAt(0).toString(16).padStart(4, '0')
  );
const read = (file) => fs.readFileSync(path.join(root, file), 'utf8');
const baseline = process.env.VONCMS_ROUTING_BASELINE;
const app = baseline
  ? fs.readFileSync(baseline, 'utf8')
  : read('src/App.tsx') + '\n' + read('src/routes/PublicContentRoutes.tsx');
const slug = 'routing-public-article';
const headline = 'Public routing fixture article';
const articleVisible =
  '[...document.querySelectorAll("h1")].some(h=>h.innerText.includes(' +
  JSON.stringify(headline) +
  '))';
const reserved = [
  'admin',
  'api',
  'api.php',
  'login',
  'install',
  'register',
  'reset-password',
  'assets',
  'data',
  'core',
  'index.php',
  'index.html',
  'uploads',
  'temp_update',
  'profile',
];
let checks = 0;
const check = (condition, message) => {
  assert.ok(condition, message);
  checks++;
};
const ast = ts.createSourceFile('App.tsx', app, ts.ScriptTarget.Latest, true, ts.ScriptKind.TSX);
const attr = (node, name) =>
  node.attributes.properties.find((p) => ts.isJsxAttribute(p) && p.name.getText(ast) === name);
const publicPaths = [
  ...app.match(/const publicRoutes = \[([\s\S]*?)\];/)[1].matchAll(/'([^']+)'/g),
].map((m) => m[1]);
let topRoutes;
function findRoutes(node) {
  if (
    ts.isJsxElement(node) &&
    node.openingElement.tagName.getText(ast) === 'Routes' &&
    node.children.some(
      (child) =>
        ts.isJsxSelfClosingElement(child) && attr(child, 'path')?.initializer?.text === '/admin/*'
    )
  )
    topRoutes = node;
  ts.forEachChild(node, findRoutes);
}
findRoutes(ast);
// Execute the actual route decision, including its document-path guard, before
// hooks run. API/theme rendering is covered separately by browser fixtures.
const profileWrapper = ast.statements
  .filter(ts.isVariableStatement)
  .flatMap((statement) => [...statement.declarationList.declarations])
  .find((declaration) => declaration.name.getText(ast) === 'PublicSiteWrapper');
const profileStatements = profileWrapper.initializer.body.statements;
const profileDecision = profileStatements.find(
  (statement) =>
    ts.isIfStatement(statement) && statement.expression.getText(ast) === 'isInitialNotFound'
);
const profileBootstrapStatements = profileStatements.filter(
  (statement) =>
    ts.isVariableStatement(statement) &&
    statement.declarationList.declarations.some(
      (declaration) => declaration.name.getText(ast) === 'isInitialNotFound'
    )
);
assert.ok(profileDecision, 'The actual public route decision is required');
const profileDecisionCode = ts.transpileModule(
  [
    "let currentView='home',selectedProfile=null,isNotFound=false;",
    'const isPageIdRoute=false,id=null,slug=null,category=null,categoryParam=null;',
    ...profileBootstrapStatements.map((statement) => statement.getText(ast)),
    profileDecision.getText(ast),
    '({currentView,selectedProfile,isNotFound});',
  ].join('\n'),
  { compilerOptions: { target: ts.ScriptTarget.ES2022 } }
).outputText;
const decideProfile = (base, username, status, documentUsername = username) =>
  vm.runInNewContext(profileDecisionCode, {
    username,
    injectedState: status ? { status } : undefined,
    INITIAL_DOCUMENT_URL: base + '/profile/' + documentUsername,
    location: { pathname: '/profile/' + username, search: '' },
    getBasePathPrefix: () => base,
  });
for (const base of ['', '/zangetsu']) {
  const missing = decideProfile(base, 'missing-user', 'not_found');
  check(
    missing.isNotFound && missing.selectedProfile === null,
    'PHP-confirmed missing profile must reach 404 without starting the profile loader: ' + base
  );
  for (const status of [undefined, 'loaded']) {
    const unresolved = decideProfile(base, 'public-user', status);
    check(
      !unresolved.isNotFound && unresolved.selectedProfile === 'public-user',
      'Unconfirmed/valid profiles must retain normal resolution: ' + base
    );
  }
  const next = decideProfile(base, 'public-user', 'not_found', 'missing-user');
  check(
    !next.isNotFound && next.selectedProfile === 'public-user',
    'An earlier document 404 must not poison a later profile destination: ' + base
  );
  const legacyAdmin = decideProfile(base, 'Admin', 'loaded');
  check(
    !legacyAdmin.isNotFound && legacyAdmin.selectedProfile === 'Admin',
    'A server-resolved legacy Admin account must use the profile route'
  );
}
assert.ok(topRoutes, 'The actual App route tree is required');
const routes = [];
for (const child of topRoutes.children) {
  if (ts.isJsxSelfClosingElement(child) && child.tagName.getText(ast) === 'Route') {
    const route = attr(child, 'path')?.initializer;
    if (route && ts.isStringLiteral(route)) routes.push({ path: route.text });
  } else if (ts.isJsxExpression(child) && child.getText(ast).includes('publicRoutes.map')) {
    routes.push(...publicPaths.map((route) => ({ path: route })));
  }
}
for (const base of ['/', '/blog']) {
  for (const prefix of ['admin', 'ADMIN', '%61dmin']) {
    for (const tail of [slug, 'business/' + slug, '2026/11/' + slug]) {
      const url = (base === '/' ? '' : base) + '/' + prefix + '/' + tail;
      check(
        matchRoutes(routes, url, base)?.at(-1).route.path === '/admin/*',
        'Reserved admin namespace lost to a public permalink: ' + url
      );
    }
  }
}
const utils = read('src/utils/siteUtils.ts');
const start = utils.indexOf('const SYSTEM_ROUTE_PREFIXES');
const end = utils.indexOf('export const getPermalink', start);
check(start !== -1 && end > start, 'Public route policy must be present');
const policy = vm.runInNewContext(
  ts.transpileModule(
    utils.slice(start, end).replace(/\bexport const /g, 'const ') + '\nisPublicContentPath;',
    { compilerOptions: { target: ts.ScriptTarget.ES2022 } }
  ).outputText
);
const prefixForms = (prefix) => {
  const first = '%' + prefix.charCodeAt(0).toString(16) + prefix.slice(1);
  const encoded = [...prefix].map((char) => '%' + char.charCodeAt(0).toString(16)).join('');
  return [
    ...new Set([
      prefix,
      prefix.toUpperCase(),
      [...prefix].map((char, index) => (index % 2 ? char.toUpperCase() : char)).join(''),
      first,
      encoded,
      encoded.toUpperCase(),
      first.replaceAll('%', '%25'),
      first.replaceAll('%', '%2525'),
    ]),
  ];
};
const policyPrefixes = [
  ...utils.slice(start, utils.indexOf('const ROOT_DOCUMENT_ROUTES', start)).matchAll(/'([^']+)'/g),
].map((match) => match[1]);
check(
  JSON.stringify([...policyPrefixes].sort()) === JSON.stringify([...reserved].sort()),
  'The complete system-prefix inventory must be exercised'
);
const parityPaths = new Set();
for (const key of reserved) {
  for (const tail of [slug, 'business/' + slug, '2026/11/' + slug]) {
    if (key === 'profile' && tail === slug) continue;
    check(!policy('/' + key + '/' + tail), 'Public namespace accepted ' + key + '/' + tail);
  }
}
for (const prefix of reserved) {
  for (const form of prefixForms(prefix)) {
    for (const tail of [slug, 'business/' + slug, '2026/11/' + slug]) {
      const route = '/' + form + '/' + tail;
      const publicProfile = decodeURIComponent(form).toLowerCase() === 'profile' && tail === slug;
      check(policy(route) === publicProfile, 'Case/encoded namespace policy drifted: ' + route);
      parityPaths.add(route);
    }
    parityPaths.add('/' + form);
  }
}
const documentStart = utils.indexOf('const ROOT_DOCUMENT_ROUTES', start);
const documentEnd = utils.indexOf('// Receives React Router', documentStart);
for (const [, document] of utils.slice(documentStart, documentEnd).matchAll(/'([^']+)'/g)) {
  for (const form of prefixForms(document)) {
    parityPaths.add('/' + form);
    parityPaths.add('/' + form + '/' + slug);
  }
}
for (const route of [
  '/rss',
  '/feed',
  '/robots.txt',
  '/sitemap.xml',
  '/%61pi/' + slug,
  '/%2561dmin/' + slug,
  '/assets%2fadmin/' + slug,
  '/admin\\business/' + slug,
  '/business//' + slug,
  '/business/%00',
  '/business/%xx',
  '/2026/13/' + slug,
  '/2026/00/' + slug,
  '/2026/02/29/' + slug,
  '/2026/04/31/' + slug,
  '/2026/11/00/' + slug,
  '/not-a-year/not-a-month/' + slug,
]) {
  check(!policy(route), 'Malformed/system route accepted: ' + route);
  parityPaths.add(route);
}
for (const route of [
  '/',
  '/0',
  '/0/0',
  '/profile/0',
  '/' + slug,
  '/business/' + slug,
  '/administrator/' + slug,
  '/admin-news/' + slug,
  '/docs/' + slug,
  '/fonts/' + slug,
  '/rss/' + slug,
  '/feed/' + slug,
  '/teknologi/' + slug,
  '/%E6%96%B0%E9%97%BB/' + slug,
  '/profile/public-user',
  '/post/701',
  '/blog/' + slug,
  '/2026/11/' + slug,
  '/2024/02/29/' + slug,
  '/2026/11/14/' + slug,
]) {
  check(policy(route), 'Legitimate public route rejected: ' + route);
  parityPaths.add(route);
}
for (const prefix of [
  'administrator',
  'admin-news',
  'apiary',
  'assets-news',
  'core-news',
  'data-science',
  'index.php-news',
  'installer',
  'login-help',
  'profile-card',
  'register-news',
  'reset-password-help',
  'temp_update-news',
  'uploads-news',
]) {
  check(policy('/' + prefix + '/' + slug), 'Legitimate namespace lookalike rejected: ' + prefix);
  parityPaths.add('/' + prefix + '/' + slug);
}
for (const route of [
  '//ADMIN/' + slug,
  '/%2fADMIN/' + slug,
  '/business/%FF',
  '/business/%C2%80',
  '/business/%ED%A0%80',
  '/2024/02/29/' + slug,
  '/1900/02/29/' + slug,
  '/0001/01/01/' + slug,
])
  parityPaths.add(route);

function phpPolicy() {
  const php = require('./lint-php.cjs').findPhpBinary();
  if (!php) throw new Error('NOT_RUN: PHP route-policy parity requires a supported PHP runtime');
  const paths = [...parityPaths];
  const code = [
    "require $argv[1].'/public/seo_route_helper.php';",
    '$paths=json_decode(stream_get_contents(STDIN),true,512,JSON_THROW_ON_ERROR);',
    "echo json_encode(array_map('voncms_is_public_content_path',$paths),JSON_THROW_ON_ERROR);",
  ].join('\n');
  const probe = spawnSync(php, ['-r', code, root], {
    input: JSON.stringify(paths),
    encoding: 'utf8',
    windowsHide: true,
  });
  assert.equal(probe.status, 0, probe.stderr || probe.stdout);
  assert.equal(probe.stderr, '');
  const results = JSON.parse(probe.stdout);
  check(results.length === paths.length, 'PHP must classify every policy vector');
  for (const [index, route] of paths.entries())
    check(results[index] === policy(route), 'PHP/SPA policy mismatch: ' + route);
}

async function browser() {
  const chromePath =
    process.env.CHROME_BIN || 'C:/Program Files/Google/Chrome/Application/chrome.exe';
  if (!fs.existsSync(chromePath)) throw new Error('NOT_RUN: set CHROME_BIN');
  const { createServer } = await import('vite');
  const temp = fs.mkdtempSync(path.join(os.tmpdir(), 'voncms-public-routing-'));
  let server, chrome, socket, send;
  const pause = (ms) => new Promise((resolve) => setTimeout(resolve, ms));
  const exceptions = [];
  const profileFixture = {
    name: 'QA Site Writer',
    bio: 'QA site author profile',
    avatar: '/qa-profile-avatar.svg',
  };
  const fixture = `
    import React from 'react';
    import {createRoot} from 'react-dom/client';
    import App from '/src/App.tsx';
    import '/src/index.css';
    window.__qaFetches=[];
    const launchParams=new URLSearchParams(location.search);
    const profileSave=launchParams.get('profileSave')==='1';
    let savedProfile={...${JSON.stringify(profileFixture)}};
    const nativeFetch=window.fetch.bind(window);
    window.fetch=async(input,options={})=>{
      const u=new URL(typeof input==='string'?input:input.url,location.href);
      if(!u.pathname.includes('/api/')&&!u.pathname.endsWith('/api.php'))return nativeFetch(input,options);
      const endpoint=u.pathname.split('/').pop();
      window.__qaFetches.push({path:u.pathname,query:u.search,method:options.method||'GET'});
      const reply=body=>new Response(JSON.stringify(body),{headers:{'Content-Type':'application/json'}});
      const post={id:'701',slug:'${slug}',title:'${headline}',content:'<p>Public fixture body.</p>',excerpt:'Public fixture',category:'Business',status:'published',author:'QA',author_id:1,created_at:'2026-11-14 10:00:00',updated_at:'2026-11-14 10:00:00'};
      const params=new URLSearchParams(location.search);
      const role=params.get('actor')||'Guest';
      const user=role==='Guest'?null:{id:({Root:'1',Admin:'2',Moderator:'3',Writer:'4',Member:'9'})[role],username:'fixture-user',role,email_verified:1,avatar:''};
      if(endpoint==='check_auth.php')return reply({success:true,authenticated:!!user,user,csrf_token:'fixture-only'});
      if(endpoint==='get_settings.php')return reply({...window.__INITIAL_SETTINGS__,...(profileSave&&role==='Root'?{adminProfile:savedProfile,_canManageSecrets:true}:{}),_settingsScope:['Root','Admin'].includes(role)?'admin':'public'});
      if(endpoint==='save_settings.php'&&profileSave){
        if(window.__qaRejectProfileSave)return new Response(JSON.stringify({error:'Controlled profile save failure'}),{status:503});
        savedProfile={...savedProfile,...JSON.parse(options.body).adminProfile};
        return reply({success:true});
      }
      if(endpoint==='api.php')return reply({success:true,csrf_token:'fixture-only',installed:true});
      if(endpoint==='get_post.php'){
        const token=u.searchParams.get('slug');
        const tocPost=(${jsValue(articleToc?.posts || [])}).find(item=>item.slug===token||item.id===u.searchParams.get('id'));
        if(tocPost)return reply({success:true,post:{...post,...tocPost}});
        if(token==='704')return reply({success:true,post:{...post,id:'705',slug:'704',category:'Page',title:'Legacy Page category article',content:'<p>Correct legacy category Post body.</p>'}});
        if(params.get('qaType')==='fallback' && u.searchParams.get('id')==='704')return reply({success:true,post:{...post,id:'704',slug:'docs',title:'Fallback docs Post',content:'<p>Correct fallback Post body.</p>'}});
        if(u.searchParams.get('id')==='0'||(token==='0'&&params.get('qaType')==='page'))return reply({success:false});
        if(['0','00','0002','+1','1e3'].includes(token))return reply({success:true,post:{...post,id:'702',slug:token,title:'Literal slug '+token,content:'<p>Literal slug body '+token+'</p>'}});
        return reply({success:true,post});
      }
      if(endpoint==='get_posts.php'&&launchParams.get('toc'))return reply({success:true,posts:(${jsValue(articleToc?.posts || [])}).map(item=>({...post,...item,content:''})),meta:{total:4,page:1,totalPages:1,hasMore:false,limit:6}});
      if(endpoint==='get_posts.php')return reply({success:true,posts:[u.searchParams.get('search')?{...post,id:'709',slug:'search-only-result',title:'Search only result'}:u.searchParams.get('category')?{...post,id:'710',slug:'category-only-result',title:'Category only result'}:post,...(launchParams.get('projects')&&!u.search.includes('category=')?[{...post,id:'711',slug:'sports-project',title:'Sports project',category:'Sports'}]:[])],meta:{total:1,page:1,totalPages:1,hasMore:false,limit:6}});
      if(endpoint==='get_pages.php'){
        if(params.get('qaType')==='fallback'){
          const pages=u.searchParams.get('id')==='704'?[{id:'704',slug:'login',title:'Fallback login Page',content:'<p>Correct fallback Page body.</p>',status:'published'}]:[];
          return reply({success:true,pages,meta:{total:pages.length,totalPages:1,hasMore:false}});
        }
        const pages=params.get('qaType')==='page'&&u.searchParams.get('slug')==='0'?[{id:'703',slug:'0',title:'Literal zero Page',content:'<p>Literal zero Page body.</p>',status:'published'}]:[];
        return reply({success:true,pages,meta:{total:pages.length,totalPages:1,hasMore:false}});
      }
      if(endpoint==='get_public_profile.php'){
        const alias=u.searchParams.get('username');
        if(alias==='Admin'&&params.get('legacyAdmin')==='1')return reply({success:true,user:{username:'Admin',display_name:'Registered QA Admin',bio:'Registered account profile'}});
        if(alias==='public-user')return reply({success:true,user:{username:'public-user',display_name:'Public User',bio:'Public QA profile'}});
        return new Response('{}',{status:404});
      }
      if(endpoint==='get_comments.php')return reply({success:true,comments:[],meta:{total:0,hasMore:false}});
      if(endpoint==='get_users.php')return reply({success:true,users:[],meta:{total:0}});
      if(endpoint==='get_storage.php')return reply({success:true,totalSize:0,used:0});
      if(endpoint==='get_user_stats.php')return reply({success:true,stats:{}});
      if(endpoint==='check_db_status.php')return reply({success:true,needsRepair:false,details:[]});
      if(endpoint==='get_analytics.php')return reply({success:true,data:[],summary:{}});
      if(endpoint==='track_monolithic.php')return reply({success:true});
      if(endpoint==='account.php')return reply({success:true,user});
      if(endpoint==='get_update.php'||endpoint==='check_update.php')return reply({success:true,updateAvailable:false});
      if((options.method||'GET')!=='GET')throw Error('Unexpected mutation '+endpoint);
      return reply({success:true,data:[],meta:{total:0},installed:true});
    };
    createRoot(document.getElementById('root')).render(React.createElement(App));
  `;
  try {
    server = await createServer({
      root,
      cacheDir: path.join(temp, 'vite-cache'),
      server: { host: '127.0.0.1', port: 0, proxy: {} },
      plugins: [
        {
          name: 'public-routing-regression',
          enforce: 'pre',
          resolveId(id) {
            if (id === '/__routing-fixture.js') return '\0routing-fixture';
          },
          load(id) {
            if (id === '\0routing-fixture') return fixture;
          },
          transform(code, id) {
            if (!id.replaceAll('\\', '/').endsWith('/src/App.tsx')) return;
            // Model production's basename condition; keep the actual App route ancestry.
            return (baseline ? app : code).replace("import.meta.env['PROD']", 'true');
          },
          configureServer(vite) {
            vite.middlewares.use(async (req, res, next) => {
              if (
                /^\/(?:src\/|@|node_modules\/|__routing-fixture|package\.json|metadata\.json)/.test(
                  req.url || ''
                )
              )
                return next();
              const url = new URL(req.url, 'http://fixture');
              if (url.pathname === '/qa-profile-avatar.svg') {
                res.setHeader('Content-Type', 'image/svg+xml');
                res.end(
                  '<svg xmlns="http://www.w3.org/2000/svg" width="40" height="40"><rect width="40" height="40" fill="blue"/></svg>'
                );
                return;
              }
              const base =
                url.pathname.startsWith('/blog/') && !url.searchParams.has('qaRoot')
                  ? '/blog/'
                  : '/';
              const promo = url.searchParams.get('promo');
              const showProfileCard = url.searchParams.get('profileCard') === 'on';
              const profileCase = url.searchParams.get('profileCase') || 'named';
              const profileCard =
                profileCase === 'named'
                  ? profileFixture
                  : profileCase === 'bio'
                    ? { name: '', bio: profileFixture.bio, avatar: '' }
                    : null;
              const isProfileRoute = url.pathname.slice(base.length).startsWith('profile/');
              const alias = decodeURIComponent(url.pathname.slice(base.length).split('/')[1] || '');
              const themeId =
                url.searchParams.get('theme') || (promo ? 'theme-corporate-pro' : 'theme-default');
              const sidebarTheme = ['theme-default', 'theme-digest', 'theme-techpress'].includes(
                themeId
              );
              const settings = {
                siteName: 'Routing QA',
                siteDescription: 'Routing fixture description',
                domainUrl:
                  'http://127.0.0.1' + (process.argv.includes('--profile-card') ? base : ''),
                activeThemeId: themeId,
                activePlugins: promo
                  ? ['vp_promo_bar']
                  : process.argv.includes('--profile-card')
                    ? ['vp_von_seo']
                    : [],
                pluginConfig: promo
                  ? {
                      vp_promo_bar: {
                        text:
                          'Corporate QA ' +
                          promo +
                          ' announcement with text that may wrap on mobile.',
                        allowDismiss: true,
                      },
                    }
                  : {},
                customPlugins: [],
                categories: ['Business'],
                navigation: [],
                sidebarLayout: showProfileCard
                  ? [{ id: 'qa-profile-card', type: 'profile', title: 'QA Profile Card' }]
                  : [],
                ...(showProfileCard && sidebarTheme && profileCard
                  ? { adminProfile: profileCard }
                  : {}),
                postsPerPage: 6,
                timeZone: 'UTC',
                registrationEnabled: true,
                discussionEnabled: url.searchParams.get('discussion') === 'on',
                permalinkStructure:
                  new URL(req.url, 'http://fixture').searchParams.get('qaType') === 'fallback'
                    ? 'slug'
                    : 'category',
                analytics: { cookieConsent: false, measurementMode: 'strict' },
                theme: { primaryColor: '#123456' },
              };
              if (articleToc) articleToc.applySettings(settings, url.searchParams);
              const missing =
                url.searchParams.get('boot404') === '1' ||
                (process.argv.includes('--profile-card') &&
                  isProfileRoute &&
                  alias !== 'public-user' &&
                  !(alias === 'Admin' && url.searchParams.get('legacyAdmin') === '1'));
              const state = missing ? { status: 'not_found', slug } : undefined;
              const html = await vite.transformIndexHtml(
                req.url,
                '<!doctype html><html><head><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="voncms-tracking" content="excluded"><meta name="robots" content="noindex, follow"></head><body><div id="root"></div><script>window.VON_BASE=' +
                  jsValue(base) +
                  ';window.__INITIAL_SETTINGS__=' +
                  jsValue(settings) +
                  ';window.__INITIAL_SETTINGS_READY__=true;window.__INITIAL_DATA__=new URLSearchParams(location.search).get("projects")?[["701","Business"],["711","Sports"]].map(([id,category])=>({id,slug:"project-"+id,title:category+" project",content:"<p>Fixture</p>",excerpt:"",category,status:"published",author:"QA",created_at:"2026-11-14 10:00:00"})):[];window.__INITIAL_STATE__=' +
                  jsValue(state) +
                  ';</script><script type="module" src="/__routing-fixture.js"></script></body></html>'
              );
              res.setHeader('Content-Type', 'text/html');
              if (process.argv.includes('--profile-card') && missing) res.statusCode = 404;
              res.end(html);
            });
          },
        },
      ],
    });
    await server.listen();
    const origin = 'http://127.0.0.1:' + server.httpServer.address().port;
    const moduleProbe = await fetch(origin + '/src/components/layouts/AdminLayout.tsx');
    check(moduleProbe.ok, 'Fixture must serve the real admin module: ' + moduleProbe.status);
    check(
      /javascript/.test(moduleProbe.headers.get('content-type') || ''),
      'Fixture module MIME: ' +
        moduleProbe.headers.get('content-type') +
        ' ' +
        (await moduleProbe.text()).slice(0, 120)
    );
    chrome = spawn(
      chromePath,
      [
        '--headless=new',
        '--no-first-run',
        '--disable-background-networking',
        '--remote-debugging-port=0',
        '--user-data-dir=' + path.join(temp, 'profile'),
        'about:blank',
      ],
      { windowsHide: true, stdio: ['ignore', 'ignore', 'pipe'] }
    );
    const endpoint = await new Promise((resolve, reject) => {
      let text = '';
      const timer = setTimeout(() => reject(new Error('Chrome startup timeout')), 15000);
      chrome.stderr.on('data', (b) => {
        text += b;
        const m = text.match(/DevTools listening on (ws:\/\/[^\s]+)/);
        if (m) {
          clearTimeout(timer);
          resolve(m[1]);
        }
      });
      chrome.once('error', reject);
    });
    const tabs = await fetch('http://127.0.0.1:' + new URL(endpoint).port + '/json/list').then(
      (r) => r.json()
    );
    socket = new WebSocket(tabs.find((t) => t.type === 'page').webSocketDebuggerUrl);
    await new Promise((resolve, reject) => {
      socket.onopen = resolve;
      socket.onerror = reject;
    });
    let sequence = 0,
      documentLoads = 0;
    const pending = new Map(),
      requests = new Map();
    send = (method, params = {}) =>
      new Promise((resolve, reject) => {
        const id = ++sequence,
          timer = setTimeout(() => {
            pending.delete(id);
            reject(new Error('CDP ' + method + ' timeout'));
          }, 20000);
        pending.set(id, { resolve, reject, timer });
        socket.send(JSON.stringify({ id, method, params }));
      });
    socket.onmessage = (event) => {
      const m = JSON.parse(event.data);
      if (m.id && pending.has(m.id)) {
        const p = pending.get(m.id);
        pending.delete(m.id);
        clearTimeout(p.timer);
        m.error ? p.reject(new Error(JSON.stringify(m.error))) : p.resolve(m.result);
      }
      if (m.method === 'Page.loadEventFired') documentLoads++;
      if (m.method === 'Network.requestWillBeSent')
        requests.set(m.params.requestId, m.params.request.url);
      if (
        m.method === 'Network.loadingFailed' &&
        requests.get(m.params.requestId)?.startsWith(origin + '/')
      )
        console.error(
          'Fixture module request failed: ' +
            requests.get(m.params.requestId) +
            ' ' +
            m.params.errorText
        );
      if (m.method === 'Network.responseReceived' && m.params.response.status >= 400)
        console.error(
          'Fixture module HTTP ' + m.params.response.status + ': ' + m.params.response.url
        );
      if (m.method === 'Runtime.exceptionThrown')
        exceptions.push(
          m.params.exceptionDetails.exception?.description || m.params.exceptionDetails.text
        );
      if (
        m.method === 'Log.entryAdded' &&
        m.params.entry.level === 'error' &&
        !m.params.entry.text.includes('ERR_BLOCKED_BY_CLIENT')
      )
        console.error('Browser log: ' + m.params.entry.text);
      if (
        m.method === 'Network.responseReceived' &&
        m.params.type === 'Script' &&
        !/javascript/.test(m.params.response.mimeType)
      )
        console.error(
          'Non-JS script response: ' +
            JSON.stringify({ url: m.params.response.url, mime: m.params.response.mimeType })
        );
      if (m.method === 'Fetch.requestPaused') {
        const allowed = m.params.request.url.startsWith(origin + '/');
        void send(allowed ? 'Fetch.continueRequest' : 'Fetch.failRequest', {
          requestId: m.params.requestId,
          ...(!allowed ? { errorReason: 'BlockedByClient' } : {}),
        }).catch(() => {});
      }
    };
    await send('Runtime.enable');
    await send('Page.enable');
    await send('Network.enable');
    await send('Log.enable');
    await send('Fetch.enable', { patterns: [{ urlPattern: '*' }] });
    const evaluate = async (expression) => {
      const r = await send('Runtime.evaluate', {
        expression,
        returnByValue: true,
        awaitPromise: true,
      });
      if (r.exceptionDetails)
        throw new Error(r.exceptionDetails.exception?.description || r.exceptionDetails.text);
      return r.result.value;
    };
    const wait = async (expression) => {
      const until = Date.now() + 20000;
      while (Date.now() < until) {
        if (await evaluate('!!document.body && (' + expression + ')')) return;
        await pause(80);
      }
      throw new Error(
        'Browser condition failed: ' +
          expression +
          '; ' +
          (await evaluate('document.body?.innerText.slice(0,600) || "No document body"'))
      );
    };
    const navigate = async (url) => {
      const previousLoad = documentLoads;
      await send('Page.navigate', { url: origin + url });
      const until = Date.now() + 20000;
      while (documentLoads <= previousLoad && Date.now() < until) await pause(60);
      check(documentLoads > previousLoad, 'New fixture document did not finish loading');
      await wait('!!window.__qaFetches');
    };
    if (process.argv.includes('--promo-header')) {
      const header = '[data-corporate-theme] header';
      const dismiss = 'button[aria-label="Dismiss announcement"]';
      const geometry = `(() => {
        const header = document.querySelector(${jsValue(header)});
        const promo = document.querySelector(${jsValue(dismiss)})?.parentElement;
        return {top: header?.getBoundingClientRect().top,
          promoBottom: promo?.getBoundingClientRect().bottom, scroll: scrollY};
      })()`;
      for (const [width, prefix] of [
        [375, '/blog'],
        [1366, ''],
      ]) {
        await send('Emulation.setDeviceMetricsOverride', {
          width,
          height: 780,
          deviceScaleFactor: 1,
          mobile: false,
        });
        await navigate(prefix + '/?promo=' + width);
        await wait(
          `!!document.querySelector('${header}') && !!document.querySelector('${dismiss}')`
        );
        await evaluate(
          `Promise.all(document.querySelector(${JSON.stringify(dismiss)}).parentElement.getAnimations().map(animation=>animation.finished))`
        );
        const visible = await evaluate(geometry);
        check(
          visible.promoBottom > 0 && Math.abs(visible.top - visible.promoBottom) < 1,
          'Corporate header overlaps or leaves a gap beside the active bar: ' +
            JSON.stringify(visible)
        );
        const old = await evaluate(`(() => {
          const header = document.querySelector(${jsValue(header)});
          header.style.position = 'fixed';
          const state = ${geometry};
          header.style.removeProperty('position');
          return state;
        })()`);
        check(old.top < old.promoBottom, 'Fixed-at-top negative control did not overlap');
        await evaluate('window.scrollTo(0, 170)');
        await wait(`(${geometry}).scroll >= 100 && Math.abs((${geometry}).top) < 1`);
        check((await evaluate(geometry)).promoBottom <= 0, 'Promo should scroll out normally');
        await evaluate('window.scrollTo(0, 0)');
        await wait('scrollY === 0');
        await evaluate('document.querySelector(' + JSON.stringify(dismiss) + ').click()');
        await wait(`!document.querySelector('${dismiss}') && Math.abs((${geometry}).top) < 1`);
        check((await evaluate(geometry)).top === 0, 'Dismissed bar left a header offset');
      }
      check(exceptions.length === 0, 'Unexpected browser exception: ' + exceptions.join('\n'));
      return;
    }
    const visible404 = 'document.body.innerText.includes("This Page Isn\'t Available")';
    if (articleToc) {
      await articleToc.run({ navigate, wait, evaluate, send, check, pause });
      check(exceptions.length === 0, 'Unexpected browser exception: ' + exceptions.join('\n'));
      return;
    }
    if (process.argv.includes('--scroll-top')) {
      // The view must reach the top together with the new page. Moving the old page first
      // shows the start of the article for a moment before the homepage replaces it.
      const home = 'header a, [role=banner] a, nav a';
      const category = '#root a[href*="category=Business"]';
      const covered = {};
      // Run --root and --subfolder side by side; without either, both are checked.
      const bases = ['', '/blog'].filter(
        (base) => !process.argv.includes(base ? '--root' : '--subfolder')
      );
      for (const base of bases) {
        for (const theme of [
          'default',
          'digest',
          'techpress',
          'prism',
          'portfolio',
          'corporate-pro',
        ]) {
          const article = base + '/business/' + slug + '?theme=theme-' + theme;
          const landing = base + '/?theme=theme-' + theme;
          for (const [flow, url, ready, link] of [
            ['article to home', article, 'Public fixture body.', home],
            ['article to category', article, 'Public fixture body.', category],
            ['home to category', landing, headline, category],
            ['home to home', landing, headline, home],
            ['category to home', landing + '&category=Business', 'Routing QA', home],
            ['search to home', landing + '&search=Public', 'Routing QA', home],
            [
              'page to home',
              base + '/0?qaType=page&theme=theme-' + theme,
              'Literal zero Page body.',
              home,
            ],
            [
              'profile to home',
              base + '/profile/public-user?theme=theme-' + theme,
              'Public QA profile',
              home,
            ],
          ]) {
            await navigate(url);
            await wait('document.body.innerText.includes(' + JSON.stringify(ready) + ')');
            const result = await evaluate(`(async()=>{
              const sleep=ms=>new Promise(resolve=>setTimeout(resolve,ms));
              const homes=[${jsValue(base + '/')},${jsValue(base)}||'/'];
              const target=[...document.querySelectorAll(${jsValue(link)})].find(e=>e.getClientRects().length&&
                (${link === category}||(homes.includes(new URL(e.href,location.href).pathname)&&!new URL(e.href,location.href).search)));
              if(!target)return null;
              const tall=document.createElement('style');tall.textContent='body{min-height:4000px!important}';document.head.append(tall);
              await sleep(120);
              const native=window.scrollTo;native.call(window,{top:900,behavior:'instant'});await sleep(60);
              // Compare what a visitor can read, including the text in the search box.
              const started=scrollY,root=document.getElementById('root'),moves=[];
              const results=()=>/(search|category) only result/i.test(root.innerText),searched=results();
              const view=()=>root.innerText+[...root.querySelectorAll('input')].map(input=>input.value).join('|');
              const before=view();
              window.scrollTo=function(...args){
                moves.push({oldPage:view()===before||(searched&&results())});
                return native.apply(window,args);
              };
              target.click();await sleep(450);window.scrollTo=native;
              return {started,end:scrollY,searched,same:view()===before,moves,early:moves.some(move=>move.oldPage),url:location.pathname+location.search};
            })()`);
            if (!result) continue;
            const label = `${theme} ${flow} on ${base || '/'}: ${JSON.stringify(result)}`;
            check(result.started > 500, 'Scroll fixture did not start below the top, ' + label);
            check(result.end === 0, 'Navigation must finish at the top, ' + label);
            // Some themes show the same view for both addresses, so nothing old can flash.
            if (flow !== 'home to home' && !result.same)
              check(!result.early, 'The old page jumps to the top first, ' + label);
            covered[flow] = (covered[flow] || 0) + 1;
            if (result.searched) covered[flow + ' results'] = (covered[flow + ' results'] || 0) + 1;
          }
        }
      }
      // Slow rendering keeps the article on screen while the address is already the homepage.
      await send('Emulation.setCPUThrottlingRate', { rate: 6 });
      const homeLink = (
        base
      ) => `[...document.querySelectorAll(${jsValue(home)})].find(e=>e.getClientRects().length&&
        new URL(e.href,location.href).pathname===${jsValue(base + '/')}&&!new URL(e.href,location.href).search)`;
      const articleShown = 'document.body.innerText.includes("Public fixture body.")';
      const late = [];
      for (const [base, theme] of [
        ['', 'default'],
        ['/blog', 'techpress'],
      ]) {
        if (!bases.includes(base)) continue;
        const landing = base + '/?theme=theme-' + theme;
        const openArticle = async () => {
          await navigate(landing);
          await wait('document.body.innerText.includes(' + JSON.stringify(headline) + ')');
          await evaluate(
            `(()=>{const tall=document.createElement('style');tall.textContent='body{min-height:4000px!important}';document.head.append(tall);
              [...document.querySelectorAll('a[href*="${slug}"]')].find(e=>e.getClientRects().length).click();})()`
          );
          await wait(articleShown);
          await evaluate('window.scrollTo({top:900,behavior:"instant"})');
          await pause(150);
        };
        for (const gap of [0, 80]) {
          await openArticle();
          await evaluate(
            `(async()=>{const link=${homeLink(base)};link.click();await new Promise(r=>setTimeout(r,${gap}));link.isConnected&&link.click();})()`
          );
          await pause(900);
          const state = await evaluate(
            `({url:location.pathname,article:${articleShown},top:scrollY})`
          );
          if (state.article || state.url !== base + '/' || state.top !== 0)
            late.push(`double click ${gap}ms, ${theme}: ${JSON.stringify(state)}`);
        }
        // The logo wins over search text that is still waiting to reach the address.
        for (const gap of [100, 280]) {
          await navigate(landing);
          await wait('document.body.innerText.includes(' + JSON.stringify(headline) + ')');
          const state = await evaluate(`(async()=>{
            const sleep=ms=>new Promise(resolve=>setTimeout(resolve,ms));
            const tall=document.createElement('style');tall.textContent='body{min-height:4000px!important}';document.head.append(tall);
            const box=[...document.querySelectorAll('input')].find(e=>/search/i.test(e.placeholder+e.type+e.ariaLabel)&&e.getClientRects().length);
            if(!box)return null;
            window.scrollTo({top:900,behavior:'instant'});
            Object.getOwnPropertyDescriptor(HTMLInputElement.prototype,'value').set.call(box,'Public');
            box.dispatchEvent(new Event('input',{bubbles:true}));
            await sleep(${gap});${homeLink(base)}.click();await sleep(1500);
            return {url:location.pathname+location.search,top:scrollY,box:box.value};
          })()`);
          if (!state || state.url !== base + '/' || state.top !== 0 || state.box)
            late.push(`typing then logo ${gap}ms, ${theme}: ${JSON.stringify(state)}`);
        }
        for (const gap of [0, 20, 60]) {
          await openArticle();
          const state = await evaluate(`(async()=>{
            const sleep=ms=>new Promise(resolve=>setTimeout(resolve,ms));
            ${homeLink(base)}.click();await sleep(${gap});history.back();await sleep(900);
            const url=location.pathname,mark=document.createElement('a'),link=document.createElement('a');
            mark.id='qa-late-scroll';mark.style.cssText='position:absolute;top:2000px';document.body.append(mark);
            link.href='#qa-late-scroll';document.body.append(link);link.click();await sleep(400);
            return {url,top:scrollY};
          })()`);
          if (!state.url.endsWith(slug) || state.top < 1500)
            late.push(`logo then Back ${gap}ms, ${theme}: ${JSON.stringify(state)}`);
        }
      }
      // Portfolio has its own category buttons and remounts its projects from the logo.
      for (const base of bases) {
        await navigate(base + '/?projects=2&theme=theme-portfolio');
        await wait('document.querySelector("#projects")?.innerText.includes("Sports project")');
        const state = await evaluate(`(async()=>{
          const sleep=ms=>new Promise(resolve=>setTimeout(resolve,ms));
          const tall=document.createElement('style');tall.textContent='body{min-height:4000px!important}';document.head.append(tall);
          const projects=()=>document.querySelector('#projects').innerText;
          window.scrollTo({top:900,behavior:'instant'});await sleep(100);
          const top=scrollY;let early=0,run=true;
          const old=projects();
          const frame=()=>{if(scrollY===top&&projects()!==old)early++;if(run)requestAnimationFrame(frame)};
          requestAnimationFrame(frame);
          [...document.querySelectorAll('#projects a')].find(e=>e.textContent.trim()==='Sports').click();
          await sleep(1500);run=false;
          const filter={top,early,end:scrollY,url:location.search};
          const from=window.__qaFetches.length;
          ${homeLink(base)}.click();await sleep(1500);
          const requests=window.__qaFetches.slice(from).filter(r=>r.path.endsWith('/get_posts.php')&&r.query.includes('category=')).length;
          return {filter,requests,list:projects().includes('Sports project')&&projects().includes(${jsValue(headline)})};
        })()`);
        if (
          state.filter.top < 500 ||
          state.filter.early ||
          state.filter.end ||
          !state.filter.url.includes('category=Sports') ||
          state.requests ||
          !state.list
        )
          late.push(`portfolio filter then logo on ${base || '/'}: ${JSON.stringify(state)}`);
      }
      await send('Emulation.setCPUThrottlingRate', { rate: 1 });
      check(late.length === 0, 'Interrupted homepage navigation: ' + late.join('; '));
      console.log('Scroll flows covered: ' + JSON.stringify(covered));
      for (const flow of ['article', 'category', 'search', 'page', 'profile'])
        check(
          covered[flow + ' to home'] === bases.length * 6,
          'Every theme needs its home link from ' + flow
        );
      check(
        Math.min(covered['search to home results'], covered['category to home results']) >=
          bases.length * 4,
        'Search and category must show their own list first'
      );
      check(covered['article to category'] > 0, 'No article category link was exercised');
      check(covered['home to category'] > 0, 'No homepage category link was exercised');
      check(exceptions.length === 0, 'Unexpected browser exception: ' + exceptions.join('\n'));
      return;
    }
    if (process.argv.includes('--discussion')) {
      const commentRequests =
        'window.__qaFetches.filter(r => r.path.endsWith("/get_comments.php")).length';
      for (const base of ['', '/blog']) {
        for (const enabled of [false, true]) {
          await navigate(base + '/business/' + slug + '?discussion=' + (enabled ? 'on' : 'off'));
          await wait('document.body.innerText.includes(' + JSON.stringify(headline) + ')');
          if (enabled) await wait(commentRequests + ' > 0');
          else
            await wait('document.body.innerText.includes("Comments are disabled for this site.")');
          await evaluate(
            'new Promise(resolve => requestAnimationFrame(() => requestAnimationFrame(resolve)))'
          );
          const actual = await evaluate(commentRequests);
          check(
            actual === Number(enabled),
            'Discussion ' +
              (enabled ? 'on' : 'off') +
              ': ' +
              actual +
              ' comment requests on ' +
              (base || '/')
          );
        }
      }
      check(exceptions.length === 0, 'Unexpected browser exception: ' + exceptions.join('\n'));
      return;
    }
    if (process.argv.includes('--profile-card')) {
      const themes = ['default', 'digest', 'techpress', 'prism', 'portfolio', 'corporate-pro'];
      const cardVisible = 'document.body.innerText.includes("QA Profile Card")';
      const profileVisible =
        'document.body.innerText.includes(' + JSON.stringify(profileFixture.bio) + ')';
      const profileReads =
        'window.__qaFetches.filter(r=>r.path.endsWith("get_public_profile.php"))';
      const go = (url) =>
        evaluate(
          'history.pushState({idx:0}, "", ' +
            JSON.stringify(url) +
            '); dispatchEvent(new PopStateEvent("popstate"));'
        );
      const cardPath = '/profile/' + encodeURIComponent(profileFixture.name);
      for (const base of ['', '/blog']) {
        for (const theme of themes) {
          const query = '?theme=theme-' + theme;
          const article = base + '/business/' + slug + query;
          const sidebar = ['default', 'digest', 'techpress'].includes(theme);
          for (const widget of ['on', 'off']) {
            await navigate(article + '&profileCard=' + widget);
            await wait(articleVisible);
            const visible = sidebar && widget === 'on';
            check(
              await evaluate('("adminProfile" in window.__INITIAL_SETTINGS__) === ' + visible),
              'Unexpected About Card data in page source: ' + theme + '/' + widget
            );
            if (visible) {
              await wait(cardVisible);
              check(await evaluate(profileVisible), 'Visible About Card lost its bio: ' + theme);
              await wait(
                '[...document.images].some(img=>img.src.endsWith("/qa-profile-avatar.svg")&&img.naturalWidth>0)'
              );
              check(
                !(await evaluate(
                  '[...document.links].some(link=>new URL(link.href).pathname.endsWith(' +
                    JSON.stringify(cardPath) +
                    '))'
                )),
                'About Card links to a synthetic profile'
              );
            } else {
              check(!(await evaluate(cardVisible)), 'Hidden About Card rendered: ' + theme);
            }
          }
          for (const path of [cardPath, '/profile/Admin']) {
            await navigate(base + path + query + '&profileCard=on');
            await wait(visible404);
            check(
              (await evaluate(profileReads)).length === 0,
              'PHP-confirmed missing profile fetched again: ' + theme + ' ' + path
            );
          }
          await navigate(article + '&profileCard=on');
          await wait(articleVisible);
          const documentBefore = documentLoads;
          await go(base + cardPath + query + '&profileCard=on');
          await wait(visible404);
          check(
            (await evaluate(profileReads)).some(
              (request) =>
                new URLSearchParams(request.query).get('username') === profileFixture.name
            ) && documentLoads === documentBefore,
            'Missing card-name profile must settle to 404 through SPA routing: ' + theme
          );
          await go(base + '/profile/public-user' + query);
          await wait(
            'document.body.innerText.includes("@public-user") && /\\bMember\\b/i.test(document.body.innerText)'
          );
          await wait('document.body.innerText.includes(' + JSON.stringify(headline) + ')');
          check(
            await evaluate(
              'window.__qaFetches.some(r=>new URLSearchParams(r.query).get("author")==="public-user")'
            ),
            'A real account lost its article request: ' + theme
          );
        }

        await navigate(base + '/profile/Admin?legacyAdmin=1');
        await wait(
          'document.body.innerText.includes("Registered account profile") && document.body.innerText.includes("@Admin")'
        );
        const query = '?actor=Root&profileSave=1&profileCard=on';
        const article = base + '/business/' + slug + query;
        await navigate(article);
        await wait(profileVisible);
        const originalDocument = documentLoads;
        const bioField = '[aria-label="Bio / About"]';
        const clickTextButton = (label) =>
          evaluate(
            '[...document.querySelectorAll("button")].find(b=>b.textContent.trim()===' +
              JSON.stringify(label) +
              ').click()'
          );
        const editBio = (value) =>
          evaluate(
            '(() => { const bio=document.querySelector(' +
              jsValue(bioField) +
              ');Object.getOwnPropertyDescriptor(HTMLTextAreaElement.prototype,"value").set.call(bio,' +
              jsValue(value) +
              ');bio.dispatchEvent(new Event("input",{bubbles:true})); })()'
          );
        const openProfileSettings = async () => {
          await go(base + '/admin/settings' + query);
          await wait(
            '[...document.querySelectorAll("button")].some(b=>b.textContent.trim()==="Profile")'
          );
          await clickTextButton('Profile');
          await wait('document.querySelector(' + JSON.stringify(bioField) + ')?.disabled===false');
        };
        await openProfileSettings();
        await evaluate('window.__qaRejectProfileSave=true');
        await editBio('QA rejected card bio');
        await clickTextButton('Save Changes');
        await wait('document.body.innerText.includes("Controlled profile save failure")');
        await go(article);
        await wait(profileVisible);
        await evaluate('window.__qaRejectProfileSave=false');
        await openProfileSettings();
        const savedBio = 'QA updated sidebar bio <b>in plain text</b>';
        await editBio(savedBio);
        await clickTextButton('Save Changes');
        await wait('document.body.innerText.includes("Settings saved successfully!")');
        await go(article);
        await wait('document.body.innerText.includes(' + JSON.stringify(savedBio) + ')');
        check(documentLoads === originalDocument, 'Saving the About Card reloaded the document');
        await go(base + cardPath + query);
        await wait(visible404);
      }
      check(exceptions.length === 0, 'Unexpected browser exception: ' + exceptions.join('\n'));
      return;
    }
    const requestedContentDetail =
      'window.__qaFetches.some(r=>/(?:get_post|get_public_profile)\\.php$/.test(r.path)' +
      ' || (/get_pages\\.php$/.test(r.path) && /[?&](?:slug|id)=/.test(r.query)))';
    for (const base of ['', '/blog']) {
      for (const tail of [
        '/missing',
        '/business/missing',
        '/2026/12/missing',
        '/2026/12/12/missing',
        '/post/704',
        '/post/missing',
        '/blog/704',
        '/blog/missing',
        '/page/704',
        '/page/704?voncms_page=1',
        '/profile/missing',
      ]) {
        const separator = tail.includes('?') ? '&' : '?';
        const rootMarker = !base && tail.startsWith('/blog/') ? '&qaRoot=1' : '';
        await navigate(base + tail + separator + 'boot404=1' + rootMarker);
        await wait(`(${visible404}) || (${requestedContentDetail})`);
        check(
          !(await evaluate(requestedContentDetail)),
          'Initial PHP-confirmed 404 must skip the content detail request: ' + base + tail
        );
        check(await evaluate(visible404), 'Expected direct 404: ' + base + tail);
      }
    }
    for (const base of ['', '/blog']) {
      const initialMissingProfile = base + '/profile/public-user?boot404=1';
      await navigate(initialMissingProfile);
      await wait('document.body.innerText.includes("This Page Isn\'t Available")');
      check(
        !(await evaluate(
          'window.__qaFetches.some(request => request.path.endsWith("get_public_profile.php"))'
        )),
        'Initial PHP-confirmed profile 404 must skip the redundant profile fetch'
      );
      const initialProfileLoad = documentLoads;
      await evaluate(
        '[...document.querySelectorAll("a")].find(link => link.textContent.includes("Go to Home")).click()'
      );
      await wait('location.pathname === ' + JSON.stringify(base + '/'));
      await wait('document.body.innerText.includes(' + JSON.stringify(headline) + ')');
      await evaluate('history.back()');
      await wait(
        'location.pathname + location.search === ' + JSON.stringify(initialMissingProfile)
      );
      await wait('document.body.innerText.includes("Public QA profile")');
      check(
        documentLoads === initialProfileLoad,
        'Profile re-entry must stay in the same document'
      );
      check(
        await evaluate(
          'window.__qaFetches.some(request => request.path.endsWith("get_public_profile.php") && request.query.includes("public-user"))'
        ),
        'Back to an initial profile 404 must fetch the now-available profile'
      );
    }

    for (const base of ['', '/blog']) {
      await navigate(base + '/');
      await wait('document.body.innerText.includes(' + JSON.stringify(headline) + ')');
      const categoryLinks = await evaluate(`(async()=>{
        const utils=await import('/src/utils/siteUtils.ts');
        return ${jsValue([
          ['admin', 'ordinary', '/ordinary'],
          ['ADMIN', 'ordinary', '/ordinary'],
          ['&#97;dmin', 'ordinary', '/ordinary'],
          ['api', 'ordinary', '/ordinary'],
          ['Core', 'ordinary', '/ordinary'],
          ['install', 'ordinary', '/ordinary'],
          ['profile', 'ordinary', '/ordinary'],
          ['post', '1', '/1'],
          ['blog', '1', '/1'],
          ['post', '0', '/post/0'],
          ['blog', '00123', '/blog/00123'],
          ['post', '1e3', '/post/1e3'],
          ['Business', 'ordinary', '/business/ordinary'],
          ['Admin News', 'ordinary', '/admin-news/ordinary'],
          ['admin', 'login', '/post/701'],
          ['core', 'admin', '/post/701'],
          ['install', 'rss', '/post/701'],
          ['Business', 'login', '/business/login'],
          ['admin', 'docs', '/post/701'],
          ['api', 'FONTS', '/post/701'],
          ['docs', 'themes', '/post/701'],
          ['install', '%62ackups', '/post/701'],
          ['Business', 'docs', '/business/docs'],
          ['admin', 'docs-news', '/docs-news'],
          ['admin', 'public', '/post/701'],
          ['core', 'server', '/post/701'],
          ['install', 'src', '/post/701'],
          ['src', 'ordinary', '/src/ordinary'],
        ])}.map(([category,slug,expected])=>{
          const item={id:'701',slug,category};
          const settings={permalinkStructure:'category',domainUrl:location.origin+${jsValue(base)}};
          return {category,slug,expected,path:utils.getPermalink(item,settings),absolute:utils.getPermalink(item,settings,true),stored:item.category};
        });
      })()`);
      for (const row of categoryLinks) {
        check(
          row.path === base + row.expected,
          'Browser category permalink mismatch: ' + JSON.stringify(row)
        );
        check(
          row.absolute === origin + base + row.expected,
          'Browser absolute category URL mismatch'
        );
        check(row.stored === row.category, 'Browser category label was mutated');
      }
      for (const prefix of ['admin', 'ADMIN', '%61dmin'])
        for (const actor of ['Guest', 'Root', 'Admin', 'Moderator', 'Writer', 'Member']) {
          const query = '?actor=' + actor;
          await navigate(base + '/' + prefix + '/business/' + slug + query);
          const staff = ['Root', 'Admin', 'Moderator', 'Writer'].includes(actor);
          await wait(
            staff
              ? "document.body.innerText.includes('Admin page not found')"
              : actor === 'Guest'
                ? "!!document.querySelector('input[type=password]')"
                : "document.body.innerText.includes('Routing QA')"
          );
          check(!(await evaluate(articleVisible)), 'Actor escaped admin routing ' + actor);
        }
      await navigate(base + '/business/' + slug);
      await wait(articleVisible);
      for (const key of reserved.filter((key) => key !== 'admin'))
        for (const form of [key, key.toUpperCase(), prefixForms(key)[3]]) {
          const tail = key === 'profile' ? 'business/' + slug : slug;
          await evaluate(
            'history.pushState({usr:null,key:"routing-qa",idx:1},"",' +
              JSON.stringify(base + '/' + form + '/' + tail) +
              ');window.dispatchEvent(new PopStateEvent("popstate",{state:history.state}));'
          );
          await wait('document.body.innerText.includes("This Page Isn\'t Available")');
          check(!(await evaluate(articleVisible)), 'Stale public body at ' + form);
          await send('Page.reload', { ignoreCache: true });
          await wait('document.body.innerText.includes("This Page Isn\'t Available")');
          check(!(await evaluate(articleVisible)), 'Reload public body at ' + form);
          await evaluate(
            'history.pushState({usr:null,key:"routing-back",idx:2},"",' +
              JSON.stringify(base + '/business/' + slug) +
              ');window.dispatchEvent(new PopStateEvent("popstate",{state:history.state}));'
          );
          await wait(articleVisible);
          check(true, 'Public recovery');
        }
      for (const invalid of [
        '%2561dmin/' + slug,
        '%252561dmin/' + slug,
        'admin%2fordinary',
        'admin%5cordinary',
        'business//' + slug,
      ]) {
        await navigate(base + '/' + invalid);
        await wait('document.body.innerText.includes("This Page Isn\'t Available")');
        check(
          !(await evaluate(articleVisible)),
          'Malformed namespace displayed an article: ' + invalid
        );
      }
      await navigate(base + '/business/' + slug);
      await wait(articleVisible);
      await evaluate('history.back()');
      await wait('document.body.innerText.includes("This Page Isn\'t Available")');
      check(
        !(await evaluate(articleVisible)),
        'Browser Back retained a public article under a system path'
      );
      await evaluate('history.forward()');
      await wait(articleVisible);
      check(true, 'Browser Forward recovered the legitimate article');
      await navigate(base + '/install/business/' + slug + '?boot404=1');
      await wait('document.body.innerText.includes("This Page Isn\'t Available")');
      await evaluate(
        'history.pushState({usr:null,key:"date-recovery",idx:1},"",' +
          JSON.stringify(base + '/2026/11/' + slug) +
          ');window.dispatchEvent(new PopStateEvent("popstate",{state:history.state}));'
      );
      await wait(articleVisible);
      check(true, 'Original 404 state must not poison a new valid route');

      const spaNavigate = (url) =>
        evaluate(
          'history.pushState({usr:null,key:"zero-slug",idx:3},"",' +
            JSON.stringify(url) +
            ');window.dispatchEvent(new PopStateEvent("popstate",{state:history.state}));'
        );
      const literalVisible = (token) =>
        '[...document.querySelectorAll("h1")].some(h=>h.innerText===' +
        JSON.stringify('Literal slug ' + token) +
        ') && document.body.innerText.includes(' +
        JSON.stringify('Literal slug body ' + token) +
        ')';
      for (const prefix of ['', '/post', '/blog']) {
        // /blog is also this fixture's subfolder basename; disambiguate it by nesting.
        if (!base && prefix === '/blog') continue;
        for (const token of prefix ? ['0', '00', '0002', '+1', '1e3'] : ['0']) {
          const target = base + prefix + '/' + encodeURIComponent(token);
          for (const mode of ['direct', 'spa']) {
            if (mode === 'direct') await navigate(target);
            else {
              await navigate(base + '/business/' + slug);
              await wait(articleVisible);
              await spaNavigate(target);
            }
            await wait(literalVisible(token));
            check(
              await evaluate(
                'window.__qaFetches.some(r=>r.path.endsWith("/get_post.php") && new URLSearchParams(r.query).get("slug")===' +
                  JSON.stringify(token) +
                  ')'
              ),
              mode + ' must fetch exact slug ' + target
            );
            check(!(await evaluate(articleVisible)), 'Stale article at literal slug ' + target);
          }
        }
      }
      await navigate(base + '/post/701');
      await wait(articleVisible);
      check(
        await evaluate(
          'window.__qaFetches.some(r=>r.path.endsWith("/get_post.php") && new URLSearchParams(r.query).get("id")==="701")'
        ),
        'Positive canonical ID still uses id lookup'
      );
      const zeroPageVisible =
        '[...document.querySelectorAll("h1")].some(h=>h.innerText==="Literal zero Page") && document.body.innerText.includes("Literal zero Page body.")';
      await navigate(base + '/0?qaType=page');
      await wait(zeroPageVisible);
      await send('Page.reload', { ignoreCache: true });
      await wait(zeroPageVisible);
      check(true, 'Zero Page supports direct load and hard reload');
      await navigate(base + '/business/' + slug + '?qaType=page');
      await wait(articleVisible);
      await spaNavigate(base + '/0?qaType=page');
      await wait(zeroPageVisible);
      check(true, 'Zero Page supports SPA navigation');
      for (const prefix of ['/post', ...(base ? ['/blog'] : [])]) {
        await navigate(base + prefix + '/0?qaType=page');
        await wait('document.body.innerText.includes("This Page Isn\'t Available")');
        check(!(await evaluate(zeroPageVisible)), 'Legacy Post-only route exposed a Page');
      }
      for (const [tail, title, body, endpoint] of [
        ['/post/704', 'Fallback docs Post', 'Correct fallback Post body.', 'get_post.php'],
        ['/page/704', 'Fallback login Page', 'Correct fallback Page body.', 'get_pages.php'],
      ]) {
        const marker = tail.startsWith('/page/') ? '&voncms_page=1' : '';
        const target = base + tail + '?qaType=fallback' + marker;
        const visible =
          '[...document.querySelectorAll("h1")].some(h=>h.innerText===' +
          JSON.stringify(title) +
          ') && document.body.innerText.includes(' +
          JSON.stringify(body) +
          ')';
        await navigate(target);
        await wait(visible);
        check(
          await evaluate(
            'window.__qaFetches.some(r=>r.path.endsWith(' +
              JSON.stringify(endpoint) +
              ')&&new URLSearchParams(r.query).get("id")==="704")'
          ),
          'Fallback ID reaches the correct API type'
        );
        await send('Page.reload', { ignoreCache: true });
        await wait(visible);
        check(true, 'Fallback ID hard reload retains identity');
        await spaNavigate(base + '/business/' + slug + '?qaType=fallback');
        await wait(articleVisible);
        await spaNavigate(target);
        await wait(visible);
        check(true, 'Fallback ID SPA retains identity');
      }
      await navigate(base + '/page/999999?qaType=fallback&voncms_page=1');
      await wait('document.body.innerText.includes("This Page Isn\'t Available")');
      check(!(await evaluate(articleVisible)), 'Missing Page ID must not fall back to a Post');
      const legacyVisible =
        '[...document.querySelectorAll("h1")].some(h=>h.innerText==="Legacy Page category article") && document.body.innerText.includes("Correct legacy category Post body.")';
      for (const query of [
        'qaType=fallback',
        'qaType=fallback&voncms_page=0',
        'qaType=fallback&voncms_page=1&voncms_page=0',
      ]) {
        await navigate(base + '/page/704?' + query);
        await wait(legacyVisible);
        check(true, 'Unmarked or invalid Page discriminator preserves legacy article');
        await send('Page.reload', { ignoreCache: true });
        await wait(legacyVisible);
      }
      await spaNavigate(base + '/page/704?qaType=fallback&voncms_page=1');
      await wait(
        '[...document.querySelectorAll("h1")].some(h=>h.innerText==="Fallback login Page")'
      );
      await spaNavigate(base + '/page/704?qaType=fallback');
      await wait(legacyVisible);
      check(true, 'Same-path query transitions preserve separate Page and legacy Post identities');

      const initialMissingPage = base + '/page/704?boot404=1&voncms_page=1';
      await navigate(initialMissingPage);
      await wait(visible404);
      const initialPageLoad = documentLoads;
      await spaNavigate(base + '/page/704?qaType=fallback');
      await wait(legacyVisible);
      check(
        documentLoads === initialPageLoad,
        'Changing the Page discriminator must resolve the Post in the same document'
      );
    }
    check(exceptions.length === 0, 'Unexpected browser exception: ' + exceptions.join('\n'));
  } finally {
    if (send) await send('Browser.close').catch(() => {});
    if (chrome && chrome.exitCode === null)
      await Promise.race([new Promise((r) => chrome.once('exit', r)), pause(3000)]);
    if (chrome && chrome.exitCode === null) {
      chrome.kill();
      await pause(1000);
    }
    if (socket) socket.close();
    if (server) await server.close();
    assert.equal(path.dirname(path.resolve(temp)), path.resolve(os.tmpdir()));
    assert.ok(path.basename(temp).startsWith('voncms-public-routing-'));
    fs.rmSync(temp, { recursive: true, force: true });
  }
}

async function apache() {
  const binary = process.env.HTTPD_BIN;
  const php = process.env.PHP_BIN;
  if (!binary || !fs.existsSync(binary) || !php)
    throw new Error('NOT_RUN: set HTTPD_BIN and PHP_BIN');
  const filename = (p) => p.replaceAll('\\', '/');
  const serverRoot = path.resolve(path.dirname(binary), '..');
  const write = (name, value) => {
    const destination = path.join(temp, name);
    fs.mkdirSync(path.dirname(destination), { recursive: true });
    fs.writeFileSync(destination, value);
    return destination;
  };
  const repair = read('public/api/system/repair_htaccess.php').match(
    /function getHtaccessContent\(\$prefix\)[\s\S]*?^}/m
  )?.[0];
  const installer = read('public/api/install.php').match(
    /\$htaccessContent = <<<EOT\r?\n[\s\S]*?\r?\n[ \t]*EOT;/
  )?.[0];
  assert.ok(repair && installer, 'Actual installer/repair templates are required');
  const render = (code, ...args) => {
    const r = spawnSync(php, ['-r', code, ...args], { encoding: 'utf8', windowsHide: true });
    assert.equal(r.status, 0, r.stderr);
    assert.equal(r.stderr, '');
    return r.stdout;
  };
  const categoryFallback = (id, slug) =>
    render(
      'require $argv[1]; echo buildCanonicalContentPath(["id"=>$argv[2],"category"=>"admin","slug"=>$argv[3]],"category");',
      path.join(root, 'public', 'seo_route_helper.php'),
      String(id),
      slug
    );
  const deploy = process.env.VONCMS_ROUTING_APACHE_BASELINE
    ? fs.readFileSync(process.env.VONCMS_ROUTING_APACHE_BASELINE, 'utf8')
    : read('public/.htaccess');
  const variants = new Map([
    ['deploy', { rules: deploy }],
    ['source', { rules: read('.htaccess'), child: deploy }],
    ['installed', { rules: render(installer + ' echo $htaccessContent;') }],
    ['repaired', { rules: render(repair + " echo getHtaccessContent('');") }],
    [
      'source-repaired',
      {
        rules: render(repair + " echo getHtaccessContent('public/');"),
        child: render(repair + " echo getHtaccessContent('');"),
      },
    ],
  ]);
  const temp = fs.mkdtempSync(path.join(os.tmpdir(), 'voncms-routing-apache-'));
  let apacheProcess;
  try {
    for (const [name, variant] of variants) {
      write(name + '/.htaccess', variant.rules);
      write(name + '/docs/fixture.txt', 'DOCUMENTATION_FIXTURE');
      const pub = name + (variant.child ? '/public' : '');
      if (variant.child) {
        write(pub + '/.htaccess', variant.child);
        write(name + '/src/fixture.txt', 'SOURCE_FIXTURE');
      }
      for (const file of [
        'api/fixture.php',
        'api/system/fixture.php',
        'api/mail_helper.php',
        'index.php',
        'uploads/fixture.png',
      ])
        write(pub + '/' + file, 'ROUTING_FIXTURE');
    }
    const port = await new Promise((resolve, reject) => {
      const socket = net.createServer();
      socket.once('error', reject);
      socket.listen(0, '127.0.0.1', () => {
        const port = socket.address().port;
        socket.close(() => resolve(port));
      });
    });
    const moduleNames = new Set([
      'authz_core_module',
      'authz_host_module',
      'access_compat_module',
      'dir_module',
      'mime_module',
      'rewrite_module',
      'headers_module',
      'env_module',
      'setenvif_module',
      'filter_module',
      'deflate_module',
      'log_config_module',
      'alias_module',
    ]);
    const modules = fs
      .readFileSync(path.join(serverRoot, 'conf/httpd.conf'), 'utf8')
      .split(/\r?\n/)
      .filter(
        (line) =>
          /^\s*LoadModule\s+(\S+)/.test(line) &&
          moduleNames.has(line.match(/^\s*LoadModule\s+(\S+)/)[1])
      );
    const aliases = [
      ['blog', 'deploy'],
      ...[...variants.keys()].filter((n) => n !== 'deploy').map((n) => [n, n]),
    ]
      .map(([url, dir]) => 'Alias /' + url + '/ "' + filename(path.join(temp, dir)) + '/"')
      .join('\n');
    const config = write(
      'httpd.conf',
      [
        'ServerRoot "' + filename(serverRoot) + '"',
        ...modules,
        'Listen 127.0.0.1:' + port,
        'ServerName 127.0.0.1',
        'PidFile "' + filename(path.join(temp, 'httpd.pid')) + '"',
        'ErrorLog "' + filename(path.join(temp, 'error.log')) + '"',
        'TypesConfig "' + filename(path.join(serverRoot, 'conf/mime.types')) + '"',
        'DocumentRoot "' + filename(path.join(temp, 'deploy')) + '"',
        aliases,
        '<Directory "' + filename(temp) + '">',
        'AllowOverride All',
        'Require all granted',
        'Options FollowSymLinks',
        '</Directory>',
      ].join('\n')
    );
    const syntax = spawnSync(binary, ['-t', '-f', config], { encoding: 'utf8', windowsHide: true });
    assert.equal(syntax.status, 0, syntax.stderr);
    apacheProcess = spawn(binary, ['-X', '-f', config], {
      windowsHide: true,
      stdio: ['ignore', 'ignore', 'pipe'],
    });
    let output = '';
    apacheProcess.stderr.on('data', (b) => (output += b));
    const origin = 'http://127.0.0.1:' + port;
    let ready = false;
    for (let i = 0; i < 60; i++) {
      if (apacheProcess.exitCode !== null) throw new Error('QA Apache exited: ' + output);
      try {
        await fetch(origin + '/api/fixture.php');
        ready = true;
        break;
      } catch {
        await new Promise((r) => setTimeout(r, 100));
      }
    }
    check(ready, 'Isolated Apache did not start');
    for (const [prefix, slug, id, ordinaryPath] of [
      ['', 'docs', 67, '/business/docs'],
      ['/blog', 'docs', 67, '/business/docs'],
      ['/source', 'src', 76, '/src/ordinary'],
      ['/source-repaired', 'src', 76, '/src/ordinary'],
    ]) {
      const fallbackPath = categoryFallback(id, slug);
      const folder = await fetch(origin + prefix + '/' + slug, { redirect: 'manual' });
      const target = await fetch(origin + prefix + fallbackPath, { redirect: 'manual' });
      const ordinary = await fetch(origin + prefix + ordinaryPath, { redirect: 'manual' });
      check(
        folder.status === 301 &&
          new URL(folder.headers.get('location'), origin).pathname === prefix + '/' + slug + '/',
        prefix + '/' + slug + ' is a real directory and must not be used for the article'
      );
      check(
        fallbackPath === '/post/' + id &&
          target.status === 200 &&
          (await target.text()) === 'ROUTING_FIXTURE',
        prefix + ' generated fallback must reach the document router instead of the directory'
      );
      check(
        ordinary.status === 200 && (await ordinary.text()) === 'ROUTING_FIXTURE',
        prefix + ordinaryPath + ' still reaches the document router'
      );
    }
    for (const prefix of ['', '/blog', '/source', '/installed', '/repaired', '/source-repaired']) {
      for (const [tail, expected] of [
        ['/api/fixture.php', 200],
        ['/api/system/fixture.php', 200],
        ['/api/missing', 404],
        ['/api/missing/deep/path', 404],
        ['/api/system/missing.php', 404],
        ['/api/fixture.php/extra', 404],
        ['/api/mail_helper.php', 403],
        ['/uploads/fixture.png', 200],
        ['/uploads/missing', 404],
        ['/core/missing', 403],
        ['/temp_update/missing', 403],
      ]) {
        const effectiveTail =
          prefix.includes('source') && tail === '/uploads/fixture.png' ? '/public' + tail : tail;
        const response = await fetch(origin + prefix + effectiveTail, { redirect: 'manual' });
        const body = await response.text();
        check(
          response.status === expected,
          prefix + tail + ' expected ' + expected + ', got ' + response.status
        );
        if (expected === 200)
          check(body === 'ROUTING_FIXTURE', 'Valid file changed: ' + prefix + tail);
      }
      if (prefix.includes('source')) {
        const response = await fetch(origin + prefix + '/public/api/missing/deep/path');
        check(response.status === 404, 'Direct Source public path missing API must be 404');
      }
    }
    check(
      !fs.readFileSync(path.join(temp, 'error.log'), 'utf8').includes('AH00124'),
      'Missing API caused an Apache internal redirect loop'
    );
  } finally {
    if (apacheProcess && apacheProcess.exitCode === null) {
      apacheProcess.kill();
      await new Promise((r) => apacheProcess.once('exit', r));
    }
    assert.equal(path.dirname(path.resolve(temp)), path.resolve(os.tmpdir()));
    assert.ok(path.basename(temp).startsWith('voncms-routing-apache-'));
    fs.rmSync(temp, { recursive: true, force: true });
  }
}

(async () => {
  if (process.argv.includes('--php')) phpPolicy();
  if (process.argv.includes('--profile-card')) {
    const php = require('./lint-php.cjs').findPhpBinary();
    if (!php) throw new Error('NOT_RUN: Profile Card verification requires PHP with SQLite');
    const result = spawnSync(
      php,
      [path.join(root, 'server/integration/users/public-admin-profile.php')],
      {
        encoding: 'utf8',
        windowsHide: true,
      }
    );
    assert.equal(result.status, 0, result.stderr || result.stdout);
    console.log(result.stdout.trim());
  }
  if (
    process.argv.includes('--browser') ||
    process.argv.includes('--discussion') ||
    process.argv.includes('--scroll-top') ||
    process.argv.includes('--toc') ||
    process.argv.includes('--promo-header') ||
    process.argv.includes('--profile-card')
  )
    await browser();
  if (process.argv.includes('--apache')) await apache();
  console.log(
    'PASS Public routing: ' +
      checks +
      ' checks' +
      (process.argv.includes('--browser') ||
      process.argv.includes('--discussion') ||
      process.argv.includes('--scroll-top') ||
      process.argv.includes('--toc') ||
      process.argv.includes('--promo-header') ||
      process.argv.includes('--profile-card')
        ? ' (actual App, synthetic API, real Chrome)'
        : process.argv.includes('--apache')
          ? ' (actual Apache and generated templates, route policy)'
          : ' (actual route tree and policy)')
  );
})().catch((error) => {
  console.error(error.stack);
  process.exitCode = /NOT_RUN:/.test(error.message) ? 2 : 1;
});
