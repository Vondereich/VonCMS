<?php

if (
  is_string($_SERVER['SCRIPT_FILENAME'] ?? null) &&
  realpath((string) $_SERVER['SCRIPT_FILENAME']) === realpath(__FILE__)
) {
  http_response_code(403);
  exit('Forbidden');
}
require_once __DIR__ . '/../core/DataBoundary.php';

/**
 * VonCMS - Mail Helper
 * Lightweight SMTP email sending with a PHP mail() fallback.
 */

/**
 * Accept only a configured absolute site base URL suitable for token-bearing links.
 */
function voncms_normalize_trusted_public_base_url(mixed $value): string
{
  if (!is_scalar($value)) {
    return '';
  }

  $candidate = rtrim(trim((string) $value), '/');
  if ($candidate === '' || strlen($candidate) > 2048) {
    return '';
  }

  $parts = parse_url($candidate);
  $scheme = is_array($parts) ? strtolower((string) ($parts['scheme'] ?? '')) : '';
  if (
    !is_array($parts) ||
    filter_var($candidate, FILTER_VALIDATE_URL) === false ||
    !in_array($scheme, ['http', 'https'], true) ||
    empty($parts['host']) ||
    isset($parts['user']) ||
    isset($parts['pass']) ||
    isset($parts['query']) ||
    isset($parts['fragment'])
  ) {
    return '';
  }

  return $candidate;
}

/**
 * Retain request-derived URLs only for an exact loopback development host.
 */
function voncms_loopback_request_base_url(): string
{
  $environment = strtolower(trim((string) (getenv('VONCMS_ENV') ?: 'production')));
  if (!in_array($environment, ['development', 'dev', 'local'], true)) {
    return '';
  }

  $rawHost = trim(DataBoundary::serverString('HTTP_HOST', ''));
  if ($rawHost === '' || preg_match('/[\x00-\x20\\\\\/@?#]/', $rawHost)) {
    return '';
  }

  $hostParts = parse_url('http://' . $rawHost);
  if (!is_array($hostParts) || empty($hostParts['host'])) {
    return '';
  }

  $host = strtolower(trim((string) $hostParts['host'], '[]'));
  if (!in_array($host, ['localhost', '127.0.0.1', '::1'], true)) {
    return '';
  }

  $authority = $host === '::1' ? '[' . $host . ']' : $host;
  if (isset($hostParts['port'])) {
    $port = (int) $hostParts['port'];
    if ($port < 1 || $port > 65535) {
      return '';
    }
    $authority .= ':' . $port;
  }

  $scriptName = str_replace('\\', '/', DataBoundary::serverString('SCRIPT_NAME', ''));
  $basePath = preg_replace('#/api(?:/.*)?$#i', '', $scriptName);
  $basePath = $basePath === null ? '' : '/' . trim($basePath, '/');
  $basePath = $basePath === '/' ? '' : $basePath;
  $https = function_exists('is_https')
    ? is_https()
    : isset($_SERVER['HTTPS']) && ($_SERVER['HTTPS'] === 'on' || $_SERVER['HTTPS'] === '1');

  return ($https ? 'https://' : 'http://') . $authority . $basePath;
}

/**
 * Resolve one trusted base URL without accepting an arbitrary production Host header.
 */
function voncms_resolve_trusted_public_base_url(mixed $pdo): string
{
  if ($pdo instanceof PDO) {
    try {
      $statement = $pdo->prepare(
        "SELECT setting_value FROM settings WHERE setting_group='general' AND setting_key='domain_url' LIMIT 1",
      );
      $statement->execute();
      $row = DataBoundary::row($statement->fetch(PDO::FETCH_ASSOC));
      $configured = voncms_normalize_trusted_public_base_url($row['setting_value'] ?? '');
      if ($configured !== '') {
        return $configured;
      }
    } catch (Throwable $error) {
      // The loopback-only fallback below keeps local development usable.
    }
  }

  return voncms_loopback_request_base_url();
}

/**
 * Build an account-action URL below a previously trusted site base URL.
 *
 * @param array<string, scalar> $query
 */
