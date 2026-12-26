<?php
// Isolated source-level regression checks. No installed site, production DB, or mail delivery.
$root = dirname(__DIR__, 2);
require_once $root . '/public/core/DataBoundary.php';
$checks = 0;
function check(bool $ok, string $message): void
{
  global $checks;
  if (!$ok) {
    throw new RuntimeException($message);
  }
  $checks++;
}
function declaration(string $path, string $needle): string
{
  $source = file_get_contents($path);
  $start = strpos($source, $needle);
  if ($start === false) {
    throw new RuntimeException('Missing declaration: ' . $needle);
  }
  $tokens = token_get_all('<?php ' . substr($source, $start));
  $result = '';
  $depth = 0;
  $opened = false;
  foreach (array_slice($tokens, 1) as $token) {
    $text = is_array($token) ? $token[1] : $token;
    $result .= $text;
    if (
      $token === '{' ||
      (is_array($token) && in_array($token[0], [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true))
    ) {
      $depth++;
      $opened = true;
    } elseif ($token === '}' && --$depth === 0 && $opened) {
      return $result;
    }
  }
  throw new RuntimeException('Incomplete declaration.');
}
function loadFunction(string $file, string $name): void
{
  global $root;
  eval(declaration($root . '/' . $file, 'function ' . $name . '('));
}
function rejected(callable $callback): bool
{
  try {
    $callback();
    return false;
  } catch (Throwable $error) {
    return true;
  }
}
function cleanup(string $path): void
{
  if (is_file($path)) {
    unlink($path);
    return;
  }
  foreach (array_diff(scandir($path) ?: [], ['.', '..']) as $item) {
    cleanup($path . '/' . $item);
  }
  rmdir($path);
}
class ResponseHelper
{
  public static function sendError(mixed $message, int $status = 400): never
  {
    throw new RuntimeException((string) $message, $status);
  }
}
function sendApiHeaders(...$args): void {}

if (($argv[1] ?? '') === '--security-log-worker') {
  $fixture = $argv[2];
  define('VONCMS_CORE_LOADED', true);
  require_once $root . '/public/core/RateLimiter.php';
  require_once $root . '/public/api/security/SecurityLogger.php';
  (new ReflectionProperty(RateLimiter::class, 'storageDir'))->setValue(null, $fixture . '/');
  $pdo = new PDO('sqlite:' . $fixture . '/security-events.sqlite');
  $pdo->exec('PRAGMA busy_timeout = 5000');
  $_SERVER['REMOTE_ADDR'] = '192.0.2.9';
  $_SERVER['REQUEST_URI'] = '/api/login.php';
  file_put_contents($fixture . '/event-' . $argv[3] . '.ready', 'ready');
  $deadline = microtime(true) + 10;
  while (!is_file($fixture . '/events.go')) {
    if (microtime(true) > $deadline) {
      throw new RuntimeException('Security event barrier timed out.');
    }
    usleep(10000);
    clearstatcache();
  }
  echo RateLimiter::consumeAttempt('login:ip:security-race') ? 'admitted' : 'rejected';
  exit();
}

// Force both legacy prechecks through one barrier; the real atomic gate must
// still admit only one request. No endpoint bootstrap or comment DB is loaded.
if (($argv[1] ?? '') === '--comment-quota-worker') {
  $fixture = $argv[2];
  $workerId = $argv[3];
  define('VONCMS_CORE_LOADED', true);
  require_once $root . '/public/core/RateLimiter.php';
  $workerStorage = new ReflectionProperty(RateLimiter::class, 'storageDir');
  $workerStorage->setValue(null, $fixture . '/');
  class CommentQuotaRateLimiter extends RateLimiter
  {
    private static function barrier(): void
    {
      global $fixture, $workerId;
      file_put_contents($fixture . '/comment-' . $workerId . '.ready', 'ready');
      $deadline = microtime(true) + 10;
      while (!is_file($fixture . '/comments.go')) {
        if (microtime(true) > $deadline) {
          throw new RuntimeException('Comment quota barrier timed out.');
        }
        usleep(10000);
        clearstatcache();
      }
    }
    public static function requireNotLimited($identifier = null)
    {
      parent::requireNotLimited($identifier);
      self::barrier();
    }
    public static function requireAttempt($identifier = null)
    {
      self::barrier();
      parent::requireAttempt($identifier);
    }
  }
  class CSRFProtection
  {
    public static function requireToken(): void {}
  }
  $action = 'add';
  $hasValidSession = false;
  $_SERVER['REMOTE_ADDR'] = '198.51.100.73';
  eval(
    str_replace(
      'RateLimiter::',
      'CommentQuotaRateLimiter::',
      declaration($root . '/public/api/save_comments.php', "if (\$action === 'add')"),
    )
  );
  echo json_encode(['continued' => true]);
  exit();
}
$temp = sys_get_temp_dir() . '/voncms-hardening-' . bin2hex(random_bytes(6));
mkdir($temp);
$checkingImageDeprecations = false;
try {
  eval(declaration($root . '/public/security.php', 'class CSRFProtection'));
  // Token generation now ensures a native session; keep its storage isolated.
  session_save_path($temp);
  session_start();
  $savedRequestState = [$_SERVER, $_POST, $_SESSION ?? []];
  $csrfInput = new ReflectionProperty(CSRFProtection::class, 'cachedInput');
  $_SESSION = [];
  $csrfToken = CSRFProtection::getToken();
  check(strlen($csrfToken) === 64 && ctype_xdigit($csrfToken), 'CSRF token format changed.');
  check(CSRFProtection::getToken() === $csrfToken, 'CSRF token unexpectedly rotated.');
  foreach ([false, 17, [], new stdClass()] as $invalidToken) {
    $_SESSION['csrf_token'] = $invalidToken;
    check(is_string(CSRFProtection::getToken()), 'Malformed session CSRF token was not repaired.');
  }
  $_SESSION['csrf_token'] = $csrfToken;
  foreach (
    [
      [$csrfToken, '', '{}', true],
      ['forged', $csrfToken, '{}', false],
      ['', $csrfToken, '{}', true],
      ['', '', json_encode(['csrf_token' => $csrfToken]), true],
      ['', '', '{invalid', false],
      [[], [], '{"csrf_token":[]}', false],
      ['', '', '{"csrf_token":17}', false],
      ['', '', '{}', false],
    ]
    as [$headerToken, $postToken, $body, $valid]
  ) {
    $_SERVER['CONTENT_TYPE'] = 'application/json';
    $_SERVER['HTTP_X_CSRF_TOKEN'] = $headerToken;
    $_POST = ['csrf_token' => $postToken];
    $csrfInput->setValue(null, $body);
    check(
      CSRFProtection::validateToken() === $valid,
      'CSRF precedence or malformed-input boundary changed.',
    );
    check(CSRFProtection::getRequestBody() === $body, 'CSRF body cache changed request bytes.');
  }
  $csrfInput->setValue(null, false);
  try {
    CSRFProtection::getRequestBody();
    check(false, 'Unreadable CSRF body was accepted.');
  } catch (RuntimeException $error) {
    check($error->getCode() === 400, 'Unreadable CSRF body must be a validation failure.');
  }
  $csrfInput->setValue(null, null);
  [$_SERVER, $_POST, $_SESSION] = $savedRequestState;
  if (($argv[1] ?? '') === '--csrf-only') {
    echo "PASS CSRF boundary: $checks assertions (real extracted class; isolated request/session data).\n";
    return;
  }
  require_once $root . '/public/seo_schema_helper.php';
  require_once $root . '/public/api/content_embed_helper.php';
  class SessionManager
  {
    public static bool $admin = false;
    public static function isAdmin(): bool
    {
      return self::$admin;
    }
  }
  $postSource = file_get_contents($root . '/public/api/save_post.php');
  $filterStart = strpos($postSource, 'if (!SessionManager::isAdmin())');
  $filterEnd = strpos($postSource, "if (function_exists('sanitize_input'))", $filterStart);
  check($filterStart !== false && $filterEnd !== false, 'Post preprocessing boundary not found.');
  $postFilter = substr($postSource, $filterStart, $filterEnd - $filterStart);
  $pageSource = file_get_contents($root . '/public/api/save_page.php');
  $pageFilterStart = strpos($pageSource, 'if (!SessionManager::isAdmin())');
  $pageFilterEnd = strpos($pageSource, "if (function_exists('sanitize_input'))", $pageFilterStart);
  check(
    $pageFilterStart !== false && $pageFilterEnd !== false,
    'Page preprocessing boundary not found.',
  );
  $contentFilters = [
    'post' => $postFilter,
    'page' => substr($pageSource, $pageFilterStart, $pageFilterEnd - $pageFilterStart),
  ];
  foreach ($contentFilters as $kind => $filter) {
    foreach ([false, true] as $admin) {
      SessionManager::$admin = $admin;
      foreach (
        [
          'java&#x73;cript:alert(1)',
          'javascript&#58;alert(1)',
          'java&#115;cript:alert(1)',
          'javascript:alert(1)',
          'JaVaScRiPt:alert(1)',
          'java&#9;script:alert(1)',
          'java&#10;script:alert(1)',
          'vbscript:msgbox(1)',
          'data:text/html,&lt;script&gt;alert(1)&lt;/script&gt;',
        ]
        as $url
      ) {
        $rawContent = '<p>Keep <a href="' . $url . '">Link</a><img src="' . $url . '"></p>';
        eval($filter);
        $parsed = new DOMDocument('1.0', 'UTF-8');
        @$parsed->loadHTML($rawContent);
        check(
          !$parsed->getElementsByTagName('a')->item(0)?->hasAttribute('href') &&
            !$parsed->getElementsByTagName('img')->item(0)?->hasAttribute('src') &&
            str_contains($rawContent, 'Keep'),
          $kind . ' retained an unsafe stored URL: ' . $url,
        );
      }
      foreach (['svg', 'math'] as $foreign) {
        foreach (['script', 'style'] as $rawTag) {
          $rawContent =
            '<p>Keep</p><' .
            $foreign .
            '><' .
            $rawTag .
            '>' .
            '<p><a href="java&#x73;cript:alert(1)">Link</a><img src=x onerror=alert(1)></p>' .
            '</' .
            $rawTag .
            '></' .
            $foreign .
            '>';
          eval($filter);
          check(
            !str_contains($rawContent, 'onerror') &&
              !str_contains($rawContent, 'alert(1)') &&
              str_contains($rawContent, 'Keep'),
            $kind . ' retained parser-hidden markup in ' . $foreign . '/' . $rawTag,
          );
        }
      }
      foreach (
        ['data:image/png;base64,iVBORw0KGgo=', 'DaTa:image/svg+xml,%3Csvg%3E']
        as $inlineImage
      ) {
        $rawContent = '<p>Keep draft</p><img src="' . $inlineImage . '" alt="Pasted">';
        $inlineError = null;
        try {
          eval($filter);
        } catch (Throwable $error) {
          $inlineError = $error;
        }
        check(
          $inlineError instanceof RuntimeException &&
            $inlineError->getCode() === 400 &&
            str_contains($inlineError->getMessage(), 'Media Library'),
          $kind . ' silently discarded an inline image instead of returning a validation error.',
        );
      }
      $rawContent =
        '<a href="https://example.test/a b">Invalid space</a>' .
        '<a href="https://example.test/a%20b">Encoded space</a>' .
        '<a href="https://example.test/café">Unicode</a>' .
        '<img src="/uploads/photo.webp" alt="Upload">' .
        '<pre><code>&lt;img src="data:image/png;base64,example"&gt;</code></pre>';
      eval($filter);
      $urlControls = new DOMDocument('1.0', 'UTF-8');
      @$urlControls->loadHTML($rawContent);
      $links = $urlControls->getElementsByTagName('a');
      check(
        !$links->item(0)?->hasAttribute('href') &&
          $links->item(1)?->getAttribute('href') === 'https://example.test/a%20b' &&
          rawurldecode($links->item(2)?->getAttribute('href') ?? '') ===
            'https://example.test/café',
        $kind . ' changed supported encoded-space/Unicode URL semantics.',
      );
      check(
        $urlControls->getElementsByTagName('img')->item(0)?->getAttribute('src') ===
          '/uploads/photo.webp' &&
          $urlControls->getElementsByTagName('code')->item(0)?->textContent ===
            '<img src="data:image/png;base64,example">',
        $kind . ' rejected an uploaded image or a literal inline-image code example.',
      );
      $rawContent =
        '<p style="text-align:center">Teks Melayu &amp; R&amp;D <strong>tebal</strong></p>' .
        '<a href="https://example.test/story?a=1&amp;b=2" rel="sponsored">HTTPS</a>' .
        '<a href="mailto:qa@example.test">Email</a><a href="tel:+60123456789">Phone</a>' .
        '<a href="#section">Anchor</a><a href="../story">Relative</a>' .
        '<img src="//cdn.example.test/photo.webp" alt="Photo" width="640">' .
        '<table><tbody><tr><td colspan="2">Cell</td></tr></tbody></table>' .
        '<pre><code>&lt;a href="javascript:example"&gt;code&lt;/a&gt; onerror=example</code></pre>' .
        '<iframe src="https://www.youtube.com/embed/qa" allowfullscreen></iframe>';
      eval($filter);
      foreach (
        [
          'Teks Melayu &amp; R&amp;D',
          'text-align:center',
          '<strong>tebal</strong>',
          'https://example.test/story?a=1&amp;b=2',
          'rel="sponsored"',
          'mailto:qa@example.test',
          'tel:+60123456789',
          'href="#section"',
          'href="../story"',
          '//cdn.example.test/photo.webp',
          'colspan="2"',
          'https://www.youtube.com/embed/qa',
          'allowfullscreen',
        ]
        as $expected
      ) {
        check(
          str_contains($rawContent, $expected),
          $kind . ' changed legitimate HTML: ' . $expected,
        );
      }
      $parsed = new DOMDocument('1.0', 'UTF-8');
      @$parsed->loadHTML($rawContent);
      check(
        $parsed->getElementsByTagName('code')->item(0)?->textContent ===
          '<a href="javascript:example">code</a> onerror=example',
        $kind . ' rewrote an escaped code example as active markup or removed its text.',
      );
    }
  }
  // Simulate an unavailable DOM extension without changing the installed PHP runtime.
  eval(
    'namespace MissingContentDom; use RuntimeException;
    function class_exists($name) { return false; } ' .
      declaration(
        $root . '/public/api/content_embed_helper.php',
        'function voncms_sanitize_content_attributes(',
      )
  );
  $sanitizeWithoutDom = Closure::fromCallable(
    'MissingContentDom\\voncms_sanitize_content_attributes',
  );
  try {
    $sanitizeWithoutDom('<p>Do not save unchecked HTML</p>');
    check(false, 'Missing DOM accepted HTML content.');
  } catch (RuntimeException $error) {
    check(str_contains($error->getMessage(), 'DOM extension'), 'Wrong missing-DOM failure.');
  }
  check(
    $sanitizeWithoutDom('Plain text') === 'Plain text',
    'Missing DOM changed plain text without HTML.',
  );
  $installerSource = file_get_contents($root . '/public/api/install.php');
  $domGuardNeedle = "if (!class_exists('DOMDocument') || !class_exists('DOMXPath'))";
  $domGuardAt = strpos($installerSource, $domGuardNeedle);
  check(
    $domGuardAt !== false &&
      $domGuardAt > strpos($installerSource, 'if (file_exists($configFile)') &&
      $domGuardAt < strpos($installerSource, '$input = json_decode(') &&
      $domGuardAt < strpos($installerSource, 'InstallBootstrap::ensureKey()') &&
      $domGuardAt < strpos($installerSource, 'new PDO('),
    'Installer must reject missing DOM after reinstall lockout but before input, key and database work.',
  );
  eval(
    'namespace InstallerDomFixture; use \\ResponseHelper;
    function class_exists($name) { return !in_array($name, $GLOBALS["missingInstallerDom"], true); }
    function run() { ' .
      declaration($root . '/public/api/install.php', $domGuardNeedle) .
      ' }'
  );
  $runInstallerDomGuard = Closure::fromCallable('InstallerDomFixture\\run');
  foreach ([['DOMDocument'], ['DOMXPath'], ['DOMDocument', 'DOMXPath'], []] as $missing) {
    $GLOBALS['missingInstallerDom'] = $missing;
    $installerError = null;
    try {
      $runInstallerDomGuard();
    } catch (Throwable $error) {
      $installerError = $error;
    }
    check(
      $missing === []
        ? $installerError === null
        : $installerError instanceof RuntimeException &&
          $installerError->getCode() === 400 &&
          str_contains($installerError->getMessage(), 'PHP DOM extension'),
      'Installer DOM prerequisite returned the wrong result for ' . implode(',', $missing),
    );
  }
  unset($GLOBALS['missingInstallerDom']);
  foreach (
    [
      'convert_supported_embeds',
      'strip_gutenberg_comments',
      'should_remap_internal_href',
      'voncms_wp_source_link',
      'remap_internal_links',
      'sanitize_imported_content_html',
      'normalize_imported_content',
    ]
    as $name
  ) {
    loadFunction('public/api/tools/wp_content_helper.php', $name);
  }
  foreach (['https://example.test', 'https://example.test/zangetsu'] as $domainUrl) {
    eval(declaration($root . '/public/rss.php', '$buildAbsoluteUrl = function') . ';');
    /** @var Closure(?string): string $sanitizeRssContent */
    $sanitizeRssContent = eval(
      declaration($root . '/public/rss.php', '$sanitizeRssContent = function') .
        '; return $sanitizeRssContent;'
    );
    foreach (
      [
        'javascript:alert(1)',
        'java&#x73;cript:alert(1)',
        'java&#115;cript:alert(1)',
        'java&#9;script:alert(1)',
        'java%09script:alert(1)',
        'vbscript:msgbox(1)',
        'data:text/html,&lt;script&gt;alert(1)&lt;/script&gt;',
        'https://user:password@example.test/private',
      ]
      as $url
    ) {
      $clean = $sanitizeRssContent(
        '<p><a href="' . $url . '">Link</a><img src="' . $url . '"></p>',
      );
      check(
        !str_contains($clean, 'href=') && !str_contains($clean, 'src='),
        'RSS unsafe URL survived: ' . $url,
      );
    }
    $safe = $sanitizeRssContent(
      '<p><a href="https://example.test/story?a=1&amp;b=2">Article</a>' .
        '<a href="mailto:qa@example.test">Email</a><a href="tel:+60123456789">Phone</a>' .
        '<a href="#section">Section</a><a href="another-story">Relative</a>' .
        '<img src="uploads/photo.webp" alt="Photo"><a href="//cdn.example.test/story">CDN</a></p>',
    );
    check(
      str_contains($safe, 'href="https://example.test/story?a=1&amp;b=2"') &&
        str_contains($safe, 'href="mailto:qa@example.test"') &&
        str_contains($safe, 'href="tel:+60123456789"') &&
        str_contains($safe, 'href="#section"') &&
        str_contains($safe, 'href="' . $domainUrl . '/another-story"') &&
        str_contains($safe, 'src="' . $domainUrl . '/uploads/photo.webp"') &&
        str_contains($safe, 'href="https://cdn.example.test/story"'),
      'RSS valid root/subfolder content changed.',
    );
    $clean = $sanitizeRssContent(
      '<p onclick="alert(1)">Keep</p><svg><a xlink:href="javascript:alert(1)">Bad</a></svg>' .
        '<math><mi href="javascript:alert(1)">Bad</mi></math>' .
        '<img src="/uploads/good.webp" srcset="data:text/html,bad 1x">' .
        '<iframe src="https://www.youtube.com/embed/qa"></iframe>',
    );
    check(
      !preg_match('/<(?:svg|math|iframe)\b|onclick=|srcset=|javascript:/i', $clean) &&
        str_contains($clean, 'Keep') &&
        str_contains($clean, 'https://www.youtube.com/embed/qa'),
      'RSS alternate active markup or embed conversion regressed.',
    );
    $chainPayload =
      '<p>Keep <a href="java&#x73;cript:alert(1)" onclick="alert(1)">Link</a>' .
      '<img src="https://example.test/photo.webp" alt="Keep image"></p>';
    foreach ([false, true] as $admin) {
      SessionManager::$admin = $admin;
      $rawContent = $chainPayload;
      eval($postFilter);
      $feed = $sanitizeRssContent($rawContent);
      check(
        !str_contains($feed, 'href=') &&
          !str_contains($feed, 'onclick=') &&
          str_contains($feed, 'Keep') &&
          str_contains($feed, 'https://example.test/photo.webp'),
        'Post preprocessing -> RSS chain lost the URL or content boundary.',
      );
    }
    $imported = normalize_imported_content($chainPayload, [], $domainUrl);
    $feed = $sanitizeRssContent($imported);
    check(
      !str_contains($feed, 'href=') &&
        !str_contains($feed, 'onclick=') &&
        str_contains($feed, 'https://example.test/photo.webp'),
      'WXR normalization -> RSS chain lost the URL or content boundary.',
    );
  }
  foreach (
    [
      '<script>alert(1)</script><style>body{display:none}</style><p>Keep</p>',
      '<p ONCLICK="alert(1)">Keep <a href="java&#x73;cript:alert(1)">link</a></p>',
      '<img src="data:text/html,bad" onerror="alert(1)" srcset="javascript:bad 1x">',
      '<svg><a xlink:href="javascript:bad">bad</a></svg><math><mi>bad</mi></math>',
      '<form action="https://evil.test"><input><button>Login</button></form>',
      '<iframe src="https://evil.test" srcdoc="bad"></iframe><p>Keep</p>',
      '<a href="java&#x26;#115;cript:bad">bad</a><img src="java&#9;script:bad">',
    ]
    as $payload
  ) {
    $clean = normalize_imported_content($payload, [], 'https://example.test/newsroom');
    check(
      !preg_match(
        '/<(?:script|style|svg|math|form|input|button|iframe)\b|\son[a-z]+=|(?:href|src|srcset|srcdoc)=/i',
        $clean,
      ),
      'WXR unsafe stored HTML survived.',
    );
  }
  foreach (['image/png', 'image/jpeg', 'image/svg+xml'] as $mime) {
    $placeholder = normalize_imported_content(
      '<p>Keep imported text</p><img src="data:' .
        $mime .
        ';base64,AAAA" alt="Inline placeholder"><p>Keep after image</p>',
      [],
      'https://example.test/newsroom',
    );
    check(
      str_contains($placeholder, 'Keep imported text') &&
        str_contains($placeholder, 'Keep after image') &&
        !str_contains($placeholder, 'src='),
      'Import discards unsupported inline source without losing the item.',
    );
  }
  $GLOBALS['voncms_wp_import_link_map'] = [
    'old.test:443/news/story' => 'https://example.test/newsroom/news/story',
  ];
  $rich = normalize_imported_content(
    '<!-- wp:paragraph --><p style="text-align:center">Teks <strong>tebal</strong> &amp; sah</p>' .
      '<figure><img src="uploads/photo.webp" alt="Photo" width="640"><figcaption>Caption</figcaption></figure>' .
      '<table><tr><td>Cell</td></tr></table><a href="https://old.test/news/story" rel="sponsored nofollow">Story</a>' .
      '<a href="#section">Anchor</a><a href="mailto:qa@example.test">Email</a><a href="tel:+60123456789">Phone</a>' .
      '<a href="another-story">Relative</a><img src="//cdn.example.test/photo.webp">' .
      '<iframe src="https://www.youtube.com/embed/qa" width="560" height="315" allowfullscreen></iframe>',
    ['https://old.test'],
    'https://example.test/newsroom',
  );
  unset($GLOBALS['voncms_wp_import_link_map']);
  foreach (
    [
      'text-align:center',
      '<strong>tebal</strong>',
      'Teks',
      'uploads/photo.webp',
      'alt="Photo"',
      '<figcaption>Caption</figcaption>',
      '<table>',
      'https://example.test/newsroom/news/story',
      'rel="sponsored nofollow"',
      'href="#section"',
      'mailto:qa@example.test',
      'tel:+60123456789',
      'href="another-story"',
      'https://cdn.example.test/photo.webp',
      'https://www.youtube.com/embed/qa',
      'allowfullscreen',
    ]
    as $expected
  ) {
    check(str_contains($rich, $expected), 'WXR legitimate content changed: ' . $expected);
  }
  check(!str_contains($rich, '<!-- wp:'), 'WXR Gutenberg comments returned.');
  foreach (
    [
      'https://player.vimeo.com/video/123',
      'https://www.tiktok.com/player/v1/123',
      'https://www.instagram.com/reel/qa/embed',
      'https://www.facebook.com/plugins/video.php?href=https%3A%2F%2Fwww.facebook.com%2Fwatch%2F',
    ]
    as $source
  ) {
    $clean = normalize_imported_content(
      '<iframe src="' . $source . '"></iframe>',
      [],
      'https://example.test',
    );
    check(
      str_contains($clean, '<iframe') && str_contains($clean, $source),
      'WXR supported provider removed: ' . $source,
    );
  }
  check(
    normalize_imported_content('', [], 'https://example.test') === '',
    'Empty WXR content changed.',
  );

  // Capture the real shared provider function at its cURL boundary, without networking.
  loadFunction('public/api/ai_provider_helper.php', 'voncms_ai_supported_models');
  loadFunction('public/api/ai_provider_helper.php', 'voncms_ai_normalize_model');
  foreach (voncms_ai_supported_models() as $model) {
    check(
      voncms_ai_normalize_model($model) === $model,
      'Configured Gemini model changed: ' . $model,
    );
  }
  check(voncms_ai_normalize_model('unknown') === 'gemini-3.6-flash', 'Gemini default changed.');
  check(
    in_array('gemini-3.8-flash', voncms_ai_supported_models(), true),
    'Current Gemini model missing.',
  );
  foreach (['gemini-helium', 'gemini-4-neon', 'gemini-4-carbon'] as $model) {
    check(voncms_ai_normalize_model($model) === $model, 'Gemini 4 model missing: ' . $model);
  }
  eval(
    'namespace GeminiHeaderProbe;
    function curl_init($url) { $GLOBALS["gemini_calls"][] = ["url" => $url]; return count($GLOBALS["gemini_calls"]) - 1; }
    function curl_setopt_array($ch, $options) { $GLOBALS["gemini_calls"][$ch]["options"] = $options; return true; }
    function curl_exec($ch) { return $GLOBALS["gemini_responses"][$ch]["body"]; }
    function curl_getinfo($ch, $option) {
      return match ($option) {
        CURLINFO_HTTP_CODE => $GLOBALS["gemini_responses"][$ch]["status"],
        CURLINFO_APPCONNECT_TIME => $GLOBALS["gemini_responses"][$ch]["ready"],
      };
    }
    function curl_errno($ch) { return $GLOBALS["gemini_responses"][$ch]["error"] ?? 0; }
    function error_log($message) { $GLOBALS["gemini_logs"][] = $message; return true; }
  ' .
      declaration(
        $root . '/public/api/ai_provider_helper.php',
        'function voncms_ai_generate_with_fallback(',
      )
  );
  $generateProbe = Closure::fromCallable('GeminiHeaderProbe\\voncms_ai_generate_with_fallback');
  $success = ['status' => 200, 'body' => '{"candidates":[]}'];
  foreach (
    [
      [
        400,
        ['status' => 'INVALID_ARGUMENT', 'details' => [['reason' => 'API_KEY_INVALID']]],
        'AI_AUTH_FAILED',
      ],
      [
        400,
        ['status' => 'INVALID_ARGUMENT', 'details' => [['reason' => 'INVALID_FIELD']]],
        'AI_PROVIDER_ERROR',
      ],
      [400, ['status' => 'INVALID_ARGUMENT', 'details' => 'API_KEY_INVALID'], 'AI_PROVIDER_ERROR'],
      [400, ['details' => [null, 'API_KEY_INVALID', ['reason' => []]]], 'AI_PROVIDER_ERROR'],
      [401, [], 'AI_AUTH_FAILED'],
      [403, [], 'AI_AUTH_FAILED'],
      [429, [], 'AI_QUOTA_EXCEEDED'],
      [500, ['status' => 'INTERNAL'], 'AI_PROVIDER_ERROR'],
      [503, ['status' => 'UNAVAILABLE'], 'AI_PROVIDER_BUSY'],
      [503, null, 'AI_PROVIDER_BUSY'],
      [503, '<html>Service Unavailable</html>', 'AI_PROVIDER_BUSY'],
      [504, ['status' => 'DEADLINE_EXCEEDED'], 'AI_TIMEOUT'],
      [200, '<html>Not JSON</html>', 'AI_INVALID_RESPONSE'],
      // cURL 28 is our own time limit, before or after the connection was ready. 7 is refused.
      [0, null, 'AI_TIMEOUT', 28, 0.2],
      [0, null, 'AI_NETWORK_ERROR', 28, 0.0],
      [0, null, 'AI_NETWORK_ERROR', 7],
    ]
    as $case
  ) {
    [$status, $error, $expected] = $case;
    $curlError = $case[3] ?? 0;
    $GLOBALS['gemini_logs'] = [];
    $GLOBALS['gemini_calls'] = [];
    $GLOBALS['gemini_responses'] = [
      [
        'status' => $status,
        'body' => match (true) {
          $curlError !== 0 => false,
          is_string($error) => $error,
          default => json_encode(['error' => $error]),
        },
        'error' => $curlError,
        'ready' => $case[4] ?? 0.0,
      ],
      $success,
    ];
    $result = $generateProbe('qa-fake-personal-key', 'gemini-3.8-flash', ['contents' => []], 12);
    check(
      !$result['ok'] && $result['error_code'] === $expected,
      'Gemini error classification: ' . $status . ' ' . $expected,
    );
    check(
      ($GLOBALS['gemini_calls'][0]['options'][CURLOPT_CONNECTTIMEOUT] ?? 0) === 10,
      'Gemini must report a dead connection after 10 seconds.',
    );
    $log = implode("\n", $GLOBALS['gemini_logs']);
    check(
      count($GLOBALS['gemini_logs']) === 1 &&
        str_contains($log, 'HTTP ' . $status) &&
        str_contains($log, 'cURL ' . $curlError) &&
        str_contains($log, 'gemini-3.8-flash') &&
        !str_contains($log, 'qa-fake-personal-key'),
      'Gemini failures must log their cause without the key: ' . $log,
    );
    check(
      count($GLOBALS['gemini_calls']) === 1 && !$result['fallback_used'],
      'Gemini errors must not silently retry another credential or model.',
    );
  }
  loadFunction('public/api/save_settings.php', 'voncms_normalize_promo_schedule');
  foreach (
    [
      ['UTC', '2099-12-31T09:00', '2099-12-31T09:00:00.000Z'],
      ['Asia/Kuala_Lumpur', '2099-12-31T09:00Z', '2099-12-31T09:00:00.000Z'],
      ['Asia/Kuala_Lumpur', '2099-12-31 09:00:00', '2099-12-31T01:00:00.000Z'],
      ['America/New_York', '2099-12-31T09:00', '2099-12-31T14:00:00.000Z'],
      ['Asia/Kuala_Lumpur', '2099-12-31T09:00:00Z', '2099-12-31T09:00:00.000Z'],
      ['UTC', '2099-12-31T09:00:00.123+08:00', '2099-12-31T01:00:00.123Z'],
    ]
    as [$zone, $raw, $expected]
  ) {
    $config = ['startsAt' => $raw, 'text' => 'Keep campaign content'];
    $normalized = voncms_normalize_promo_schedule($config, $zone);
    check(
      $normalized['startsAt'] === $expected && $normalized['text'] === $config['text'],
      'Announcement timezone or content changed.',
    );
    check($config['startsAt'] === $raw, 'Announcement normalization mutated its input.');
  }
  foreach (
    [
      '31/12/2099 09:00',
      '2099-02-31T09:00',
      '2099-12-31T25:00',
      '2099-12-31T09:00+24:00',
      '2099-12-31T09:00+08:60',
      'garbage',
      null,
      [],
      true,
    ]
    as $raw
  ) {
    check(
      rejected(fn() => voncms_normalize_promo_schedule(['startsAt' => $raw], 'UTC')),
      'Invalid announcement date accepted.',
    );
  }
  check(
    rejected(
      fn() => voncms_normalize_promo_schedule(
        ['startsAt' => '2026-03-08T02:30'],
        'America/New_York',
      ),
    ),
    'Nonexistent DST wall-clock time accepted.',
  );
  check(
    rejected(
      fn() => voncms_normalize_promo_schedule(
        ['startsAt' => '2099-12-31T10:00Z', 'endsAt' => '2099-12-31T09:00Z'],
        'UTC',
      ),
    ),
    'Inverted announcement window accepted.',
  );
  check(
    voncms_normalize_promo_schedule(['startsAt' => '', 'endsAt' => ''], 'UTC') === [
      'startsAt' => '',
      'endsAt' => '',
    ],
    'Optional announcement schedule must remain optional.',
  );
  foreach (
    [[$success], [['status' => 404, 'body' => '{"error":{"status":"NOT_FOUND"}}'], $success]]
    as $responses
  ) {
    $GLOBALS['gemini_calls'] = [];
    $GLOBALS['gemini_responses'] = $responses;
    $result = $generateProbe('qa-fake-key', 'gemini-3.8-flash', ['contents' => []], 12);
    check(
      $result['ok'] && $result['fallback_used'] === (count($responses) === 2),
      'Gemini success/fallback changed.',
    );
    foreach ($GLOBALS['gemini_calls'] as $call) {
      check(
        !str_contains($call['url'], '?') && !str_contains($call['url'], 'qa-fake-key'),
        'Gemini credential remains in URL.',
      );
      check(
        in_array('x-goog-api-key: qa-fake-key', $call['options'][CURLOPT_HTTPHEADER], true),
        'Gemini authentication header missing.',
      );
      check(
        $call['options'][CURLOPT_SSL_VERIFYPEER] === true &&
          $call['options'][CURLOPT_TIMEOUT] === 12 &&
          $call['options'][CURLOPT_POSTFIELDS] === '{"contents":[],"store":false}',
        'Gemini transport/payload contract changed.',
      );
    }
    if (count($responses) === 2) {
      check(
        str_contains($GLOBALS['gemini_calls'][1]['url'], 'gemini-flash-latest:generateContent'),
        'Gemini fallback model changed.',
      );
    }
  }
  $GLOBALS['gemini_calls'] = [];
  $GLOBALS['gemini_responses'] = [$success];
  $privacyPayload = ['contents' => [], 'store' => true];
  $generateProbe('qa-fake-key', 'gemini-3.6-flash', $privacyPayload, 12);
  check(
    json_decode($GLOBALS['gemini_calls'][0]['options'][CURLOPT_POSTFIELDS], true)['store'] ===
      false && $privacyPayload['store'] === true,
    'Gemini request-storage opt-out must override caller flags without mutating caller data.',
  );
  foreach (
    [
      ['status' => 0, 'body' => false, 'error' => 1],
      ['status' => 200, 'body' => 'invalid'],
      ['status' => 403, 'body' => '{"error":{"message":"qa-fake-key"}}'],
      ['status' => 429, 'body' => '{"error":{"status":"RESOURCE_EXHAUSTED"}}'],
    ]
    as $response
  ) {
    $GLOBALS['gemini_calls'] = [];
    $GLOBALS['gemini_responses'] = [$response];
    $result = $generateProbe('qa-fake-key', 'gemini-2.5-pro', [], 12);
    check(
      !$result['ok'] &&
        count($GLOBALS['gemini_calls']) === 1 &&
        !str_contains(json_encode($result), 'qa-fake-key'),
      'Gemini error/fallback leaked key or changed.',
    );
  }
  foreach (["qa\r\nInjected: value", "qa\0key", '', 'qa key'] as $key) {
    $GLOBALS['gemini_calls'] = [];
    $result = $generateProbe($key, 'gemini-2.5-pro', [], 12);
    check(
      !$result['ok'] && $GLOBALS['gemini_calls'] === [],
      'Gemini header injection reached transport.',
    );
  }
  foreach (
    [
      'import_remote_ip_is_public',
      'import_remote_resolve_public_ips',
      'import_remote_host_resolves_publicly',
      'normalize_import_remote_fetch_url',
      'validate_import_remote_fetch_url',
    ]
    as $name
  ) {
    loadFunction('public/api/tools/wp_image_helper.php', $name);
  }
  function debug_log($message): void {}
  foreach (
    [
      '127.0.0.1',
      '10.0.0.1',
      '169.254.169.254',
      '100.100.100.200',
      '100.64.0.1',
      '192.0.0.192',
      '198.18.0.1',
      '192.0.2.1',
      '198.51.100.1',
      '203.0.113.1',
      '0.0.0.0',
      '255.255.255.255',
      '224.0.0.1',
      '::1',
      'fc00::1',
      'fe80::1',
      'ff02::1',
      '2001:db8::1',
      '3fff::1',
      '::ffff:127.0.0.1',
      '::ffff:7f00:1',
      '::ffff:100.100.100.200',
      '::ffff:6464:64c8',
      '::127.0.0.1',
      '64:ff9b::a9fe:a9fe',
      '64:ff9b::6464:64c8',
      '64:ff9b:1::808:808',
      '2002:7f00:1::1',
      '2001:0:4136:e378:8000:63bf:3fff:fdd2',
      'not-an-ip',
    ]
    as $ip
  ) {
    check(!import_remote_ip_is_public($ip), 'Import accepted a special/non-global IP: ' . $ip);
  }
  foreach (
    [
      '8.8.8.8',
      '1.1.1.1',
      '2606:4700:4700::1111',
      '2001:4860:4860::8888',
      '::ffff:8.8.8.8',
      '::ffff:808:808',
      '64:ff9b::808:808',
    ]
    as $ip
  ) {
    check(import_remote_ip_is_public($ip), 'Import rejected an ordinary public address: ' . $ip);
  }
  check(
    validate_import_remote_fetch_url('http://100.100.100.200/wp-content/uploads/qa.jpg') === '' &&
      validate_import_remote_fetch_url('http://[::ffff:7f00:1]/wp-content/uploads/qa.jpg') === '' &&
      validate_import_remote_fetch_url('https://8.8.8.8/wp-content/uploads/qa.jpg') !== '',
    'Import URL gate failed to use the corrected IP boundary.',
  );
  // Execute the real redirect loop with a non-network transport at the final sink.
  eval('namespace ImportRedirectProbe;
    function fetch_import_image_hop_with_curl($url, $path): array {
      $GLOBALS["import_hops"][] = $url;
      return count($GLOBALS["import_hops"]) === 1
        ? ["redirect" => true, "location" => $GLOBALS["import_location"], "http_code" => 302]
        : ["success" => true, "http_code" => 200];
    }');
  foreach (
    [
      'import_remote_ip_is_public',
      'import_remote_resolve_public_ips',
      'import_remote_host_resolves_publicly',
      'normalize_import_remote_fetch_url',
      'validate_import_remote_fetch_url',
      'resolve_import_remote_redirect_url',
      'fetch_import_image_url_with_redirect_validation',
    ]
    as $name
  ) {
    eval(
      'namespace ImportRedirectProbe;' .
        declaration($root . '/public/api/tools/wp_image_helper.php', 'function ' . $name . '(')
    );
  }
  $redirectProbe = Closure::fromCallable(
    'ImportRedirectProbe\\fetch_import_image_url_with_redirect_validation',
  );
  foreach (
    [
      'http://100.100.100.200/qa.jpg',
      'http://[::ffff:7f00:1]/qa.jpg',
      'http://[64:ff9b::a9fe:a9fe]/qa.jpg',
    ]
    as $location
  ) {
    $GLOBALS['import_location'] = $location;
    $GLOBALS['import_hops'] = [];
    check(
      !$redirectProbe('https://8.8.8.8/wp-content/uploads/qa.jpg', $temp . '/redirect-probe.bin') &&
        count($GLOBALS['import_hops']) === 1,
      'Public redirect reached a rejected internal destination.',
    );
  }
  foreach (['https://1.1.1.1/photo.jpg', '/uploads/photo.jpg'] as $location) {
    $GLOBALS['import_location'] = $location;
    $GLOBALS['import_hops'] = [];
    check(
      $redirectProbe('https://8.8.8.8/wp-content/uploads/qa.jpg', $temp . '/redirect-probe.bin') &&
        count($GLOBALS['import_hops']) === 2,
      'Safe public/relative media redirect no longer works.',
    );
  }
  foreach (
    [
      'stripLeadingSqlComments',
      'maskImportSqlQuotes',
      'getAllowedImportStatementType',
      'requireCompatibleImportSqlMode',
      'isSqlQuoteEscaped',
      'iterateSqlStatementsFromFile',
      'getImportCreateDefinitions',
      'decodeImportIdentifier',
      'getImportGeneratedColumns',
      'requireImportWritableColumns',
    ]
    as $name
  ) {
    loadFunction('public/api/import_db.php', $name);
  }
  foreach (
    [
      "INSERT INTO posts (title) VALUES ('normal') /*!50000 ; UPDATE users SET role='Root' */",
      "INSERT INTO posts (title) VALUES ('normal') /*M!100000 UPDATE users SET role='Root' */",
      "/*+ hint */ INSERT INTO posts (title) VALUES ('normal')",
      "INSERT INTO posts (title) VALUES ('unterminated)",
      "INSERT INTO posts (title) VALUES (1); UPDATE users SET role='Root'",
    ]
    as $sql
  ) {
    check(
      rejected(fn() => getAllowedImportStatementType($sql)),
      'SQL comment/quote bypass accepted.',
    );
  }
  foreach (
    [
      'CREATE TABLE x (n INT) SELECT id FROM users',
      'CREATE TABLE x (n INT) AS SELECT id FROM users',
      "CREATE TABLE x (n INT) ENGINE=FEDERATED CONNECTION='mysql://remote/table'",
      'CREATE TABLE x (n INT) ENGINE FEDERATED',
      'CREATE TABLE x (n INT) ENGINE=InnoDB ENGINE=FEDERATED',
      "CREATE TABLE x (n INT) ENGINE=CONNECT FILE_NAME='/private/file'",
      'CREATE TABLE x (n INT) ENGINE=MRG_MyISAM UNION=(other.items)',
      'CREATE TABLE x (n INT, FOREIGN KEY(n) REFERENCES `other`.`items`(id))',
      'INSERT INTO posts (title) VALUES ((SELECT password FROM users LIMIT 1))',
      "INSERT INTO posts (title) VALUES (LOAD_FILE('/etc/passwd'))",
      "INSERT INTO posts (title) VALUES ('ok') ON DUPLICATE KEY UPDATE title='changed'",
    ]
    as $sql
  ) {
    check(getAllowedImportStatementType($sql) === '', 'SQL expression bypass accepted.');
  }
  foreach (
    [
      "INSERT INTO posts (title) VALUES ('/*! this is article content */')",
      "INSERT INTO posts (title) VALUES ('it\\'s safe; -- content'), ('doubled ''quotes''')",
      "INSERT /* harmless */ INTO posts (title) VALUES ('ok')",
      "-- VonCMS backup\nINSERT INTO posts (title) VALUES ('multiline\ntext'), (NULL)",
      "CREATE TABLE x (n INT, title VARCHAR(255) DEFAULT 'SELECT') ENGINE=InnoDB",
      'CREATE TABLE x (engine INT, n INT) ENGINE=InnoDB',
      "CREATE TABLE x (n INT, title VARCHAR(255) COMMENT 'CONNECTION UNION FILE_NAME', FOREIGN KEY(n) REFERENCES local_items(id)) ENGINE=InnoDB",
      'CREATE TABLE ' . chr(96) . 'select' . chr(96) . ' (n INT)',
      'SET FOREIGN_KEY_CHECKS=0',
      'DROP TABLE IF EXISTS posts',
    ]
    as $sql
  ) {
    check(getAllowedImportStatementType($sql) !== '', 'Trusted backup rejected: ' . $sql);
  }
  $generated = getImportGeneratedColumns([
    "CREATE TABLE `posts` (`id` INT, `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP, `text` VARCHAR(100) DEFAULT 'GENERATED ALWAYS AS (1)', `cast_value` INT DEFAULT (CAST('1' AS SIGNED)), `virtual_value` INT GENERATED ALWAYS AS (id + 1) VIRTUAL, `stored_value` INT AS (0) STORED)",
  ]);
  check(
    $generated === ['posts' => ['virtual_value', 'stored_value']],
    'Generated column preflight confused defaults or stored timestamps',
  );
  foreach (['virtual_value', 'stored_value'] as $column) {
    check(
      rejected(
        fn() => requireImportWritableColumns(
          'INSERT INTO `POSTS` (`id`, `' . $column . '`) VALUES (1,0)',
          $generated,
        ),
      ),
      'Legacy generated value was accepted',
    );
  }
  requireImportWritableColumns(
    "INSERT INTO posts (id, created_at, text) VALUES (1,'2001-01-01','ordinary')",
    $generated,
  );
  check(true, 'Ordinary native INSERT accepted');
  foreach (
    [
      ["VALUES ('first','second'),(7,'third')", 'VALUES (0,0),(7,0)'],
      ['SELECT `a``b`, "one""two", \'it\'\'s\' + 9', 'SELECT quoted_identifier, 0, 0 + 9'],
      [
        "SELECT 'a\\'b', \"x\\\"y\", `z` FROM posts WHERE id=7",
        'SELECT 0, 0, quoted_identifier FROM posts WHERE id=7',
      ],
      ["VALUES ('你好 😀', NULL, 'x')", 'VALUES (0, NULL, 0)'],
    ]
    as [$sql, $expected]
  ) {
    check(maskImportSqlQuotes($sql) === $expected, 'SQL quote cursor skipped following syntax.');
  }
  foreach (["'unfinished", '"unfinished', '`unfinished', "'unfinished\\"] as $sql) {
    check(rejected(fn() => maskImportSqlQuotes($sql)), 'Unterminated SQL quote was accepted.');
  }
  foreach (
    [
      str_repeat('a', 10000),
      str_repeat('b', 100000),
      str_repeat("quoted \\'word\\' and ''double''; -- body\n", 5000),
      str_repeat('c', 1048576),
    ]
    as $body
  ) {
    $sql = "INSERT INTO `posts` (`content`) VALUES ('" . $body . "')";
    check(
      getAllowedImportStatementType($sql) === 'insert',
      'Long trusted article backup rejected.',
    );
    check(
      maskImportSqlQuotes($sql) === 'INSERT INTO quoted_identifier (quoted_identifier) VALUES (0)',
      'Long SQL literal masking changed.',
    );
    file_put_contents($temp . '/long-backup.sql', $sql . ';');
    $longStatements = iterator_to_array(iterateSqlStatementsFromFile($temp . '/long-backup.sql'));
    check(
      count($longStatements) === 1 &&
        getAllowedImportStatementType($longStatements[0]) === 'insert',
      'Long backup streaming/sanitizer chain failed.',
    );
    check(
      getAllowedImportStatementType(
        "INSERT INTO posts (content, title) VALUES ('" . $body . "', (SELECT 1))",
      ) === '',
      'Long literal hid an SQL expression.',
    );
    check(
      getAllowedImportStatementType(
        "CREATE TABLE x (padding TEXT DEFAULT '" . $body . "') SELECT password FROM users",
      ) === '',
      'Long literal hid a query-backed CREATE TABLE.',
    );
  }
  file_put_contents(
    $temp . '/backup.sql',
    "-- backup\nINSERT INTO posts (title) VALUES ('a;b /* text */');\nSET FOREIGN_KEY_CHECKS=1;\n",
  );
  $statements = iterator_to_array(iterateSqlStatementsFromFile($temp . '/backup.sql'));
  check(
    count($statements) === 2 && getAllowedImportStatementType($statements[0]) === 'insert',
    'Backup splitter regression.',
  );
  check(
    !str_contains(
      stripLeadingSqlComments("INSERT /* comment */ INTO posts (title) VALUES ('ok')"),
      'comment',
    ),
    'Comments survive execution normalization.',
  );

  class ImportModeStatement extends PDOStatement
  {
    public function __construct(private mixed $mode) {}
    public function fetchColumn(int $column = 0): mixed
    {
      return $this->mode;
    }
  }
  class ImportModeProbe extends PDO
  {
    public array $queries = [];
    public function __construct(private mixed $mode) {}
    public function query(
      string $query,
      ?int $fetchMode = null,
      mixed ...$fetchModeArgs,
    ): PDOStatement|false {
      $this->queries[] = $query;
      if ($this->mode === null) {
        throw new PDOException('QA mode lookup failure');
      }
      return new ImportModeStatement($this->mode);
    }
  }
  foreach (['', 'STRICT_TRANS_TABLES,ONLY_FULL_GROUP_BY', 'ANSI_QUOTES_EXTRA'] as $mode) {
    $modeProbe = new ImportModeProbe($mode);
    requireCompatibleImportSqlMode($modeProbe);
    check(
      $modeProbe->queries === ['SELECT @@SESSION.sql_mode'],
      'Compatible restore mode changed connection state.',
    );
  }
  foreach (
    ['NO_BACKSLASH_ESCAPES', 'ANSI_QUOTES', 'strict_trans_tables, ansi_quotes ', false, null]
    as $mode
  ) {
    $modeProbe = new ImportModeProbe($mode);
    $status = 0;
    try {
      requireCompatibleImportSqlMode($modeProbe);
    } catch (RuntimeException $error) {
      $status = $error->getCode();
    }
    check(
      $status === (is_string($mode) ? 409 : 503) &&
        $modeProbe->queries === ['SELECT @@SESSION.sql_mode'],
      'Incompatible/unreadable restore mode did not fail closed before writes.',
    );
  }
  $importSource = file_get_contents($root . '/public/api/import_db.php');
  check(
    str_contains($importSource, "requireCompatibleImportSqlMode(\$pdo);\n\ntry {") ||
      str_contains($importSource, "requireCompatibleImportSqlMode(\$pdo);\r\n\r\ntry {"),
    'Restore mode rejection entered import cleanup instead of stopping before it.',
  );

  loadFunction('public/api/db_query.php', 'normalizeAdminReadQuery');
  loadFunction('public/api/db_query.php', 'beginAdminReadTransaction');
  foreach (
    [
      'EXPLAIN ANALYZE DELETE FROM posts',
      'EXPLAIN FORMAT=TREE ANALYZE UPDATE posts SET views=0',
      'SELECT 1; DELETE FROM posts',
      'SELECT LOAD_FILE("/etc/passwd")',
    ]
    as $sql
  ) {
    check(rejected(fn() => normalizeAdminReadQuery($sql)), 'Read-only SQL trigger accepted.');
  }
  foreach (
    ['SELECT 1', 'SHOW TABLES', 'DESCRIBE posts', 'EXPLAIN FORMAT=JSON SELECT * FROM posts']
    as $sql
  ) {
    check(normalizeAdminReadQuery($sql) === $sql, 'Read-only control rejected.');
  }
  class ReadOnlyProbe extends PDO
  {
    public array $queries = [];
    public function __construct() {}
    public function inTransaction(): bool
    {
      return false;
    }
    public function getAttribute(int $attribute): mixed
    {
      return 'mysql';
    }
    public function exec(string $statement): int|false
    {
      $this->queries[] = $statement;
      return 0;
    }
  }
  $probe = new ReadOnlyProbe();
  beginAdminReadTransaction($probe);
  check($probe->queries === ['START TRANSACTION READ ONLY'], 'DB read-only guard not enforced.');

  eval(declaration($root . '/public/core/RateLimiter.php', 'class RateLimiter'));
  $property = new ReflectionProperty(RateLimiter::class, 'storageDir');
  $property->setValue(null, $temp . '/');
  check(RateLimiter::getStorageHealth()['healthy'], 'Fixture limiter storage is not writable.');
  for ($i = 0; $i < 4; $i++) {
    check(
      RateLimiter::consumeAttempt('comment:ip:198.51.100.73'),
      'Comment fixture preseed failed.',
    );
  }
  $workers = [];
  try {
    for ($i = 0; $i < 4; $i++) {
      $pipes = [];
      $worker = proc_open(
        [PHP_BINARY, __FILE__, '--comment-quota-worker', $temp, (string) $i],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
      );
      check(is_resource($worker), 'Unable to start comment quota worker.');
      fclose($pipes[0]);
      $workers[] = [$worker, $pipes];
    }
    $deadline = microtime(true) + 10;
    do {
      clearstatcache();
      $ready = count(glob($temp . '/comment-*.ready') ?: []);
      if (microtime(true) > $deadline) {
        throw new RuntimeException('Comment quota workers did not reach the barrier.');
      }
      if ($ready < 4) {
        usleep(10000);
      }
    } while ($ready < 4);
    file_put_contents($temp . '/comments.go', 'go');
    $continued = 0;
    $rejectedWorkers = 0;
    foreach ($workers as [$worker, $pipes]) {
      $output = json_decode(stream_get_contents($pipes[1]), true);
      $errors = stream_get_contents($pipes[2]);
      check($errors === '', 'Comment quota worker failed: ' . $errors);
      $continued += (int) !empty($output['continued']);
      $rejectedWorkers += (int) isset($output['error']);
    }
    check(
      $continued === 1 && $rejectedWorkers === 3,
      'Concurrent comment requests exceeded quota.',
    );
  } finally {
    file_put_contents($temp . '/comments.go', 'go');
    foreach ($workers as [$worker, $pipes]) {
      foreach ([1, 2] as $pipe) {
        fclose($pipes[$pipe]);
      }
      if (proc_get_status($worker)['running']) {
        proc_terminate($worker);
      }
      proc_close($worker);
    }
  }
  $one = RateLimiter::normalizeLoginAddress('2001:db8:1234:5::1');
  check(
    RateLimiter::normalizeLoginAddress('::ffff:192.0.2.1') === '192.0.2.1',
    'Mapped IPv4 addresses are incorrectly grouped as one IPv6 subnet.',
  );
  check(
    $one === RateLimiter::normalizeLoginAddress('2001:0db8:1234:0005::abcd'),
    'IPv6 /64 aliases bypass login quota.',
  );
  check(
    $one !== RateLimiter::normalizeLoginAddress('2001:db8:1234:6::1'),
    'Independent IPv6 subnets combined.',
  );
  $registrationLedger = $temp . '/' . md5('registration-ledger:v1') . '.json';
  $placement = new ReflectionMethod(RateLimiter::class, 'submissionShardIdentity');
  $firstIdentity = 'contact:' . RateLimiter::normalizeLoginAddress('2001:db8:abcd:1::1');
  $firstPlacement = $placement->invoke(null, $firstIdentity);
  $firstShard = hash('sha256', $firstPlacement)[0];
  check(
    $firstPlacement ===
      $placement->invoke(
        null,
        'contact:' . RateLimiter::normalizeLoginAddress('2001:db8:abcd:ffff::1'),
      ),
    'One IPv6 /48 can select multiple submission shards',
  );
  $fullSubmission = [];
  for ($i = 0; $i < 4096; $i++) {
    $fullSubmission[hash('sha256', 'synthetic-capacity:' . $i)] = [
      'attempts' => 1,
      'window_started_at' => time(),
      'window_seconds' => 900,
    ];
  }
  $submissionLedger = $temp . '/' . md5('submission-contact-ledger:v2:' . $firstShard) . '.json';
  file_put_contents($submissionLedger, json_encode($fullSubmission));
  check(
    !RateLimiter::consumeAttempt('contact:2001:db8:abcd:1::1'),
    'Saturated submission shard exceeded its bound',
  );
  for ($i = 1; $i < 256; $i++) {
    $other = 'contact:2001:db8:' . dechex($i) . ':1::1';
    $normalized =
      'contact:' . RateLimiter::normalizeLoginAddress(substr($other, strlen('contact:')));
    if (hash('sha256', $placement->invoke(null, $normalized))[0] !== $firstShard) {
      break;
    }
  }
  check(
    RateLimiter::consumeAttempt($other),
    'One saturated /48 blocked all other submission shards',
  );
  check(
    RateLimiter::consumeAttempt('newsletter:2001:db8:abcd:1::1'),
    'Contact saturation affected newsletter',
  );
  check(
    RateLimiter::consumeAttempt('comment:user:785'),
    'Guest submission capacity affected authenticated comments',
  );
  $legacyIdentity = 'comment:user:786';
  $legacyCommentFile = $temp . '/' . md5('submission-comment-ledger:v1') . '.json';
  file_put_contents(
    $legacyCommentFile,
    json_encode([
      hash('sha256', $legacyIdentity) => [
        'attempts' => 5,
        'window_started_at' => time(),
        'window_seconds' => 900,
      ],
    ]),
  );
  check(
    !RateLimiter::consumeAttempt($legacyIdentity),
    'Submission upgrade reset an active legacy member quota',
  );
  unlink($legacyCommentFile);
  foreach ($fullSubmission as &$bucket) {
    $bucket['window_started_at'] = time() - 901;
  }
  unset($bucket);
  file_put_contents($submissionLedger, json_encode($fullSubmission));
  check(
    RateLimiter::consumeAttempt('contact:2001:db8:abcd:1::1'),
    'Expired submission capacity was not reclaimed',
  );
  $registrationFilesBefore = glob($temp . '/*.json') ?: [];
  for ($i = 1; $i <= 32; $i++) {
    $identifier =
      'registration:ip:' . RateLimiter::normalizeLoginAddress('2001:db8:1234:5::' . dechex($i));
    check(
      RateLimiter::consumeFixedWindow($identifier, 5, 900, 'registration') === $i <= 5,
      'IPv6 address rotation bypasses registration quota or blocks an admitted attempt.',
    );
  }
  for ($i = 1; $i <= 64; $i++) {
    $identifier =
      'registration:ip:' .
      RateLimiter::normalizeLoginAddress('2001:db8:abcd:' . dechex($i) . '::1');
    check(
      RateLimiter::consumeFixedWindow($identifier, 5, 900, 'registration'),
      'Independent registration network blocked.',
    );
  }
  check(
    count(glob($temp . '/*.json') ?: []) === count($registrationFilesBefore) + 1,
    'Registration allocates a persistent file per address instead of one bounded ledger.',
  );
  $registrationId = 'registration:ip:' . RateLimiter::normalizeLoginAddress('192.0.2.91');
  for ($i = 0; $i < 5; $i++) {
    check(
      RateLimiter::consumeFixedWindow($registrationId, 5, 900, 'registration'),
      'IPv4 registration allowance changed.',
    );
  }
  check(
    !RateLimiter::consumeFixedWindow(
      'registration:ip:' . RateLimiter::normalizeLoginAddress('::ffff:192.0.2.91'),
      5,
      900,
      'registration',
    ),
    'IPv4-mapped alias bypasses registration quota.',
  );
  $registrationBuckets = json_decode(file_get_contents($registrationLedger), true);
  foreach ($registrationBuckets as &$bucket) {
    $bucket['window_started_at'] = time() - 901;
  }
  unset($bucket);
  file_put_contents($registrationLedger, json_encode($registrationBuckets));
  check(
    RateLimiter::consumeFixedWindow($registrationId, 5, 900, 'registration'),
    'Registration window does not expire.',
  );
  check(
    count(json_decode(file_get_contents($registrationLedger), true)) === 1,
    'Expired registration keys are not pruned.',
  );
  $fullRegistration = [];
  for ($i = 0; $i < 4096; $i++) {
    $fullRegistration[hash('sha256', 'capacity:' . $i)] = [
      'attempts' => 1,
      'window_started_at' => time(),
      'window_seconds' => 900,
    ];
  }
  file_put_contents($registrationLedger, json_encode($fullRegistration));
  check(
    !RateLimiter::consumeFixedWindow('new-network', 5, 900, 'registration'),
    'Full registration ledger admits new keys.',
  );
  check(
    RateLimiter::consumeFixedWindow('capacity:0', 5, 900, 'registration'),
    'Full registration ledger blocks remaining allowance.',
  );
  check(
    count(json_decode(file_get_contents($registrationLedger), true)) === 4096,
    'Capacity handling evicts live registration quotas.',
  );
  foreach (['broken', str_repeat('x', 1048577)] as $invalidLedger) {
    file_put_contents($registrationLedger, $invalidLedger);
    check(
      !RateLimiter::consumeFixedWindow($registrationId, 5, 900, 'registration'),
      'Invalid registration storage fails open.',
    );
  }
  unlink($registrationLedger);
  mkdir($registrationLedger);
  check(
    !RateLimiter::consumeFixedWindow($registrationId, 5, 900, 'registration'),
    'Unavailable registration storage fails open.',
  );
  rmdir($registrationLedger);
  check(
    RateLimiter::consumeFixedWindow('registration-isolation-control', 5, 900),
    'Registration storage failure affects recovery.',
  );
  for ($i = 0; $i < 5; $i++) {
    check(RateLimiter::consumeAttempt('login:ip:control'), 'Ordinary IP attempt rejected early.');
  }
  check(!RateLimiter::consumeAttempt('login:ip:control'), 'Shared IP quota lost.');
  for ($i = 0; $i < 12; $i++) {
    check(
      RateLimiter::consumeAttempt('login:ip:shared-network'),
      'Legitimate shared-network login blocked.',
    );
    RateLimiter::refundSuccessfulAttempt('login:ip:shared-network');
  }
  for ($i = 0; $i < 4; $i++) {
    check(RateLimiter::consumeAttempt('login:ip:failures'), 'Failed attempts blocked early.');
  }
  check(RateLimiter::consumeAttempt('login:ip:failures'), 'Owned account control blocked early.');
  RateLimiter::refundSuccessfulAttempt('login:ip:failures');
  check(
    RateLimiter::consumeAttempt('login:ip:failures') &&
      !RateLimiter::consumeAttempt('login:ip:failures'),
    'Owned-account success erased earlier failures.',
  );
  // A completed email reset opens one try on a locked address; it never clears the budget.
  $recovered = 'login:ip:recovered-owner';
  $recoveredFile = $temp . '/' . md5($recovered) . '.json';
  RateLimiter::allowAttemptAfterRecovery($recovered);
  check(!is_file($recoveredFile), 'Recovery created login state for an unlocked address.');
  check(RateLimiter::retryAfterSeconds($recovered) === 0, 'Unused address reports a wait.');
  for ($i = 0; $i < 4; $i++) {
    RateLimiter::consumeAttempt($recovered);
  }
  RateLimiter::allowAttemptAfterRecovery($recovered);
  check(
    json_decode(file_get_contents($recoveredFile), true)['attempts'] === 4 &&
      RateLimiter::retryAfterSeconds($recovered) === 0,
    'Recovery changed the attempts of an address that is not locked.',
  );
  RateLimiter::consumeAttempt($recovered);
  $wait = RateLimiter::retryAfterSeconds($recovered);
  check($wait > 895 && $wait <= 900, 'First lock does not report its real wait: ' . $wait);
  for ($grant = 1; $grant <= 3; $grant++) {
    RateLimiter::allowAttemptAfterRecovery($recovered);
    check(
      RateLimiter::consumeAttempt($recovered) && !RateLimiter::consumeAttempt($recovered),
      'Recovery must open exactly one try: ' . $grant,
    );
    $wait = RateLimiter::retryAfterSeconds($recovered);
    check($wait > 895 && $wait <= 900, 'A wrong try after recovery must restore the same lock.');
  }
  RateLimiter::allowAttemptAfterRecovery($recovered);
  check(!RateLimiter::consumeAttempt($recovered), 'Repeated recovery bypasses the login lock.');
  // Day-long grants must not use up the space that reset-link requests need.
  $heldGrants = static fn(string $ledger): int => count(
    array_intersect_key(
      json_decode((string) @file_get_contents($temp . '/' . md5($ledger) . '.json'), true) ?? [],
      [hash('sha256', 'login-recovery:' . $recovered) => true],
    ),
  );
  check($heldGrants('fixed-window-ledger:v1') === 0, 'Sign-in grants fill the reset-link ledger.');
  check($heldGrants('login-recovery-ledger:v1') === 1, 'Sign-in grants are not counted.');
  $signedIn = 'login:ip:recovered-sign-in';
  for ($i = 0; $i < 5; $i++) {
    RateLimiter::consumeAttempt($signedIn);
  }
  $signedInFile = $temp . '/' . md5($signedIn) . '.json';
  $originalEnd = json_decode(file_get_contents($signedInFile), true)['lockout_until'];
  RateLimiter::allowAttemptAfterRecovery($signedIn);
  RateLimiter::consumeAttempt($signedIn);
  RateLimiter::refundSuccessfulAttempt($signedIn);
  $signedInState = json_decode(file_get_contents($signedInFile), true);
  check(
    $signedInState === [
      'attempts' => 4,
      'lockout_until' => 0,
      'penalty_level' => 0,
      'recovered_until' => $originalEnd,
    ],
    'Sign-in after recovery erased the earlier failures or kept the lifted lock.',
  );
  // Once the lifted lock would have ended anyway, the address has its normal five tries again.
  $signedInState['recovered_until'] = time() - 1;
  file_put_contents($signedInFile, json_encode($signedInState));
  for ($i = 0; $i < 4; $i++) {
    RateLimiter::consumeAttempt($signedIn);
  }
  check(
    RateLimiter::retryAfterSeconds($signedIn) === 0 && RateLimiter::consumeAttempt($signedIn),
    'A typo long after a recovery locks the address.',
  );
  check(!RateLimiter::consumeAttempt($signedIn), 'An expired recovery removed the login limit.');
  $wait = RateLimiter::retryAfterSeconds($signedIn);
  check($wait > 3595 && $wait <= 3600, 'Recovery stops the lock from growing: ' . $wait);
  require_once $root . '/public/api/security/SecurityLogger.php';
  $eventIdentifier = 'login:ip:security-events';
  $eventFile = $temp . '/' . md5($eventIdentifier) . '.json';
  $pdo = new class ($eventFile) extends PDO {
    public bool $limiterLockReleased = false;
    public function __construct(private string $eventFile)
    {
      parent::__construct('sqlite::memory:');
      $this->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    }
    public function prepare(string $query, array $options = []): PDOStatement|false
    {
      $handle = fopen($this->eventFile, 'r+');
      $this->limiterLockReleased = flock($handle, LOCK_EX | LOCK_NB);
      if ($this->limiterLockReleased) {
        flock($handle, LOCK_UN);
      }
      fclose($handle);
      return parent::prepare($query, $options);
    }
  };
  $eventSchema =
    'CREATE TABLE security_logs (event_type TEXT, ip_address TEXT, user_agent TEXT, endpoint TEXT, severity TEXT, details TEXT, blocked INTEGER)';
  $pdo->exec($eventSchema);
  $_SERVER['REMOTE_ADDR'] = '192.0.2.9';
  $_SERVER['REQUEST_URI'] = '/api/login.php?private=not-for-logs';
  for ($i = 0; $i < 5; $i++) {
    check(RateLimiter::consumeAttempt($eventIdentifier), 'Logging changed admitted login quota.');
  }
  check(
    (int) $pdo->query('SELECT COUNT(*) FROM security_logs')->fetchColumn() === 0,
    'A lone attempt was classified as a repeated-login pattern.',
  );
  check(!RateLimiter::consumeAttempt($eventIdentifier), 'Logged login denial was admitted.');
  $event = $pdo->query('SELECT * FROM security_logs')->fetch(PDO::FETCH_ASSOC);
  check(
    $event['event_type'] === 'login_rate_limited' && (int) $event['blocked'] === 1,
    'Login denial is missing from security events.',
  );
  check($pdo->limiterLockReleased, 'Logging holds the authentication file lock.');
  check(
    json_decode($event['details'], true)['attempt_limit'] === 5 &&
      $event['endpoint'] === '/api/login.php',
    'Pattern evidence or query secrecy changed.',
  );
  $lockedState = json_decode(file_get_contents($eventFile), true);
  for ($i = 0; $i < 20; $i++) {
    check(
      !RateLimiter::consumeAttempt($eventIdentifier),
      'Duplicate observation weakened lockout.',
    );
  }
  check(
    (int) $pdo->query('SELECT COUNT(*) FROM security_logs')->fetchColumn() === 1,
    'Repeated denied requests flooded the event log.',
  );
  check(
    json_decode(file_get_contents($eventFile), true) === $lockedState,
    'Observation extended lockout or changed quota state.',
  );
  $lockedState['lockout_until'] = time() - 1;
  file_put_contents($eventFile, json_encode($lockedState));
  $securityLedger = $temp . '/' . md5('security-event-ledger:v1') . '.json';
  $eventBuckets = json_decode(file_get_contents($securityLedger), true);
  foreach ($eventBuckets as &$eventBucket) {
    $eventBucket['window_started_at'] = time() - 901;
  }
  unset($eventBucket);
  file_put_contents($securityLedger, json_encode($eventBuckets));
  for ($i = 0; $i < 5; $i++) {
    check(RateLimiter::consumeAttempt($eventIdentifier), 'Observation changed expiry admission.');
  }
  check(!RateLimiter::consumeAttempt($eventIdentifier), 'Next lockout failed.');
  check(
    (int) $pdo->query('SELECT COUNT(*) FROM security_logs')->fetchColumn() === 2,
    'An expired sampling window lost its next event.',
  );

  // Simultaneous denials share one independent sampling reservation.
  $pdo = new PDO('sqlite:' . $temp . '/security-events.sqlite');
  $pdo->exec($eventSchema);
  for ($i = 0; $i < 5; $i++) {
    check(RateLimiter::consumeAttempt('login:ip:security-race'), 'Race setup quota changed.');
  }
  $eventWorkers = [];
  for ($i = 0; $i < 2; $i++) {
    $worker = proc_open(
      [PHP_BINARY, __FILE__, '--security-log-worker', $temp, (string) $i],
      [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
      $pipes,
    );
    check(is_resource($worker), 'Unable to launch event race worker.');
    fclose($pipes[0]);
    $eventWorkers[] = [$worker, $pipes];
  }
  $eventDeadline = microtime(true) + 10;
  while (!is_file($temp . '/event-0.ready') || !is_file($temp . '/event-1.ready')) {
    if (microtime(true) >= $eventDeadline) {
      throw new RuntimeException('Security event workers did not reach the barrier.');
    }
    usleep(10000);
    clearstatcache();
  }
  file_put_contents($temp . '/events.go', 'go');
  foreach ($eventWorkers as [$worker, $pipes]) {
    $output = stream_get_contents($pipes[1]);
    $errors = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    check(
      proc_close($worker) === 0 && $output === 'rejected' && $errors === '',
      'Concurrent event logging changed denial or failed.',
    );
  }
  check(
    (int) $pdo->query('SELECT COUNT(*) FROM security_logs')->fetchColumn() === 1,
    'Concurrent denials duplicated the pattern event.',
  );
  $pdo = null;
  $pdo = new PDO('sqlite::memory:');
  $pdo->exec($eventSchema);
  file_put_contents($securityLedger, '{}');
  for ($i = 1; $i <= 61; $i++) {
    $_SERVER['REMOTE_ADDR'] = '192.0.2.' . $i;
    $id = 'login:ip:' . $_SERVER['REMOTE_ADDR'];
    $state = ['attempts' => 5, 'lockout_until' => time() + 900, 'penalty_level' => 1];
    $statePath = $temp . '/' . md5($id) . '.json';
    file_put_contents($statePath, json_encode($state));
    check(!RateLimiter::consumeAttempt($id), 'Exhausted sampling budget changed login denial.');
    check(
      json_decode(file_get_contents($statePath), true) === $state,
      'Sampling rewrote authentication state.',
    );
  }
  check(
    (int) $pdo->query('SELECT COUNT(*) FROM security_logs')->fetchColumn() === 60,
    'Site-wide log cap failed.',
  );
  check(
    count(json_decode(file_get_contents($securityLedger), true)) === 61,
    'Denied sampling allocated extra source state.',
  );
  $oldSamplingLog = ini_get('error_log');
  ini_set('error_log', $temp . '/security-sampling-errors.log');
  try {
    file_put_contents($securityLedger, 'corrupt');
    check(
      !RateLimiter::consumeAttempt('login:ip:192.0.2.61'),
      'Corrupt sampling storage admitted login.',
    );
    check(
      (int) $pdo->query('SELECT COUNT(*) FROM security_logs')->fetchColumn() === 60,
      'Corrupt sampling storage bypassed the log bound.',
    );
  } finally {
    ini_set('error_log', $oldSamplingLog);
    file_put_contents($securityLedger, '{}');
  }
  // Missing event storage is best-effort; it must not turn a denial into admission.
  $pdo = new PDO('sqlite::memory:');
  $oldEventLog = ini_get('error_log');
  ini_set('error_log', $temp . '/security-event-errors.log');
  try {
    for ($i = 0; $i < 5; $i++) {
      check(
        RateLimiter::consumeAttempt('login:ip:no-event-table'),
        'No-log-storage control blocked early.',
      );
    }
    check(
      !RateLimiter::consumeAttempt('login:ip:no-event-table'),
      'Failed event INSERT admitted login.',
    );
    for ($i = 0; $i < 6; $i++) {
      check(
        RateLimiter::consumeAttempt('newsletter:ip:control') === $i < 5,
        'Unrelated limiter behavior changed.',
      );
    }
  } finally {
    ini_set('error_log', $oldEventLog);
    $pdo = null;
  }
  for ($i = 0; $i < 20; $i++) {
    check(
      RateLimiter::consumeFixedWindow('login:account:1', 20, 900, 'login'),
      'Account quota rejected early.',
    );
  }
  check(
    !RateLimiter::consumeFixedWindow('login:account:1', 20, 900, 'login'),
    'Account quota not enforced.',
  );
  check(
    RateLimiter::consumeFixedWindow('login:account:2', 20, 900, 'login'),
    'Different account blocked.',
  );
  check(
    RateLimiter::consumeFixedWindow('password-recovery-email:1', 5, 900),
    'Recovery ledger changed.',
  );
  $ledger = $temp . '/' . md5('login-account-ledger:v1') . '.json';
  $buckets = json_decode(file_get_contents($ledger), true);
  foreach ($buckets as &$bucket) {
    $bucket['window_started_at'] = time() - 901;
  }
  unset($bucket);
  file_put_contents($ledger, json_encode($buckets));
  check(
    RateLimiter::consumeFixedWindow('login:account:1', 20, 900, 'login'),
    'Account quota expiry failed.',
  );
  file_put_contents($ledger, 'broken');
  check(
    !RateLimiter::consumeFixedWindow('login:account:1', 20, 900, 'login'),
    'Corrupt account storage fails open.',
  );
  check(
    !str_contains(file_get_contents($root . '/public/api/login.php'), 'RateLimiter::reset('),
    'Successful login can erase shared quota.',
  );
  loadFunction('public/api/login.php', 'voncms_verify_login_candidate');
  file_put_contents($ledger, '{}');
  // Record the actual verifier's bcrypt work, not a flaky wall-clock threshold.
  eval('namespace LoginWorkProbe;
    use \RateLimiter;
    function password_verify($password, $hash): bool {
      $info = \password_get_info($hash);
      $GLOBALS["login_work_units"] += 1 << (int) ($info["options"]["cost"] ?? 0);
      return \password_verify($password, $hash);
    }');
  eval(
    'namespace LoginWorkProbe; use \RateLimiter;' .
      declaration($root . '/public/api/login.php', 'function voncms_verify_login_candidate(')
  );
  $loginWorkProbe = Closure::fromCallable('LoginWorkProbe\\voncms_verify_login_candidate');
  $expectedWork = 1 << max(12, PASSWORD_BCRYPT_DEFAULT_COST);
  foreach ([10, 11, 12] as $cost) {
    $candidate = [
      'id' => 800 + $cost,
      'password' => password_hash('qa-work-password', PASSWORD_BCRYPT, ['cost' => $cost]),
    ];
    foreach (['qa-work-password' => true, 'wrong-password' => false] as $password => $expected) {
      $GLOBALS['login_work_units'] = 0;
      check(
        $loginWorkProbe($candidate, $password) === $expected &&
          $GLOBALS['login_work_units'] === $expectedWork,
        'Login work differs for valid/invalid legacy/current bcrypt hashes.',
      );
    }
  }
  foreach ([false, ['id' => 899, 'password' => 'malformed-hash']] as $candidate) {
    $GLOBALS['login_work_units'] = 0;
    check(
      !$loginWorkProbe($candidate, 'wrong-password') &&
        $GLOBALS['login_work_units'] === $expectedWork,
      'Unknown or malformed login bypasses normalized bcrypt work: ' .
        gettype($candidate) .
        ', ' .
        $GLOBALS['login_work_units'] .
        '/' .
        $expectedWork,
    );
  }
  $knownUser = [
    'id' => 73,
    'password' => password_hash('qa-only-password', PASSWORD_BCRYPT, ['cost' => 10]),
  ];
  for ($i = 0; $i < 20; $i++) {
    check(!voncms_verify_login_candidate($knownUser, 'wrong-password'), 'Wrong password accepted.');
  }
  check(
    voncms_verify_login_candidate($knownUser, 'wrong-password') ===
      voncms_verify_login_candidate(false, 'wrong-password'),
    'Known quota reveals account existence through the return contract.',
  );
  check(
    voncms_verify_login_candidate($knownUser, 'qa-only-password'),
    'Distributed failures locked out correct credentials.',
  );
  check(
    voncms_verify_login_candidate(
      ['id' => 74, 'password' => $knownUser['password']],
      'qa-only-password',
    ),
    'Fresh account control rejected.',
  );
  check(
    !str_contains(file_get_contents($root . '/public/api/login.php'), 'Too many login attempts.'),
    'Account-specific status bypasses generic failure.',
  );

  foreach (['voncms_filter_settings_mirror', 'voncms_write_settings_json_mirror'] as $name) {
    loadFunction('public/core/SettingsStorage.php', $name);
  }
  $settings = [
    'smtpHost' => 'mail.example.test',
    'smtpPass' => 'legacy-password',
    'api' => ['aiApiKey' => 'secret', 'enabled' => false],
    'seo' => ['indexnowKey' => 'secret'],
    'postsPerPage' => 13,
    'items' => [],
    'zero' => 0,
  ];
  voncms_write_settings_json_mirror($temp . '/settings.json', $settings);
  $mirror = json_decode(file_get_contents($temp . '/settings.json'), true);
  check(
    !isset($mirror['api']['aiApiKey']) && !isset($mirror['seo']['indexnowKey']),
    'Unused secrets survive mirror.',
  );
  check(
    !isset($mirror['smtpPass']) &&
      $mirror['smtpHost'] === 'mail.example.test' &&
      $mirror['api']['enabled'] === false &&
      $mirror['zero'] === 0 &&
      $mirror['items'] === [],
    'Mirror compatibility lost.',
  );
  if (PHP_OS_FAMILY !== 'Windows') {
    check((fileperms($temp . '/settings.json') & 0777) === 0600, 'Mirror permissions not private.');
  }

  require $root . '/public/api/mail_helper.php';
  $body = "<p>Bahasa Melayu, Unicode \u{2014} \u{1F600}</p>\r.\r\n" . str_repeat('x', 3000);
  $message = voncms_build_mail_message(
    "Tajuk \u{2014}\r\nBcc: blocked",
    $body,
    'sender@example.test',
    "Nama \u{2014}\r\nInjected",
    'reply@example.test',
  );
  check(
    base64_decode($message['body'], true) === preg_replace('/\r\n|\r|\n/', "\r\n", $body),
    'MIME body roundtrip failed.',
  );
  foreach (explode("\r\n", $message['body']) as $line) {
    check(strlen($line) <= 76 && $line !== '.', 'SMTP line/terminator unsafe.');
  }
  check(
    str_starts_with($message['subject'], '=?UTF-8?B?') &&
      !str_contains($message['subject'], "\r\nBcc:"),
    'Header serialization unsafe.',
  );
  $header = voncms_encode_mail_header(str_repeat("\u{1F600}", 100));
  foreach (explode("\r\n ", $header) as $word) {
    check(
      strlen($word) <= 75 && preg_match('//u', base64_decode(substr($word, 10, -2))),
      'Encoded-word split invalid.',
    );
  }
  check(
    rejected(
      fn() => voncms_build_mail_message(
        'title',
        'body',
        "sender@example.test\r\nBcc:x",
        'name',
        'reply@example.test',
      ),
    ),
    'Final fallback-derived header injection accepted.',
  );
  check(
    sendWithSmtp('recipient@example.test', 'title', 'body', '', ['encryption' => 'none'])[
      'success'
    ] === false,
    'Plaintext SMTP accepted.',
  );

  define('VONCMS_UPDATER_TESTING', true);
  define('IN_API', true);
  require $root . '/public/api/system/updater.php';
  class OfficialReleaseProbe extends SystemUpdater
  {
    public array $responses = [];
    protected function downloadRemoteBody($url, $accept = 'application/octet-stream')
    {
      return $this->responses[$url] ?? ['status' => 404, 'body' => ''];
    }
  }
  $updater = new OfficialReleaseProbe();
  $originalErrorLog = (string) ini_get('error_log');
  check(ini_set('error_log', $temp . '/updater.log') !== false, 'Cannot isolate OTA logging.');
  $hashMethod = new ReflectionMethod(SystemUpdater::class, 'resolveExpectedHash');
  $digest = str_repeat('a', 64);
  foreach (['1.27.9', 'v1.27.9', 'v.1.27.9'] as $tag) {
    $url =
      'https://github.com/Vondereich/VonCMS/releases/download/' .
      $tag .
      '/VonCMS_v1.27.9_Deploy.zip';
    $api = 'https://api.github.com/repos/Vondereich/VonCMS/releases/tags/' . rawurlencode($tag);
    $asset = [
      'name' => basename($url),
      'browser_download_url' => $url,
      'digest' => 'sha256:' . $digest,
    ];
    $release = ['tag_name' => $tag, 'assets' => [$asset]];
    $updater->responses[$api] = ['status' => 200, 'body' => json_encode($release)];
    check(
      $hashMethod->invoke($updater, '1.27.9', $url, str_repeat('b', 64)) === $digest,
      'Forged client digest trusted / tag control failed.',
    );
    $release['assets'][0]['digest'] = null;
    $updater->responses[$api]['body'] = json_encode($release);
    check(
      rejected(fn() => $hashMethod->invoke($updater, '1.27.9', $url, $digest)),
      'Missing official digest accepted.',
    );
    $release['assets'][] = ['browser_download_url' => $url . '.sha256'];
    $updater->responses[$api]['body'] = json_encode($release);
    $updater->responses[$url . '.sha256'] = [
      'status' => 200,
      'body' => $digest . '  ' . basename($url),
    ];
    check(
      $hashMethod->invoke($updater, '1.27.9', $url) === $digest,
      'Official listed checksum fallback rejected.',
    );
  }
  foreach (
    [
      'https://github.com/evil/VonCMS/releases/download/v1.27.9/VonCMS_v1.27.9_Deploy.zip',
      'https://github.com/Vondereich/VonCMS/releases/download/v1.27.9/VonCMS_v1.27.9_Source.zip',
      'https://github.com/Vondereich/VonCMS/releases/download/v1.27.9/VonCMS_v1.27.9_Deploy.zip?x=1',
      'https://codeload.github.com/evil/repo/zip/main',
    ]
    as $url
  ) {
    check(
      rejected(fn() => $hashMethod->invoke($updater, '1.27.9', $url, $digest)),
      'Non-official deployment accepted.',
    );
  }
  ini_set('error_log', $originalErrorLog);

  set_error_handler(static function (
    int $severity,
    string $message,
    string $file,
    int $line,
  ): never {
    throw new ErrorException($message, 0, $severity, $file, $line);
  }, E_DEPRECATED);
  $checkingImageDeprecations = true;
  $_SERVER['PHP_SELF'] = '/qa.php';
  require $root . '/public/api/ImageProcessor.php';
  $processor = new ImageProcessor(['convertToWebP' => true, 'generateResponsiveVariants' => false]);
  // Two GIF frames: byte identity proves animation survives, not just one decoded frame.
  $gif = base64_decode(
    'R0lGODlhAQABAIAAAP8AAAAAACH5BAAAAAAALAAAAAABAAEAAAICRAEAIfkEAAAAAAAsAAAAAAEAAQAAAgJEAQA7',
  );
  file_put_contents($temp . '/animated.gif', $gif);
  check(
    $processor->processUpload($temp . '/animated.gif')['success'] &&
      file_get_contents($temp . '/animated.gif') === $gif,
    'GIF animation changed.',
  );
  check(
    $processor->generateResponsiveVariants($temp . '/animated.gif', [1]) === [],
    'GIF variants flattened.',
  );
  // TinyPNG-style indexed PNG: GD once wrote a 0-byte WebP and the original was deleted.
  $indexedImage = imagecreate(40, 20);
  imagecolortransparent($indexedImage, imagecolorallocate($indexedImage, 0, 0, 0));
  imagefilledrectangle(
    $indexedImage,
    20,
    0,
    39,
    19,
    imagecolorallocate($indexedImage, 200, 30, 30),
  );
  imagepng($indexedImage, $temp . '/indexed.png');
  unset($indexedImage);
  $indexed = $processor->processUpload($temp . '/indexed.png');
  $indexedInfo = is_file($indexed['processed']) ? @getimagesize($indexed['processed']) : false;
  check(
    $indexed['success'] &&
      is_array($indexedInfo) &&
      $indexedInfo[0] === 40 &&
      $indexedInfo['mime'] === 'image/webp',
    'Indexed PNG was replaced by an unusable WebP: ' . json_encode($indexed),
  );
  $indexedImage = imagecreatefromwebp($indexed['processed']);
  check(
    imagecolorsforindex($indexedImage, imagecolorat($indexedImage, 2, 2))['alpha'] === 127 &&
      imagecolorsforindex($indexedImage, imagecolorat($indexedImage, 30, 10))['red'] > 180,
    'Indexed PNG lost its transparency or colour.',
  );
  unset($indexedImage);
  $transparentImage = imagecreatetruecolor(120, 60);
  imagealphablending($transparentImage, false);
  imagesavealpha($transparentImage, true);
  imagefill($transparentImage, 0, 0, imagecolorallocatealpha($transparentImage, 0, 0, 0, 127));
  imagepng($transparentImage, $temp . '/transparent.png');
  unset($transparentImage);
  $resizeProcessor = new ImageProcessor([
    'maxWidth' => 60,
    'maxHeight' => 30,
    'generateResponsiveVariants' => false,
  ]);
  $resized = $resizeProcessor->processUpload($temp . '/transparent.png');
  check($resized['success'] && $resized['resized'], 'Transparent PNG resize failed.');
  $transparentImage = imagecreatefrompng($temp . '/transparent.png');
  check(
    imagesx($transparentImage) === 60 && imagesy($transparentImage) === 30,
    'PNG resize dimensions changed.',
  );
  check(
    imagecolorsforindex($transparentImage, imagecolorat($transparentImage, 0, 0))['alpha'] === 127,
    'PNG resize lost transparency.',
  );
  unset($transparentImage);
  // Valid one-pixel images must never round a resize/variant dimension down to zero.
  foreach ([[1, 4000, 1, 1080], [4000, 1, 1920, 1], [1200, 80, 1200, 80]] as $index => $dims) {
    [$width, $height, $expectedWidth, $expectedHeight] = $dims;
    $path = $temp . '/thin-main-' . $index . '.png';
    $image = imagecreatetruecolor($width, $height);
    imagepng($image, $path);
    unset($image);
    $result = (new ImageProcessor(['generateResponsiveVariants' => false]))->processUpload($path);
    $size = getimagesize($path);
    check(
      $result['success'] && $size[0] === $expectedWidth && $size[1] === $expectedHeight,
      'Main resize rounded a valid thin image to zero or changed ordinary dimensions.',
    );
  }
  $image = imagecreatetruecolor(30, 20);
  foreach (
    [
      [0, 0, 14, 9, 255, 0, 0],
      [15, 0, 29, 9, 0, 255, 0],
      [0, 10, 14, 19, 0, 0, 255],
      [15, 10, 29, 19, 255, 255, 0],
    ]
    as $rectangle
  ) {
    imagefilledrectangle(
      $image,
      $rectangle[0],
      $rectangle[1],
      $rectangle[2],
      $rectangle[3],
      imagecolorallocate($image, $rectangle[4], $rectangle[5], $rectangle[6]),
    );
  }
  imagejpeg($image, $temp . '/plain.jpg', 100);
  unset($image);
  $jpeg = file_get_contents($temp . '/plain.jpg');
  $gpsTiff =
    'II' . pack('vV', 42, 8) . pack('v', 1) . pack('vvVV', 0x8825, 4, 1, 26) . pack('V', 0);
  $gpsTiff .=
    pack('v', 4) .
    pack('vvV', 1, 2, 2) .
    "N\0\0\0" .
    pack('vvVV', 2, 5, 3, 80) .
    pack('vvV', 3, 2, 2) .
    "E\0\0\0" .
    pack('vvVV', 4, 5, 3, 104) .
    pack('V', 0) .
    pack('V*', 3, 1, 8, 1, 0, 1, 101, 1, 41, 1, 0, 1);
  $gpsExif = "Exif\0\0" . $gpsTiff;
  $gpsJpeg =
    substr($jpeg, 0, 2) .
    "\xff\xe1" .
    pack('n', strlen($gpsExif) + 2) .
    $gpsExif .
    substr($jpeg, 2);
  $oldMemoryLimit = ini_get('memory_limit');
  ini_set('memory_limit', '128M');
  foreach (['plain' => $jpeg, 'gps' => $gpsJpeg] as $kind => $bytes) {
    $sof = strpos($bytes, "\xff\xc0");
    check($sof !== false, 'Synthetic JPEG fixture has no SOF');
    $largeBytes = substr_replace($bytes, pack('nn', 3000, 4000), $sof + 5, 4);
    $path = $temp . '/large-' . $kind . '.jpg';
    file_put_contents($path, $largeBytes);
    $result = (new ImageProcessor(['generateResponsiveVariants' => false]))->processUpload($path);
    check($result['success'], 'Valid large JPEG must remain accepted without re-encoding');
    check(
      $kind === 'plain'
        ? file_get_contents($path) === $largeBytes
        : empty(exif_read_data($path, null, true)['GPS']),
      'Memory fallback changed plain pixels or kept GPS',
    );
    if ($kind === 'gps') {
      check(
        strpos(file_get_contents($path), "Exif\0\0") === false,
        'GPS metadata block remains after cleanup',
      );
    }
  }
  file_put_contents($temp . '/small-gps.jpg', $gpsJpeg);
  $result = (new ImageProcessor(['generateResponsiveVariants' => false]))->processUpload(
    $temp . '/small-gps.jpg',
  );
  check(
    $result['success'] && empty(exif_read_data($temp . '/small-gps.jpg', 'GPS', true)['GPS']),
    'Normal GPS JPEG must be processed and lose GPS metadata',
  );
  $orientationExif =
    "Exif\0\0II" . pack('vVv', 42, 8, 1) . pack('vvVv', 0x0112, 3, 1, 6) . "\0\0" . pack('V', 0);
  $orientationJpeg =
    substr($jpeg, 0, 2) .
    "\xff\xe1" .
    pack('n', strlen($orientationExif) + 2) .
    $orientationExif .
    substr($jpeg, 2);
  $sof = strpos($orientationJpeg, "\xff\xc0");
  $orientationJpeg = substr_replace($orientationJpeg, pack('nn', 3000, 4000), $sof + 5, 4);
  file_put_contents($temp . '/large-orientation.jpg', $orientationJpeg);
  $result = (new ImageProcessor(['generateResponsiveVariants' => false]))->processUpload(
    $temp . '/large-orientation.jpg',
  );
  check(
    $result['success'] &&
      file_get_contents($temp . '/large-orientation.jpg') === $orientationJpeg &&
      exif_read_data($temp . '/large-orientation.jpg')['Orientation'] === 6,
    'Location-free fallback lost orientation metadata',
  );
  ini_set('memory_limit', $oldMemoryLimit);
  foreach (range(1, 8) as $orientation) {
    $tiff =
      'II' .
      pack('vVv', 42, 8, 1) .
      pack('vvVv', 0x0112, 3, 1, $orientation) .
      "\0\0" .
      pack('V', 0);
    $exif = "Exif\0\0" . $tiff;
    $path = $temp . '/orientation-' . $orientation . '.jpg';
    file_put_contents(
      $path,
      substr($jpeg, 0, 2) . "\xff\xe1" . pack('n', strlen($exif) + 2) . $exif . substr($jpeg, 2),
    );
    $plainProcessor = new ImageProcessor(['generateResponsiveVariants' => false]);
    check($plainProcessor->processUpload($path)['success'], 'JPEG processing failed.');
    $size = getimagesize($path);
    check(
      $size[0] === ($orientation >= 5 ? 20 : 30) && $size[1] === ($orientation >= 5 ? 30 : 20),
      'JPEG orientation dimensions wrong.',
    );
    $expectedCorners = [
      1 => 'rgby',
      2 => 'gryb',
      3 => 'ybgr',
      4 => 'byrg',
      5 => 'rbgy',
      6 => 'bryg',
      7 => 'ygbr',
      8 => 'gyrb',
    ];
    $processed = imagecreatefromjpeg($path);
    $corners = '';
    foreach (
      [[3, 3], [$size[0] - 4, 3], [3, $size[1] - 4], [$size[0] - 4, $size[1] - 4]]
      as [$x, $y]
    ) {
      $rgb = imagecolorsforindex($processed, imagecolorat($processed, $x, $y));
      $corners .=
        $rgb['red'] > 170 && $rgb['green'] > 170
          ? 'y'
          : ($rgb['red'] > 170
            ? 'r'
            : ($rgb['green'] > 170
              ? 'g'
              : 'b'));
    }
    unset($processed);
    check(
      $corners === $expectedCorners[$orientation],
      'JPEG orientation pixels wrong: ' . $orientation,
    );
  }
  echo "PASS security hardening: $checks assertions\n";
} finally {
  if (session_status() === PHP_SESSION_ACTIVE) {
    session_write_close();
  }
  if ($checkingImageDeprecations) {
    restore_error_handler();
  }
  cleanup($temp);
}
