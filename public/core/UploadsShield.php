<?php

// Internal module only; even a server without rewrite rules must refuse direct requests.
if (
  !defined('VONCMS_CORE_LOADED') ||
  (is_string($_SERVER['SCRIPT_FILENAME'] ?? null) &&
    realpath((string) $_SERVER['SCRIPT_FILENAME']) === realpath(__FILE__))
) {
  http_response_code(403);
  echo 'Forbidden';
  exit();
}

/**
 * The rules in uploads/.htaccess. uploads/.htaccess in the package holds the same text as fresh().
 */
final class UploadsShield
{
  public const BEGIN = '# BEGIN VonCMS Uploads Hardening';
  public const END = '# END VonCMS Uploads Hardening';

  // security.php recognizes a healthy shield by this rule, so its start must not change.
  public const DENY_SCRIPTS = <<<'HTACCESS'
  <FilesMatch "(?i)\.(php|php[0-9]+|phtml|pht|phar|phps|pl|py|jsp|asp|aspx|htm|html|shtml|sh|cgi|js|exe)$">
      Require all denied
  </FilesMatch>
  HTACCESS;

  // Apache can run photo.php.jpg when the host adds PHP with AddHandler, as cPanel does.
  // Files that are not plain media, such as SVG or XHTML, may not run scripts when opened.
  public const HARDENING = <<<'HTACCESS'
  # BEGIN VonCMS Uploads Hardening
  <FilesMatch "(?i)\.(php[0-9]*|phtml|pht|phar|phps)\.">
      Require all denied
  </FilesMatch>

  <FilesMatch "(?i)^(?!.*\.(?:jpe?g|png|gif|webp|avif|ico|bmp|pdf|mp[34]|m4[av]|webm|og[agv]|opus|flac|aac|mov|wav)$)|\.(?:[sx]?html?|xht|svgz?|xml|xslt?)\.">
      <IfModule mod_headers.c>
          Header always set Content-Security-Policy "default-src 'none'; style-src 'unsafe-inline'; img-src data:; sandbox"
      </IfModule>
  </FilesMatch>
  # END VonCMS Uploads Hardening
  HTACCESS;

  // Shields that VonCMS 1.25 to 1.26.7 wrote itself. Only an exact copy may be replaced as a whole.
  private const LEGACY = [
    <<<'HTACCESS'
    # VonCMS Uploads Security
    # Block all script execution in this directory

    <FilesMatch "\.(php|php5|phtml|pl|py|jsp|asp|htm|html|shtml|sh|cgi)$">
        Require all denied
    </FilesMatch>

    Options -Indexes
    HTACCESS
    ,
    <<<'HTACCESS'
    <FilesMatch "\.(php|phtml|php3|php4|php5|pl|py|jsp|asp|html|htm|js|sh|exe)$">
        Require all denied
    </FilesMatch>
    Options -Indexes
    HTACCESS
  ,
  ];

  /**
   * Decides what may happen to an existing uploads/.htaccess. The owner's own text is never
   * removed: `markers` and `base` mean that a person has to look at the file.
   * @return array{status: 'unchanged'|'write'|'markers'|'base', content: string}
   */
  public static function plan(string $existing): array
  {
    $plain = trim(str_replace("\r\n", "\n", $existing));
    if ($plain === '' || in_array($plain, str_replace("\r\n", "\n", self::LEGACY), true)) {
      return ['status' => 'write', 'content' => self::fresh()];
    }
    $content = self::withHardening($existing);
    if ($content === null) {
      return ['status' => 'markers', 'content' => $existing];
    }
    if (!self::hasBaseRules($existing)) {
      return ['status' => 'base', 'content' => $existing];
    }
    return ['status' => $content === $existing ? 'unchanged' : 'write', 'content' => $content];
  }

  public static function fresh(): string
  {
    return "# VonCMS Uploads Security v2\n# Block all script execution in this directory\n\n" .
      self::DENY_SCRIPTS .
      "\n\nOptions -Indexes\n\n" .
      self::HARDENING .
      "\n";
  }

  public static function hasBaseRules(string $content): bool
  {
    // The marked block repeats some of this text, so it must not count as the base rules.
    $content =
      preg_replace(
        '/^[ \t]*' .
          preg_quote(self::BEGIN, '/') .
          '[ \t]*\r?$.*?^[ \t]*' .
          preg_quote(self::END, '/') .
          '[ \t]*\r?$/ms',
        '',
        $content,
      ) ?? $content;
    return str_contains($content, 'VonCMS Uploads Security v2') &&
      str_contains($content, '(?i)\.(php|php[0-9]+|phtml|pht|phar|phps') &&
      str_contains($content, 'Require all denied') &&
      str_contains($content, 'Options -Indexes');
  }

  public static function isHardened(string $content): bool
  {
    return self::withHardening($content) === $content;
  }

  /**
   * Adds the marked block, or replaces only that block. Everything else stays byte for byte.
   * @return string|null Null when the markers are broken and a person has to look at the file.
   */
  public static function withHardening(string $content): ?string
  {
    $eol = str_contains($content, "\r\n") ? "\r\n" : "\n";
    $block = str_replace("\n", $eol, str_replace("\r\n", "\n", self::HARDENING));
    $begin = preg_match_all(
      self::markerPattern(self::BEGIN),
      $content,
      $begins,
      PREG_OFFSET_CAPTURE,
    );
    $end = preg_match_all(self::markerPattern(self::END), $content, $ends, PREG_OFFSET_CAPTURE);

    if ($begin === 0 && $end === 0) {
      $gap = $content === '' || str_ends_with($content, "\n") ? $eol : $eol . $eol;
      return $content . $gap . $block . $eol;
    }
    if ($begin !== 1 || $end !== 1 || $begins[0][0][1] > $ends[0][0][1]) {
      return null;
    }

    $start = $begins[0][0][1];
    $stop = $ends[0][0][1] + strlen($ends[0][0][0]);
    $current = substr($content, $start, $stop - $start);
    if (str_replace("\r\n", "\n", $current) === str_replace("\r\n", "\n", $block)) {
      return $content;
    }
    return substr($content, 0, $start) . $block . substr($content, $stop);
  }

  private static function markerPattern(string $marker): string
  {
    return '/^[ \t]*' . preg_quote($marker, '/') . '[ \t]*(?=\r?$)/m';
  }
}