function voncms_build_account_action_url(string $baseUrl, string $path, array $query): string
{
  $trustedBase = voncms_normalize_trusted_public_base_url($baseUrl);
  $normalizedPath = '/' . ltrim(str_replace('\\', '/', trim($path)), '/');
  if (
    $trustedBase === '' ||
    $normalizedPath === '/' ||
    str_contains($normalizedPath, '..') ||
    preg_match('/[\x00-\x1F]/', $normalizedPath)
  ) {
    return '';
  }

  return $trustedBase .
    $normalizedPath .
    '?' .
    http_build_query($query, '', '&', PHP_QUERY_RFC3986);
}

/**
 * Send email using SMTP settings from database or site_settings.json
 * Falls back to PHP mail() if SMTP not configured
 *
 * @param string $to
 * @param string $subject
 * @param string $htmlBody
 * @param string $fromEmail
 * @param string $fromName
 * @param string $textBody
 * @return array{success: bool, method: string, message: string}
 */
function vonSendMail($to, $subject, $htmlBody, $fromEmail = '', $fromName = '', $textBody = '')
{
  // Security: Prevent SMTP Header & Command Injection (CRLF)
  $to = str_replace(["\r", "\n"], '', (string) $to);
  $subject = str_replace(["\r", "\n"], '', (string) $subject);
  $fromEmail = str_replace(["\r", "\n"], '', (string) $fromEmail);
  $fromName = str_replace(["\r", "\n"], '', (string) $fromName);

  // Try to load settings from database first
  $settings = loadSmtpSettings();
  if (!empty($settings['_smtpUnavailable'])) {
    return [
      'success' => false,
      'method' => 'smtp',
      'message' => 'Mail settings are temporarily unavailable. Please try again later.',
    ];
  }

  $smtpHost = $settings['smtpHost'] ?? '';
  $smtpPort = $settings['smtpPort'] ?? 587;
  $smtpUser = trim(DataBoundary::inputText($settings['smtpUser'] ?? ''));
  $smtpPass = $settings['smtpPass'] ?? '';
  $smtpEncryption = $settings['smtpEncryption'] ?? 'tls';

  // Logic: Use provided fromName/fromEmail OR fall back to SMTP settings OR generic default
  $finalFromName = $fromName ?: (string) ($settings['smtpFromName'] ?? 'VonCMS');
  $safeHost = preg_replace(
    '/[^a-zA-Z0-9.\-:]/',
    '',
    DataBoundary::serverString('HTTP_HOST', 'localhost'),
  );
  $finalFromEmail = $fromEmail ?: ((string) $smtpUser ?: 'noreply@' . $safeHost);

  // SMTP Robustness: If using SMTP, some providers (Gmail/Outlook) reject the email
  // if the "From" header doesn't match the authenticated user.
  // Prefer the configured sender; legacy email usernames remain valid senders.
  $authenticatedFrom = trim((string) ($settings['smtpFromEmail'] ?? ''));
  if ($authenticatedFrom === '') {
    $authenticatedFrom = filter_var($smtpUser, FILTER_VALIDATE_EMAIL) ? $smtpUser : $finalFromEmail;
  }
  if (!filter_var($finalFromEmail, FILTER_VALIDATE_EMAIL)) {
    $finalFromEmail = $authenticatedFrom;
  }

  // Formatting: If body is plain text, convert newlines and wrap in clean HTML
  $formattedBody = $htmlBody;
  if (strip_tags($htmlBody) === $htmlBody) {
    $formattedBody =
      '
    <div style="font-family: sans-serif; line-height: 1.6; color: #333; max-width: 600px; margin: 0 auto; border: 1px solid #eee; padding: 20px; border-radius: 8px;">
        <div style="margin-bottom: 20px; padding-bottom: 10px; border-bottom: 1px solid #eee;">
            <h2 style="margin: 0; color: #444; font-size: 18px;">' .
      htmlspecialchars($subject) .
      '</h2>
        </div>
        <div style="white-space: pre-wrap;">' .
      nl2br(htmlspecialchars($htmlBody)) .
      '</div>
        <div style="margin-top: 30px; font-size: 11px; color: #999; text-align: center;">
            Sent via ' .
      ($settings['site_name'] ?? 'VonCMS') .
      '
        </div>
    </div>';
  }

  // If no SMTP configured, use PHP mail()
  if (empty($smtpHost) || empty($smtpUser)) {
    return sendWithPhpMail($to, $subject, $formattedBody, $finalFromEmail, $finalFromName);
  }

  // Try SMTP with fsockopen
  return sendWithSmtp($to, $subject, $formattedBody, $textBody, [
    'host' => ($host = $smtpHost),
    'port' => $smtpPort,
    'user' => $smtpUser,
    'pass' => $smtpPass,
    'encryption' => $smtpEncryption,
    'fromEmail' => $authenticatedFrom, // Authenticated sender
    'fromName' => $finalFromName,
    'replyTo' => $finalFromEmail, // Original sender for user to reply to
    'domainUrl' => $settings['domainUrl'] ?? '',
  ]);
}

