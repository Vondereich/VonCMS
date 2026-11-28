// Real PHP-CGI security bootstrap, native sessions and headers; no CMS config/DB.
const assert = require('node:assert/strict');
const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');
const { spawnSync } = require('node:child_process');
const root = path.resolve(__dirname, '../../..');
const php = process.env.PHP_BIN;
assert.ok(php, 'Set PHP_BIN to supported 64-bit PHP');
const cgi = path.join(path.dirname(php), process.platform === 'win32' ? 'php-cgi.exe' : 'php-cgi');
const temp = fs.mkdtempSync(path.join(os.tmpdir(), 'voncms-public-read-'));
const quote = (s) => "'" + s.replaceAll('\\', '\\\\').replaceAll("'", "\\'") + "'";
let checks = 0;
const documents = [];
const browserUA =
  'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/145.0.0.0 Safari/537.36';

async function browserChecks() {
  if (!process.argv.includes('--browser')) return;
  const { createRequire } = require('node:module');
  const external = process.argv[process.argv.indexOf('--browser') + 1];
  const browserRequire = external ? createRequire(path.join(external, 'package.json')) : require;
  const { chromium } = browserRequire('playwright');
  const ts = require('typescript');
  const file = path.join(root, 'src/plugins/von-core/features/public/PublicSite.tsx');
  const source = fs.readFileSync(file, 'utf8');
  const ast = ts.createSourceFile(file, source, ts.ScriptTarget.Latest, true, ts.ScriptKind.TSX);
  let callback;
  function visit(node) {
    if (
      ts.isCallExpression(node) &&
      node.expression.getText(ast) === 'useEffect' &&
      node.arguments[0]?.getText(ast).includes('API.trackMonolithic')
    )
      callback = node.arguments[0].getText(ast);
    ts.forEachChild(node, visit);
  }
  visit(ast);
  assert.ok(callback, 'Use the actual native tracking Effect, not a replacement gate');
  const effect = ts.transpileModule(`const actualTrackingEffect = (${callback});`, {
    compilerOptions: { target: ts.ScriptTarget.ES2022, module: ts.ModuleKind.None },
  }).outputText;
  const browser = await chromium.launch({
    executablePath:
      process.env.CHROME_BIN || 'C:/Program Files/Google/Chrome/Application/chrome.exe',
    headless: true,
  });
  let cases = 0;
  try {
    const context = await browser.newContext({ userAgent: browserUA });
    const page = await context.newPage();
    await page.route('**/*', (route) =>
      route.fulfill({ contentType: 'text/html', body: '<html></html>' })
    );
    const marked = documents.find((sample) => sample.marker);
    assert.ok(marked, 'A real PHP crawler document is required for the negative control');
    for (const sample of [
      ...documents,
      { ...marked, ua: 'negative control: removed crawler marker', marker: '' },
    ]) {
      await page.goto(`http://qa.invalid${sample.base}/article`);
      await page.setContent(`<html><head>${sample.marker}</head><body></body></html>`);
      for (const mode of ['strict', 'balanced', 'hybrid']) {
        for (const view of ['home', 'single-post']) {
          const result = await page.evaluate(
            async ({ effect, mode, view }) => {
              const calls = [];
              const runtime = {
                analyticsPluginActive: true,
                consentRequired: false,
                measurementMode: mode,
                currentView: view,
                selectedPostId: '9',
                selectedPageId: null,
                analyticsTrackingAllowed: () => true,
                clearNativeAnalyticsIdentity: () => {},
                nativeAnalyticsCookieName: () => 'qa_identity',
                API: { trackMonolithic: '/api/track_monolithic.php' },
                vonFetch: async (url, options) => {
                  calls.push({ url, payload: JSON.parse(options.body) });
                  return { json: async () => ({ retry: false }) };
                },
              };
              const trackingEffect = new Function(
                ...Object.keys(runtime),
                `${effect}\nreturn actualTrackingEffect;`
              )(...Object.values(runtime));
              const cleanup = trackingEffect();
              await new Promise((resolve) => setTimeout(resolve, 0));
              cleanup?.();
              return { calls, ua: navigator.userAgent };
            },
            { effect, mode, view }
          );
          assert.equal(result.ua, browserUA);
          assert.equal(
            result.calls.length,
            sample.marker ? 0 : 1,
            `${sample.base}/${sample.ua}/${mode}/${view}`
          );
          cases++;
        }
      }
    }
    console.log(
      `PASS Crawler documents: ${cases} actual tracking Effect cases in Chrome; PHP bot documents render with Chrome UA and send no beacon; ordinary Linux/CUBOT and removed-marker negative controls still send. Transport simulated, no live data.`
    );
  } finally {
    await browser.close();
  }
}
function run(base, script, options = {}) {
  const file = path.join(temp, 'worker.php');
  fs.writeFileSync(
    file,
    `<?php
session_save_path(${quote(temp)});
$_SERVER['SCRIPT_NAME']=${quote(base + script)};
$_SERVER['REQUEST_URI']=${quote(base + (options.route || '/'))};
$_COOKIE=${options.cookie ? "[session_name()=>'qa-session', 'voncms_remember'=>'fixture-only']" : '[]'};
${options.seed ? "session_id('qa-session');session_start();$_SESSION=['user'=>['id'=>'1','role'=>'Root'],'ua_bind'=>hash('sha256','Old UA')];session_write_close();" : ''}
require ${quote(path.join(root, 'public/security.php'))};
require ${quote(path.join(root, 'public/api/analytics_consent_helper.php'))};
${options.html ? "header('Content-Type: text/html; charset=UTF-8');" : script !== '/index.php' ? `header('Content-Type: ${script.startsWith('/api') ? 'application/json' : 'application/xml'}; charset=UTF-8');` : ''}
${options.token ? '$token=CSRFProtection::getToken();' : "$token='';"}
${options.deny ? 'SessionManager::requireStaff();' : ''}
${options.status ? `http_response_code(${options.status});` : ''}
echo json_encode(['active'=>session_status()===PHP_SESSION_ACTIVE,'token'=>$token,'marker'=>voncms_tracking_document_meta($voncmsStatelessRead)]);`
  );
  const result = spawnSync(cgi, ['-d', 'display_errors=1', '-d', 'log_errors=0', file], {
    encoding: 'utf8',
    env: {
      ...process.env,
      REDIRECT_STATUS: '1',
      SCRIPT_FILENAME: file,
      REQUEST_METHOD: options.method || 'GET',
      HTTP_USER_AGENT: options.ua || 'Ordinary Browser',
      HTTP_ACCEPT: 'text/html',
      HTTP_HOST: 'qa.invalid',
      SERVER_PROTOCOL: 'HTTP/1.1',
    },
  });
  assert.equal(result.status, 0, result.stderr + result.stdout);
  assert.equal(result.stderr, '');
  const [headers, ...body] = result.stdout.split(/\r?\n\r?\n/);
  return {
    headers,
    body: JSON.parse(body.join('\n\n')),
    status: Number(headers.match(/^Status: (\d+)/m)?.[1] || 200),
  };
}
async function main() {
  try {
    for (const base of ['', '/zangetsu']) {
      for (const script of [
        '/index.php',
        '/api/get_posts.php',
        '/api/get_settings.php',
        '/api/get_pages.php',
        '/api/get_comments.php',
        '/api/check_auth.php',
        '/rss.php',
        '/sitemap.php',
        '/llms.php',
      ]) {
        for (const ua of ['Ordinary Browser', 'Googlebot', 'GPTBot']) {
          const result = run(base, script, { ua });
          assert.equal(
            result.body.active,
            false,
            base + script + ': cookieless read created a session'
          );
          if (script === '/index.php') documents.push({ base, ua, marker: result.body.marker });
          assert.doesNotMatch(result.headers, /Set-Cookie:/i);
          assert.match(
            result.headers,
            script.endsWith('/check_auth.php') || script.endsWith('/index.php')
              ? /Cache-Control: private, no-store/i
              : /Cache-Control: public, max-age=60/i
          );
          assert.match(result.headers, /Vary:.*Cookie/i);
          assert.equal(
            result.body.marker,
            ua === 'Ordinary Browser' ? '' : '<meta name="voncms-tracking" content="excluded">'
          );
          checks++;
        }
      }
      const html = run(base, '/index.php', { html: true, ua: 'ExaSearchBot/1.0' });
      assert.match(html.headers, /Cache-Control: private, no-store/i);
      assert.match(html.headers, /Vary:.*User-Agent/i);
      assert.doesNotMatch(html.headers, /Set-Cookie:/i);
      assert.equal(html.body.active, false);
      assert.equal(html.body.marker, '<meta name="voncms-tracking" content="excluded">');
      checks++;
      for (const ua of [browserUA, 'Mozilla/5.0 (Linux; Android 10; CUBOT X30) Chrome/145.0.0.0']) {
        const ordinary = run(base, '/index.php', { ua });
        assert.equal(ordinary.body.marker, '');
        assert.match(ordinary.headers, /Cache-Control: private, no-store/i);
        documents.push({ base, ua, marker: ordinary.body.marker });
        checks++;
      }
      for (const options of [{ cookie: true }, { method: 'POST' }, { token: true }]) {
        const result = run(base, '/api.php', options);
        assert.equal(result.body.active, true);
        assert.match(result.headers, /Cache-Control: private, no-store/);
        if (options.token) assert.match(result.body.token, /^[a-f0-9]{64}$/);
        checks++;
      }
      for (const route of [
        '/admin',
        '/ADMIN/posts',
        '/login',
        '/register',
        '/reset-password',
        '/install',
      ]) {
        const result = run(base, '/index.php', { route });
        assert.equal(result.body.active, true, 'Private/auth route must retain its session');
        assert.match(result.headers, /Cache-Control: private, no-store/);
        checks++;
      }
      const mismatch = run(base, '/api/check_auth.php', { cookie: true, seed: true });
      assert.equal(mismatch.status, 401);
      assert.equal(mismatch.body.code, 'SESSION_HIJACK');
      assert.doesNotMatch(mismatch.headers, /Cache-Control: public/);
      const denial = run(base, '/api/get_posts.php', { deny: true });
      assert.equal(denial.status, 401);
      assert.doesNotMatch(denial.headers, /Cache-Control: public/);
      checks += 2;
    }
    assert.equal(fs.readdirSync(temp).filter((file) => file.startsWith('sess_')).length >= 1, true);
    console.log(
      `PASS Public read bootstrap: ${checks} native CGI session/header controls; root/subfolder, crawler lookalikes, auth pages, token creation and UA mismatch. No installed data.`
    );
    await browserChecks();
  } finally {
    assert.equal(path.dirname(temp), fs.realpathSync(os.tmpdir()));
    assert.match(path.basename(temp), /^voncms-public-read-/);
    fs.rmSync(temp, { recursive: true, force: true });
  }
}
main().catch((error) => {
  console.error(error);
  process.exitCode = 1;
});
