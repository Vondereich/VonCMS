<?php

declare(strict_types=1);
// A removed or replaced SMTP password must not come back from an older settings row. Runs the real
// mail loader and Repair step on SQLite, or on a disposable MySQL server when
// VONCMS_TEST_MYSQL_DSN is set (root without a password; a random schema is created and dropped).
$root = dirname(__DIR__, 2);
$checks = 0;
function smtpCheck(bool $condition, string $description): void
{
  global $checks;
  $checks++;
  if (!$condition) {
    throw new RuntimeException($description);
  }
}
final class SmtpRowsStatement extends PDOStatement
{
  public function rowCount(): int
  {
    return str_contains($this->queryString, 'sqlite_master') ? 1 : parent::rowCount();
  }
}
final class SmtpRowsPdo extends PDO
{
  public function query(string $query, ?int $mode = null, mixed ...$args): PDOStatement|false
  {
    if (
      $query === "SHOW TABLES LIKE 'settings'" &&
      $this->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite'
    ) {
      $query = "SELECT name FROM sqlite_master WHERE name='settings'";
    }
    return parent::query($query, $mode, ...$args);
  }
}

$dsn = (string) getenv('VONCMS_TEST_MYSQL_DSN');
$schema = 'voncms_smtp_' . bin2hex(random_bytes(6));
$options = [PDO::ATTR_STATEMENT_CLASS => [SmtpRowsStatement::class]];
$pdo =
  $dsn === ''
    ? new SmtpRowsPdo('sqlite::memory:', null, null, $options)
    : new SmtpRowsPdo($dsn, 'root', '', $options);
$folder = sys_get_temp_dir() . '/voncms-smtp-rows-' . bin2hex(random_bytes(6));
$copies = ['api/mail_helper.php', 'core/DataBoundary.php'];
try {
  mkdir($folder . '/api', 0777, true);
  mkdir($folder . '/core');
  foreach ($copies as $file) {
    copy($root . '/public/' . $file, $folder . '/' . $file);
  }
  file_put_contents($folder . '/von_config.php', '<?php');
  require_once $folder . '/api/mail_helper.php';
  if ($dsn !== '') {
    $pdo->exec("CREATE DATABASE $schema CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    $pdo->exec("USE $schema");
  }
  $pdo->exec(
    $dsn === ''
      ? 'CREATE TABLE settings(id INTEGER PRIMARY KEY,setting_group TEXT,setting_key TEXT,setting_value TEXT,UNIQUE(setting_group,setting_key))'
      : 'CREATE TABLE settings(id INT AUTO_INCREMENT PRIMARY KEY,setting_group VARCHAR(50) NOT NULL,setting_key VARCHAR(100) NOT NULL,setting_value LONGTEXT,UNIQUE KEY(setting_group,setting_key))',
  );
  $current = ['smtp', 'smtpPass'];
  $old = ['smtp', 'smtp_pass'];
  $older = ['general', 'smtp_pass'];
  $save = static function (array $rows) use ($pdo): void {
    $pdo->exec('DELETE FROM settings');
    $insert = $pdo->prepare(
      'INSERT INTO settings(setting_group,setting_key,setting_value) VALUES(?,?,?)',
    );
    foreach ($rows as [$name, $value]) {
      $insert->execute([...$name, $value]);
    }
  };
  $stored = static fn(): array => $pdo
    ->query(
      'SELECT setting_group,setting_key,setting_value FROM settings ORDER BY setting_group,setting_key',
    )
    ->fetchAll(PDO::FETCH_NUM);
  $host = [['smtp', 'smtpHost'], 'mail.example.test'];
  $title = [['general', 'site_name'], 'QA'];
  foreach (
    [
      'removed' => [[[$current, ''], [$old, 'OLD']], ''],
      'removed, old row first' => [[[$old, 'OLD'], [$current, '']], ''],
      'replaced' => [[[$current, 'NEW'], [$old, 'OLD'], [$older, 'OLDER']], 'NEW'],
      'replaced, old rows first' => [[[$older, 'OLDER'], [$old, 'OLD'], [$current, 'NEW']], 'NEW'],
      'never saved again' => [[[$old, 'OLD']], 'OLD'],
      'two old rows' => [[[$old, 'OLD'], [$older, 'OLDER']], 'OLD'],
      'ordinary site' => [[[$current, 'NEW']], 'NEW'],
    ]
    as $case => [$rows, $expected]
  ) {
    $save([$host, $title, ...$rows]);
    $loaded = loadSmtpSettings();
    smtpCheck(
      ($loaded['smtpPass'] ?? null) === $expected &&
        ($loaded['smtpHost'] ?? null) === 'mail.example.test',
      $case . ': mail does not use the current password',
    );
    $moved = voncms_repair_old_smtp_rows($pdo);
    smtpCheck(
      $stored() === [
        ['general', 'site_name', 'QA'],
        ['smtp', 'smtpHost', 'mail.example.test'],
        ['smtp', 'smtpPass', $expected],
      ],
      $case . ': Repair left an old row or changed another setting: ' . json_encode($stored()),
    );
    smtpCheck(
      $moved === count(array_filter($rows, static fn(array $row): bool => $row[0] !== $current)),
      $case . ': Repair reported the wrong number of rows',
    );
    smtpCheck(voncms_repair_old_smtp_rows($pdo) === 0, $case . ': a second Repair changed rows');
    smtpCheck(loadSmtpSettings()['smtpPass'] === $expected, $case . ': Repair changed the mail');
  }
  $save([[['general', 'smtp_host'], 'old.example.test'], [['smtp', 'smtp_port'], '465']]);
  smtpCheck(
    loadSmtpSettings() === ['smtpHost' => 'old.example.test', 'smtpPort' => 465],
    'Other old SMTP rows stopped working',
  );
  echo 'PASS Old SMTP rows on ' .
    $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) .
    ": $checks checks; the current password wins even when empty, and Repair removes older copies.\n";
} finally {
  if ($dsn !== '') {
    $pdo->exec("DROP DATABASE IF EXISTS $schema");
  }
  foreach ([...$copies, 'von_config.php'] as $file) {
    is_file($folder . '/' . $file) && unlink($folder . '/' . $file);
  }
  foreach (['/api', '/core', ''] as $directory) {
    is_dir($folder . $directory) && rmdir($folder . $directory);
  }
}