/** The current name of an SMTP row, or an empty string for any other row.
 * @param array<array-key, bool|float|int|string|null> $row
 */
function voncms_smtp_row_name(array $row): string
{
  $names = [
    'smtp_host' => 'smtpHost',
    'smtp_port' => 'smtpPort',
    'smtp_user' => 'smtpUser',
    'smtp_pass' => 'smtpPass',
    'smtp_encryption' => 'smtpEncryption',
    'smtp_from_name' => 'smtpFromName',
    'smtp_from_email' => 'smtpFromEmail',
  ];
  $key = (string) $row['setting_key'];
  if (!in_array($row['setting_group'], ['smtp', 'general'], true)) {
    return '';
  }
  return $names[$key] ?? (in_array($key, $names, true) ? $key : '');
}

/**
 * Drop SMTP rows that a newer name replaces. The current row wins even when it is empty, so a
 * removed password cannot come back from an older row.
 *
 * @template T of array<array-key, bool|float|int|string|null>
 * @param list<T> $rows
 * @return list<T>
 */
function voncms_current_smtp_rows(array $rows): array
{
  $best = [];
  foreach ($rows as $index => $row) {
    $name = voncms_smtp_row_name($row);
    if ($name === '') {
      continue;
    }
    $rank = ($row['setting_group'] === 'smtp' ? 2 : 0) + ($row['setting_key'] === $name ? 1 : 0);
    if (isset($best[$name]) && $best[$name][0] >= $rank) {
      unset($rows[$index]);
      continue;
    }
    if (isset($best[$name])) {
      unset($rows[$best[$name][1]]);
    }
    $best[$name] = [$rank, $index];
  }
  return array_values($rows);
}

/** Leave one row per SMTP setting, under its current name. Returns the number of old rows. */
function voncms_repair_old_smtp_rows(PDO $pdo): int
{
  $rows = DataBoundary::rows(
    DataBoundary::statement(
      $pdo->query(
        "SELECT id, setting_group, setting_key FROM settings WHERE setting_group IN ('smtp', 'general')",
      ),
    )->fetchAll(PDO::FETCH_ASSOC),
  );
  $rows = array_values(
    array_filter($rows, static fn(array $row): bool => voncms_smtp_row_name($row) !== ''),
  );
  $kept = [];
  foreach (voncms_current_smtp_rows($rows) as $row) {
    $kept[(int) $row['id']] = $row;
  }
  $delete = $pdo->prepare('DELETE FROM settings WHERE id = ?');
  $rename = $pdo->prepare(
    "UPDATE settings SET setting_group = 'smtp', setting_key = ? WHERE id = ?",
  );
  $changed = 0;
  foreach ($rows as $row) {
    if (!isset($kept[(int) $row['id']])) {
      $delete->execute([$row['id']]);
      $changed++;
    }
  }
  foreach ($kept as $id => $row) {
    $name = voncms_smtp_row_name($row);
    if ($row['setting_group'] !== 'smtp' || $row['setting_key'] !== $name) {
      $rename->execute([$name, $id]);
      $changed++;
    }
  }
  return $changed;
}

/**
 * Load SMTP settings from the database; refuse a legacy credential fallback.
 *
 * @return array<string, scalar|null>
 */
function loadSmtpSettings()
{
  global $pdo;
  $databaseUnavailable = false;

  // Try database first
  try {
    $configFile = dirname(__DIR__) . '/von_config.php';
    if (file_exists($configFile)) {
      include_once $configFile;

      if (isset($pdo)) {
        // Check if settings table exists
        $tableCheck = $pdo->query("SHOW TABLES LIKE 'settings'");
        if ($tableCheck->rowCount() > 0) {
          // Query SMTP settings from database
          $stmt = $pdo->query(
            "SELECT setting_group, setting_key, setting_value FROM settings WHERE setting_group = 'smtp' OR setting_group = 'general'",
          );
          $rows = voncms_current_smtp_rows(DataBoundary::rows($stmt->fetchAll(PDO::FETCH_ASSOC)));

          $settings = [];
          foreach ($rows as $row) {
            $key = $row['setting_key'];
            $value = $row['setting_value'];

            // Map database keys to expected keys
            switch ($key) {
              case 'smtp_host':
              case 'smtpHost':
                $settings['smtpHost'] = $value;
                break;
              case 'smtp_port':
              case 'smtpPort':
                $settings['smtpPort'] = (int) $value;
                break;
              case 'smtp_user':
              case 'smtpUser':
                $settings['smtpUser'] = $value;
                break;
              case 'smtp_pass':
              case 'smtpPass':
                $settings['smtpPass'] = $value;
                break;
              case 'smtp_encryption':
              case 'smtpEncryption':
                $settings['smtpEncryption'] = $value;
                break;
              case 'smtp_from_name':
              case 'smtpFromName':
                $settings['smtpFromName'] = $value;
                break;
              case 'smtp_from_email':
              case 'smtpFromEmail':
                $settings['smtpFromEmail'] = $value;
                break;
              case 'domain_url':
                $settings['domainUrl'] = $value;
                break;
            }
          }

          if (!empty($settings['smtpHost'])) {
            return $settings;
          }
        }
      }
    }
  } catch (Exception $e) {
    $databaseUnavailable = true;
    error_log('SMTP settings DB load failed: ' . $e->getMessage());
  }

  // A public-readable compatibility file is not an authority for SMTP credentials.
  // SMTP delivery requires the database; never reuse a legacy mirrored password.
  $legacyPath = dirname(__DIR__) . '/data/site_settings.json';
  if (is_file($legacyPath)) {
    $legacy = json_decode((string) @file_get_contents($legacyPath), true);
    $databaseUnavailable =
      $databaseUnavailable || (is_array($legacy) && !empty($legacy['smtpHost']));
  }
  return $databaseUnavailable ? ['_smtpUnavailable' => true] : [];
}

/**
 * Fallback: PHP mail() function
 *
 * @param string $to
 * @param string $subject
 * @param string $htmlBody
 * @param string $fromEmail
 * @param string $fromName
 * @return array<string, mixed>
 */
/** RFC 2047 encoded words, folded without splitting UTF-8 code points. */
function voncms_encode_mail_header(string $value): string
{
  $value = str_replace(["\r", "\n", "\0"], '', $value);
  $characters = preg_split('//u', $value, -1, PREG_SPLIT_NO_EMPTY);
  if ($characters === false) {
    $characters = str_split($value);
  }
  $words = [];
  $chunk = '';
  foreach ($characters as $character) {
    if (strlen($chunk . $character) > 42) {
      $words[] = '=?UTF-8?B?' . base64_encode($chunk) . '?=';
      $chunk = '';
    }
    $chunk .= $character;
  }
  if ($chunk !== '') {
    $words[] = '=?UTF-8?B?' . base64_encode($chunk) . '?=';
  }
  return implode("\r\n ", $words);
}

/** @return array{subject: string, headers: array<int, string>, body: string} */
function voncms_build_mail_message(
  string $subject,
  string $htmlBody,
  string $fromEmail,
  string $fromName,
  string $replyTo,
): array {
  foreach ([$fromEmail, $replyTo] as $address) {
    if (!filter_var($address, FILTER_VALIDATE_EMAIL) || preg_match('/[\r\n\0]/', $address)) {
      throw new InvalidArgumentException('Invalid mail header address.');
    }
  }
  $body = preg_replace('/\r\n|\r|\n/', "\r\n", $htmlBody);
  $fromDomain = strrchr($fromEmail, '@');
  if ($fromDomain === false) {
    throw new InvalidArgumentException('Invalid mail sender domain.');
  }
  return [
    'subject' => voncms_encode_mail_header($subject),
    'headers' => [
      'Date: ' . date(DATE_RFC2822),
      'Message-ID: <' . bin2hex(random_bytes(16)) . '@' . substr($fromDomain, 1) . '>',
      'MIME-Version: 1.0',
      'Content-Type: text/html; charset=UTF-8',
      'Content-Transfer-Encoding: base64',
      'From: ' . voncms_encode_mail_header($fromName) . ' <' . $fromEmail . '>',
      'Reply-To: ' . $replyTo,
      'X-Mailer: VonCMS',
    ],
    'body' => rtrim(chunk_split(base64_encode($body ?? ''), 76, "\r\n"), "\r\n"),
  ];
}

/**
 * @param string $to
 * @param string $subject
 * @param string $htmlBody
 * @param string $fromEmail
 * @param string $fromName
 * @return array{success: bool, method: string, message: string}
 */
function sendWithPhpMail($to, $subject, $htmlBody, $fromEmail, $fromName)
{
  try {
    if (!filter_var($to, FILTER_VALIDATE_EMAIL) || preg_match('/[\r\n\0]/', $to)) {
      throw new InvalidArgumentException('Invalid recipient.');
    }
    $message = voncms_build_mail_message($subject, $htmlBody, $fromEmail, $fromName, $fromEmail);
    $result = mail(
      $to,
      $message['subject'],
      $message['body'],
      implode("\r\n", $message['headers']),
    );
  } catch (Throwable $error) {
    $result = false;
  }

  return [
    'success' => $result,
    'method' => 'php_mail',
    'message' => $result ? 'Email sent' : 'mail() function failed',
  ];
}

/**
 * SMTP sending using fsockopen (basic, no external library needed)
 *
 * @param string $to
 * @param string $subject
 * @param string $htmlBody
 * @param string $textBody
 * @param array<string, scalar|null> $config
 * @return array{success: bool, method: string, message: string}
 */
function sendWithSmtp($to, $subject, $htmlBody, $textBody, $config)
{
  $host = trim((string) ($config['host'] ?? ''));
  $port = (int) ($config['port'] ?? 0);
  $user = trim((string) ($config['user'] ?? ''));
  $pass = (string) ($config['pass'] ?? '');
  $encryption = strtolower(trim((string) ($config['encryption'] ?? 'tls')));
  $fromEmail = trim((string) ($config['fromEmail'] ?? ''));
  $fromName = trim((string) ($config['fromName'] ?? ''));

  if (
    $host === '' ||
    strlen($host) > 255 ||
    preg_match('/[\r\n]/', $host) ||
    $port < 1 ||
    $port > 65535 ||
    !in_array($encryption, ['tls', 'ssl'], true) ||
    $user === '' ||
    strlen($user) > 320 ||
    preg_match('/[\r\n\0]/', $user) ||
    !filter_var($fromEmail, FILTER_VALIDATE_EMAIL) ||
    !filter_var($to, FILTER_VALIDATE_EMAIL)
  ) {
    if ($encryption === 'none') {
      error_log(
        'VonCMS Security: authenticated SMTP refused because transport encryption is disabled.',
      );
    }
    return [
      'success' => false,
      'method' => 'smtp',
      'message' =>
        $encryption === 'none'
          ? 'SMTP authentication requires TLS or SSL encryption.'
          : 'SMTP configuration or recipient is invalid.',
    ];
  }

  // One deadline covers connect, negotiation, authentication, and delivery.
  // The existing per-read timeout remains as the tighter bound for any one response.
  $transactionDeadline = microtime(true) + 30;

  // For TLS/SSL connections
  $prefix = '';
  if ($encryption === 'ssl') {
    $prefix = 'ssl://';
  }

  // Connect to SMTP server
  $errno = 0;
  $errstr = '';

  /** @var resource|false $socket */
  $socket = fsockopen($prefix . $host, $port, $errno, $errstr, 15); // 15s connect timeout

  if (!$socket) {
    error_log("SMTP Connection failed: $errstr ($errno)");
    return ['success' => false, 'method' => 'smtp', 'message' => "Connection failed: $errstr"];
  }

  $applyRemainingTimeout =
    /**
     * @return void
     */
    function () use ($socket, $transactionDeadline) {
      $remaining = $transactionDeadline - microtime(true);
      if ($remaining <= 0) {
        throw new RuntimeException('SMTP transaction timed out.');
      }

      $boundedRemaining = min(15, $remaining);
      $seconds = (int) floor($boundedRemaining);
      $microseconds = (int) (($boundedRemaining - $seconds) * 1000000);
      stream_set_timeout($socket, $seconds, $microseconds);
    };

  // Helper to get full response (handles multi-line responses)
  $getResponse =
    /**
     * @return string
     */
    function () use ($socket, $applyRemainingTimeout) {
      $response = '';
      while (true) {
        $applyRemainingTimeout();
        $line = fgets($socket, 512);
        $info = stream_get_meta_data($socket);

        if ($line === false) {
          if ($info['timed_out']) {
            throw new RuntimeException('SMTP server response timed out.');
          }
          if (feof($socket)) {
            throw new RuntimeException('SMTP connection was closed by the server.');
          }
          throw new RuntimeException('SMTP server response could not be read.');
        }

        $response .= $line;
        // RFC 5321: Multi-line responses use '-' after code, last line uses ' '
        if (strlen($line) >= 4 && substr($line, 3, 1) === ' ') {
          break;
        }
      }
      return $response;
    };

  $writeSocket =
    /**
     * @param string $content
     * @return void
     */
    function ($content) use ($socket, $applyRemainingTimeout) {
      $length = strlen($content);
      $offset = 0;

      while ($offset < $length) {
        $applyRemainingTimeout();
        $written = fwrite($socket, substr($content, $offset));
        if ($written === false || $written === 0) {
          throw new RuntimeException(
            'SMTP connection closed before the complete request was sent.',
          );
        }
        $offset += $written;
      }
    };

  // Helper to send command and get full response
  $sendCmd =
    /**
     * @param string $cmd
     * @return string
     */
    function ($cmd) use ($writeSocket, $getResponse) {
      $writeSocket($cmd . "\r\n");
      return $getResponse();
    };

  $expectResponse =
    /**
     * @param string $response
     * @param array<int, int> $allowedCodes
     * @param string $stage
     * @return void
     */
    function ($response, $allowedCodes, $stage) {
      $responseCode = preg_match('/^[0-9]{3}/', $response) ? (int) substr($response, 0, 3) : 0;
      if (!in_array($responseCode, $allowedCodes, true)) {
        $reportedCode = $responseCode > 0 ? (string) $responseCode : 'no response';
        throw new RuntimeException("SMTP $stage failed ($reportedCode).");
      }
    };

  try {
    // Read greeting (Full)
    $greeting = $getResponse();
    $expectResponse($greeting, [220], 'greeting');
    error_log('SMTP Greeting: ' . trim($greeting));

    // EHLO
    $ehloHost = (string) parse_url(
      voncms_normalize_trusted_public_base_url($config['domainUrl'] ?? ''),
      PHP_URL_HOST,
    );
    $fromDomain = strrchr($fromEmail, '@');
    $ehloHost = trim(
      $ehloHost !== '' ? $ehloHost : ($fromDomain !== false ? substr($fromDomain, 1) : 'localhost'),
      '[]',
    );
    if (filter_var($ehloHost, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
      $ehloHost = '[IPv6:' . $ehloHost . ']';
    } elseif (filter_var($ehloHost, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
      $ehloHost = '[' . $ehloHost . ']';
    } elseif (!preg_match('/^[a-zA-Z0-9.-]+$/D', $ehloHost)) {
      $ehloHost = 'localhost';
    }
    $ehloResp = $sendCmd('EHLO ' . $ehloHost);
    $expectResponse($ehloResp, [250], 'EHLO');
    error_log('SMTP EHLO Response: ' . trim($ehloResp));

    // STARTTLS for TLS
    if ($encryption === 'tls') {
      $tlsResp = $sendCmd('STARTTLS');
      $expectResponse($tlsResp, [220], 'STARTTLS');
      error_log('SMTP STARTTLS Response: ' . trim($tlsResp));

      $applyRemainingTimeout();
      $cryptoResult = stream_socket_enable_crypto($socket, true, STREAM_CRYPTO_METHOD_TLS_CLIENT);
      if ($cryptoResult !== true) {
        error_log('SMTP TLS handshake failed');
        fclose($socket);
        return [
          'success' => false,
          'method' => 'smtp',
          'message' => 'TLS handshake failed. Check server TLS support.',
        ];
      }

      $ehloResp = $sendCmd('EHLO ' . $ehloHost);
      $expectResponse($ehloResp, [250], 'EHLO after TLS');
      error_log('SMTP EHLO (TLS) Response: ' . trim($ehloResp));
    }

    // AUTH LOGIN
    $authCmd = $sendCmd('AUTH LOGIN');
    $expectResponse($authCmd, [334], 'AUTH LOGIN');
    error_log('SMTP AUTH LOGIN Response: ' . trim($authCmd));

    $userResp = $sendCmd(base64_encode($user));
    $expectResponse($userResp, [334], 'username authentication');
    error_log('SMTP User Response: ' . trim($userResp));

    $passResp = $sendCmd(base64_encode($pass));
    $expectResponse($passResp, [235], 'password authentication');
    error_log('SMTP Pass Response: ' . trim($passResp));

    // MAIL FROM (Envelope Sender)
    $envelopeEmail = $fromEmail;
    $mailFromResp = $sendCmd("MAIL FROM:<$envelopeEmail>");
    $expectResponse($mailFromResp, [250], 'MAIL FROM');
    error_log('SMTP MAIL FROM Response: ' . trim($mailFromResp));

    // RCPT TO
    $rcptResp = $sendCmd("RCPT TO:<$to>");
    $expectResponse($rcptResp, [250, 251], 'RCPT TO');
    error_log('SMTP RCPT TO Response: ' . trim($rcptResp));

    // DATA
    $dataResp = $sendCmd('DATA');
    $expectResponse($dataResp, [354], 'DATA');

    // Email content
    $message = voncms_build_mail_message(
      $subject,
      $htmlBody,
      $fromEmail,
      $fromName,
      (string) ($config['replyTo'] ?? $fromEmail),
    );
    $email = 'To: ' . $to . "\r\nSubject: " . $message['subject'] . "\r\n";
    $email .= implode("\r\n", $message['headers']) . "\r\n\r\n";
    // Base64 lines cannot contain a SMTP terminator; keep final dot-stuffing explicit.
    $email .= preg_replace('/^\./m', '..', $message['body']) . "\r\n.\r\n";

    $writeSocket($email);
    $dataResponse = $getResponse();
    $expectResponse($dataResponse, [250], 'message delivery');

    // QUIT is best-effort after the server has already accepted the message.
    try {
      $quitResponse = $sendCmd('QUIT');
      $expectResponse($quitResponse, [221], 'QUIT');
    } catch (Throwable $quitError) {
      error_log('SMTP QUIT warning: ' . $quitError->getMessage());
    }
    fclose($socket);

    return [
      'success' => true,
      'method' => 'smtp',
      'message' => 'Email sent via SMTP',
    ];
  } catch (Throwable $e) {
    @fclose($socket);
    error_log('SMTP Error: ' . $e->getMessage());
    return [
      'success' => false,
      'method' => 'smtp',
      'message' => $e->getMessage(),
    ];
  }
}

/**
 * Generate email verification token
 *
 * @return string
 */
function generateVerificationToken()
{
  return bin2hex(random_bytes(32)); // 64 character token
}

/** Versioned digest fits VARCHAR(64) and cannot be confused with a legacy hex URL token. */
function voncms_account_token_digest(string $token): string
{
  return 's1:' . rtrim(strtr(base64_encode(hash('sha256', $token, true)), '+/', '-_'), '=');
}

function voncms_account_token_matches(string $stored, string $token): bool
{
  if (preg_match('/^[a-f0-9]{64}$/iD', $token) !== 1) {
    return false;
  }
  return hash_equals(voncms_account_token_digest($token), $stored) ||
    (preg_match('/^[a-f0-9]{64}$/iD', $stored) === 1 && hash_equals($stored, $token));
}

/**
 * Send verification email to user
 *
 * @param PDO $pdo
 * @param string $to
 * @param string $username
 * @param string $token
 * @param string|null $trustedBaseUrl
 * @return array{success: bool, method: string, message: string}
 */
function sendVerificationEmail($pdo, $to, $username, $token, $trustedBaseUrl = null)
{
  $trustedBaseUrl =
    $trustedBaseUrl === null
      ? voncms_resolve_trusted_public_base_url($pdo)
      : voncms_normalize_trusted_public_base_url($trustedBaseUrl);
  $verifyUrl = voncms_build_account_action_url($trustedBaseUrl, '/api/verify_email.php', [
    'token' => (string) $token,
  ]);
  if ($verifyUrl === '') {
    return [
      'success' => false,
      'method' => 'configuration',
      'message' => 'A valid canonical Domain URL is required before verification email delivery.',
    ];
  }

  $safeVerifyUrl = htmlspecialchars($verifyUrl, ENT_QUOTES | ENT_HTML5, 'UTF-8');

  $subject = 'Verify Your Email - VonCMS';

  $htmlBody =
    '
    <!DOCTYPE html>
    <html>
    <head><meta charset="UTF-8"></head>
    <body style="font-family: Arial, sans-serif; background: #f5f5f5; padding: 20px;">
        <div style="max-width: 500px; margin: 0 auto; background: white; border-radius: 12px; overflow: hidden; box-shadow: 0 4px 20px rgba(0,0,0,0.1);">
            <div style="background: linear-gradient(135deg, #667eea 0%, #764ba2 100%); padding: 30px; text-align: center;">
                <h1 style="color: white; margin: 0; font-size: 24px;">Verify Your Email</h1>
            </div>
            <div style="padding: 30px;">
                <p style="color: #333; font-size: 16px;">Hi <strong>' .
    htmlspecialchars($username) .
    '</strong>,</p>
                <p style="color: #666;">Thanks for registering! Please click the button below to verify your email address:</p>
                <div style="text-align: center; margin: 30px 0;">
                    <a href="' .
    $safeVerifyUrl .
    '" style="display: inline-block; background: linear-gradient(135deg, #667eea 0%, #764ba2 100%); color: white; padding: 15px 40px; border-radius: 8px; text-decoration: none; font-weight: bold; font-size: 16px;">Verify Email</a>
                </div>
                <p style="color: #999; font-size: 12px;">Or copy this link: <br><a href="' .
    $safeVerifyUrl .
    '" style="color: #667eea; word-break: break-all;">' .
    $safeVerifyUrl .
    '</a></p>
                <hr style="border: none; border-top: 1px solid #eee; margin: 20px 0;">
                <p style="color: #999; font-size: 11px; text-align: center;">This link expires in 24 hours. If you didn\'t create an account, ignore this email.</p>
            </div>
        </div>
    </body>
    </html>';
  $htmlBody =
    preg_replace(
      '~<h1 style="color: white; margin: 0; font-size: 24px;">.*?Verify Your Email</h1>~',
      '<h1 style="color: white; margin: 0; font-size: 24px;">Verify Your Email</h1>',
      $htmlBody,
      1,
    ) ?? $htmlBody;

  return vonSendMail($to, $subject, $htmlBody);
}
