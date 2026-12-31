<?php

require_once __DIR__ . '/../core/DataBoundary.php';
require_once __DIR__ . '/../core/RelatedPostIndex.php';
/**
 * VonCMS - Database Import API
 * Imports SQL file to database
 */

require_once __DIR__ . '/../security.php';
require_once __DIR__ . '/public_cache_helper.php';
require_once __DIR__ . '/publication_time_helper.php';
require_once __DIR__ . '/schema_repair_helper.php';
sendApiHeaders('POST, OPTIONS');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
  exit(0);
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
  ResponseHelper::sendError('Method Not Allowed', 405);
}

if (file_exists(__DIR__ . '/../von_config.php')) {
  require_once __DIR__ . '/../von_config.php';
}

// Check if database connection exists
if (!isset($pdo)) {
  ResponseHelper::sendError('Database not configured', 503);
}

// Enforce Security
SessionManager::requireValidSession();
CSRFProtection::requireToken();

// Owner-only: database imports can overwrite the whole CMS state.
SessionManager::requirePrimaryAdmin();
require_once __DIR__ . '/../core/DatabaseBackup.php';
require_once __DIR__ . '/../core/media-storage/MediaOffloadService.php';

// Check for uploaded file
$file = $_FILES['sqlfile'] ?? null;
if (
  !is_array($file) ||
  ($file['error'] ?? null) !== UPLOAD_ERR_OK ||
  !is_string($file['name'] ?? null) ||
  !is_string($file['tmp_name'] ?? null) ||
  !is_int($file['size'] ?? null)
) {
  ResponseHelper::sendError('No SQL file uploaded', 400);
}

// Validate file type
$ext = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
if ($ext !== 'sql') {
  ResponseHelper::sendError('Only .sql files allowed', 400);
}

// Max 50MB
if ($file['size'] > 50 * 1024 * 1024) {
  ResponseHelper::sendError('File too large (max 50MB)', 400);
}

// Increase limits for large imports without leaving the request unbounded forever.
if (function_exists('set_time_limit')) {
  set_time_limit(300);
}
ini_set('memory_limit', '512M'); // Increase memory

function getImportMysqlBufferedQueryAttribute(): ?int
{
  if (defined('Pdo\\Mysql::ATTR_USE_BUFFERED_QUERY')) {
    return constant('Pdo\\Mysql::ATTR_USE_BUFFERED_QUERY');
  }

  if (defined('PDO::MYSQL_ATTR_USE_BUFFERED_QUERY')) {
    return constant('PDO::MYSQL_ATTR_USE_BUFFERED_QUERY');
  }

  return null;
}

/** Reject connection dialects that disagree with the backup parser's quote rules. */
function requireCompatibleImportSqlMode(PDO $pdo): void
{
  try {
    $statement = $pdo->query('SELECT @@SESSION.sql_mode');
    $mode = $statement ? $statement->fetchColumn() : false;
  } catch (Throwable $error) {
    ResponseHelper::sendError('Cannot verify the SQL restore mode. No data was imported.', 503);
  }

  if (!is_string($mode)) {
    ResponseHelper::sendError('Cannot verify the SQL restore mode. No data was imported.', 503);
  }
  $modes = array_map('trim', explode(',', strtoupper($mode)));
  if (array_intersect(['NO_BACKSLASH_ESCAPES', 'ANSI_QUOTES'], $modes) !== []) {
    ResponseHelper::sendError(
      'This SQL mode is incompatible with the VonCMS backup parser (NO_BACKSLASH_ESCAPES or ANSI_QUOTES). Restore trusted backups using a matching database tool instead. No data was imported.',
      409,
    );
  }
}

function quoteImportBackupMysqlIdentifier(string $identifier): string
{
  return '`' . str_replace('`', '``', $identifier) . '`';
}

function sanitizeImportBackupCommentLabel(string $value): string
{
  return preg_replace('/[\x00-\x1F\x7F]+/', ' ', $value) ?? '';
}

/**
 * @param string $statement
 * @return string
 */
function stripLeadingSqlComments($statement)
{
  // Strip ordinary comments everywhere, but reject MySQL/MariaDB executable comments.
  // Quoted content is copied literally, including comment-looking article text.
  $sql = (string) $statement;
  $result = '';
  $quote = null;
  $length = strlen($sql);
  for ($i = 0; $i < $length; $i++) {
    $char = $sql[$i];
    $next = $sql[$i + 1] ?? '';
    if ($quote !== null) {
      $result .= $char;
      if ($char === '\\' && $quote !== '`' && $i + 1 < $length) {
        $result .= $sql[++$i];
      } elseif ($char === $quote) {
        if ($next === $quote) {
          $result .= $sql[++$i];
        } else {
          $quote = null;
        }
      }
      continue;
    }
    if (in_array($char, ["'", '"', '`'], true)) {
      $quote = $char;
      $result .= $char;
      continue;
    }
    if ($char === '/' && $next === '*') {
      if (preg_match('/^\/\*(?:!|\+|M!)/i', substr($sql, $i, 5))) {
        throw new RuntimeException('Executable SQL comments and optimizer hints are not allowed.');
      }
      $end = strpos($sql, '*/', $i + 2);
      if ($end === false) {
        throw new RuntimeException('Unterminated SQL comment.');
      }
      $result .= ' ';
      $i = $end + 1;
      continue;
    }
    if (
      $char === '#' ||
      ($char === '-' && $next === '-' && (!isset($sql[$i + 2]) || ctype_space($sql[$i + 2])))
    ) {
      while ($i < $length && $sql[$i] !== "\n" && $sql[$i] !== "\r") {
        $i++;
      }
      $result .= ' ';
      continue;
    }
    if ($char === ';') {
      throw new RuntimeException('Only a single SQL statement is allowed.');
    }
    $result .= $char;
  }
  if ($quote !== null) {
    throw new RuntimeException('Unterminated SQL value or identifier.');
  }
  return trim($result);
}

/** Mask quoted literals/identifiers for structural checks, never for execution. */
function maskImportSqlQuotes(string $statement): string
{
  // Scan in linear time: repeated PCRE alternatives exhaust JIT stack on normal long articles.
  $result = '';
  $length = strlen($statement);
  for ($i = 0; $i < $length; $i++) {
    $quote = $statement[$i];
    if (!in_array($quote, ["'", '"', '`'], true)) {
      $result .= $quote;
      continue;
    }
    $result .= $quote === '`' ? 'quoted_identifier' : '0';
    $closed = false;
    $i++;
    while ($i < $length) {
      if ($statement[$i] === '\\' && $quote !== '`') {
        $i++;
      } elseif ($statement[$i] === $quote) {
        if (($statement[$i + 1] ?? '') === $quote) {
          $i++;
        } else {
          $closed = true;
          break;
        }
      }
      $i++;
    }
    if (!$closed) {
      throw new RuntimeException('Unterminated SQL value or identifier.');
    }
  }
  return $result;
}

/**
 * @param string $line
 * @param int $index
 * @return bool
 */
function isSqlQuoteEscaped($line, $index)
{
  $slashes = 0;
  for ($i = $index - 1; $i >= 0; $i--) {
    if ($line[$i] !== '\\') {
      break;
    }
    $slashes++;
  }

  return $slashes % 2 === 1;
}

/**
 * @param string $path
 * @return Generator<int, string, void, void>
 */
function iterateSqlStatementsFromFile($path)
{
  $handle = fopen($path, 'rb');
  if (!$handle) {
    throw new Exception('Could not read uploaded SQL file.');
  }

  $buffer = '';
  $inSingleQuote = false;
  $inDoubleQuote = false;
  $inBacktick = false;
  $inLineComment = false;
  $inBlockComment = false;

  try {
    while (($line = fgets($handle)) !== false) {
      $length = strlen($line);
      for ($i = 0; $i < $length; $i++) {
        $char = $line[$i];
        $next = $i + 1 < $length ? $line[$i + 1] : null;
        $third = $i + 2 < $length ? $line[$i + 2] : null;

        if ($inLineComment) {
          $buffer .= $char;
          if ($char === "\n") {
            $inLineComment = false;
          }
          continue;
        }

        if ($inBlockComment) {
          $buffer .= $char;
          if ($char === '*' && $next === '/') {
            $buffer .= $next;
            $i++;
            $inBlockComment = false;
          }
          continue;
        }

        if (!$inSingleQuote && !$inDoubleQuote && !$inBacktick) {
          if ($char === '-' && $next === '-' && ($third === null || ctype_space($third))) {
            $buffer .= $char . $next;
            $i++;
            $inLineComment = true;
            continue;
          }

          if ($char === '#') {
            $buffer .= $char;
            $inLineComment = true;
            continue;
          }

          if ($char === '/' && $next === '*') {
            $buffer .= $char . $next;
            $i++;
            $inBlockComment = true;
            continue;
          }
        }

        if ($char === "'" && !$inDoubleQuote && !$inBacktick) {
          $buffer .= $char;
          if ($inSingleQuote) {
            // An escaped quote is content; only an unescaped pair is a doubled quote.
            if (isSqlQuoteEscaped($line, $i)) {
              continue;
            }
            if ($next === "'") {
              $buffer .= $next;
              $i++;
              continue;
            }
            $inSingleQuote = false;
          } else {
            $inSingleQuote = true;
          }
          continue;
        }

        if ($char === '"' && !$inSingleQuote && !$inBacktick) {
          $buffer .= $char;
          if ($inDoubleQuote) {
            if (isSqlQuoteEscaped($line, $i)) {
              continue;
            }
            if ($next === '"') {
              $buffer .= $next;
              $i++;
              continue;
            }
            $inDoubleQuote = false;
          } else {
            $inDoubleQuote = true;
          }
          continue;
        }

        if ($char === '`' && !$inSingleQuote && !$inDoubleQuote) {
          $buffer .= $char;
          $inBacktick = !$inBacktick;
          continue;
        }

        if ($char === ';' && !$inSingleQuote && !$inDoubleQuote && !$inBacktick) {
          $statement = trim($buffer);
          if ($statement !== '') {
            yield $statement;
          }
          $buffer = '';
          continue;
        }

        $buffer .= $char;
      }

      if ($inLineComment) {
        $inLineComment = false;
      }
    }

    if (!feof($handle)) {
      throw new Exception('Failed while reading the uploaded SQL file.');
    }

    $statement = trim($buffer);
    if ($statement !== '') {
      yield $statement;
    }
  } finally {
    fclose($handle);
  }
}

/**
 * @param string $statement
 * @return string
 */
function getAllowedImportStatementType($statement)
{
  $statement = stripLeadingSqlComments($statement);
  $structure = maskImportSqlQuotes($statement);

  $identifier = '(?:`(?:``|[^`])+`|[a-zA-Z0-9_$]+)';
  $columnList = $identifier . '(?:\s*,\s*' . $identifier . ')*';
  // ENGINE is a table/partition option, not an unquoted column named "engine".
  $options = $structure;
  if (preg_match('/^CREATE\s+TABLE\b/i', $structure)) {
    $open = strpos($structure, '(');
    if ($open !== false) {
      $depth = 0;
      for ($i = $open, $length = strlen($structure); $i < $length; $i++) {
        if ($structure[$i] === '(') {
          $depth++;
        } elseif ($structure[$i] === ')' && --$depth === 0) {
          $options = substr($structure, $i + 1);
          break;
        }
      }
    }
  }
  preg_match_all('/\bENGINE\s*(?:=\s*)?(\w+)/i', $options, $engines);
  $unsupportedEngines = array_diff(array_map('strtolower', $engines[1]), [
    'innodb',
    'myisam',
    'memory',
    'aria',
  ]);

  if (preg_match('/^DROP\s+TABLE\s+IF\s+EXISTS\s+' . $identifier . '\s*$/is', $statement)) {
    return 'drop_table';
  }

  if (
    preg_match(
      '/^CREATE\s+TABLE\s+(?:IF\s+NOT\s+EXISTS\s+)?' . $identifier . '\s*\(/is',
      $statement,
    ) &&
    !preg_match(
      '/\b(?:SELECT|DATA\s+DIRECTORY|INDEX\s+DIRECTORY|TABLESPACE|CONNECTION|FILE_NAME|UNION|ENGINE_ATTRIBUTE|SECONDARY_ENGINE(?:_ATTRIBUTE)?)\b/i',
      $structure,
    ) &&
    !preg_match('/\bREFERENCES\s+\w+\s*\./i', $structure) &&
    $unsupportedEngines === []
  ) {
    return 'create_table';
  }

  $value = '(?:NULL|[-+]?(?:\d+(?:\.\d*)?|\.\d+)(?:e[-+]?\d+)?)';
  $tuple = '\(\s*' . $value . '(?:\s*,\s*' . $value . ')*\s*\)';
  if (
    preg_match(
      '/^INSERT\s+INTO\s+' .
        $identifier .
        '\s*\(\s*' .
        $columnList .
        '\s*\)\s+VALUES\s*' .
        $tuple .
        '(?:\s*,\s*' .
        $tuple .
        ')*\s*$/is',
      $structure,
    )
  ) {
    return 'insert';
  }

  if (preg_match('/^SET\s+(?:SESSION\s+)?FOREIGN_KEY_CHECKS\s*=\s*[01]\s*$/i', $statement)) {
    return 'set_foreign_keys';
  }

  return '';
}

/** @return list<string> Quoted SQL is opaque; commas inside types/expressions are not separators. */
function getImportCreateDefinitions(string $statement): array
{
  if (
    !preg_match(
      '/^CREATE\s+TABLE\s+(?:IF\s+NOT\s+EXISTS\s+)?(?:`(?:``|[^`])+`|[a-zA-Z0-9_$]+)\s*\(/i',
      $statement,
      $prefix,
    )
  ) {
    throw new RuntimeException('Invalid backup table definition.');
  }
  $offset = strlen($prefix[0]) - 1;
  $definitions = [];
  $start = $offset + 1;
  $depth = 1;
  $quote = null;
  $length = strlen($statement);
  for ($i = $start; $i < $length; $i++) {
    $char = $statement[$i];
    if ($quote !== null) {
      if ($char === '\\' && $quote !== '`') {
        $i++;
      } elseif ($char === $quote) {
        if (($statement[$i + 1] ?? '') === $quote) {
          $i++;
        } else {
          $quote = null;
        }
      }
      continue;
    }
    if (in_array($char, ["'", '"', '`'], true)) {
      $quote = $char;
    } elseif ($char === '(') {
      $depth++;
    } elseif ($char === ')') {
      if (--$depth === 0) {
        $definitions[] = trim(substr($statement, $start, $i - $start));
        return $definitions;
      }
    } elseif ($char === ',' && $depth === 1) {
      $definitions[] = trim(substr($statement, $start, $i - $start));
      $start = $i + 1;
    }
  }
  throw new RuntimeException('Incomplete backup table definition.');
}

function decodeImportIdentifier(string $identifier): string
{
  return strtolower(
    $identifier[0] === '`' ? str_replace('``', '`', substr($identifier, 1, -1)) : $identifier,
  );
}

/** Generated columns are never valid stored INSERT values.
 * @param iterable<string> $statements
 * @return array<string, list<string>>
 */
function getImportGeneratedColumns(iterable $statements): array
{
  $tables = [];
  $identifier = '(?:`(?:``|[^`])+`|[a-zA-Z0-9_$]+)';
  foreach ($statements as $rawStatement) {
    $statement = stripLeadingSqlComments($rawStatement);
    if (
      !preg_match(
        '/^CREATE\s+TABLE\s+(?:IF\s+NOT\s+EXISTS\s+)?(' . $identifier . ')/i',
        $statement,
        $table,
      )
    ) {
      continue;
    }
    $columns = [];
    foreach (getImportCreateDefinitions($statement) as $definition) {
      if (!preg_match('/^(' . $identifier . ')\s+(.+)$/s', $definition, $column)) {
        continue;
      }
      $structure = maskImportSqlQuotes($column[2]);
      $topLevel = '';
      $depth = 0;
      for ($i = 0, $length = strlen($structure); $i < $length; $i++) {
        $char = $structure[$i];
        if ($char === '(') {
          $depth++;
        } elseif ($char === ')') {
          $depth--;
        } elseif ($depth === 0) {
          $topLevel .= $char;
        }
      }
      if (preg_match('/\bAS\b/i', $topLevel)) {
        $columns[] = decodeImportIdentifier($column[1]);
      }
    }
    $name = decodeImportIdentifier($table[1]);
    $tables[$name] = array_values(array_unique(array_merge($tables[$name] ?? [], $columns)));
  }
  return $tables;
}

/** Reject legacy generated-value dumps before DROP/CREATE can implicitly commit.
 * @param array<string, list<string>> $generatedColumns
 */
function requireImportWritableColumns(string $statement, array $generatedColumns): void
{
  $identifier = '(?:`(?:``|[^`])+`|[a-zA-Z0-9_$]+)';
  if (
    !preg_match(
      '/^INSERT\s+INTO\s+(' .
        $identifier .
        ')\s*\(\s*(' .
        $identifier .
        '(?:\s*,\s*' .
        $identifier .
        ')*)\s*\)/is',
      $statement,
      $insert,
    )
  ) {
    return;
  }
  $generated = $generatedColumns[decodeImportIdentifier($insert[1])] ?? [];
  preg_match_all('/' . $identifier . '/', $insert[2], $columns);
  foreach ($columns[0] as $column) {
    if (in_array(decodeImportIdentifier($column), $generated, true)) {
      throw new RuntimeException(
        'This legacy backup inserts generated column values. No data was imported. Generate a new backup or correct the trusted SQL before restoring.',
      );
    }
  }
}

/**
 * @param string $statement
 * @return string
 */
function getImportTableName($statement)
{
  if (
    preg_match(
      '/^(?:DROP\s+TABLE\s+(?:IF\s+EXISTS\s+)?|CREATE\s+TABLE\s+(?:IF\s+NOT\s+EXISTS\s+)?)(`[^`]+`|[^\s(]+)/i',
      trim($statement),
      $matches,
    )
  ) {
    return trim($matches[1], "` \t\n\r\0\x0B");
  }

  return '';
}

/**
 * @param iterable<string> $statements
 * @return array{count: int, statements: array<int, string>, tables: array<int, string>}
 */
function detectDestructiveImportStatements($statements)
{
  $summary = [
    'count' => 0,
    'statements' => [],
    'tables' => [],
  ];

  foreach ($statements as $rawStatement) {
    $statement = stripLeadingSqlComments($rawStatement);
    if (empty($statement)) {
      continue;
    }

    $statementType = getAllowedImportStatementType($statement);
    if ($statementType !== 'drop_table' && $statementType !== 'create_table') {
      continue;
    }

    $verb = $statementType === 'drop_table' ? 'DROP' : 'CREATE';
    $table = getImportTableName($statement);
    $summary['count']++;
    $summary['statements'][] = $verb . ($table !== '' ? ' ' . $table : '');
    if ($table !== '') {
      $summary['tables'][] = $table;
    }
  }

  $summary['tables'] = array_values(array_unique($summary['tables']));
  $summary['statements'] = array_slice($summary['statements'], 0, 20);

  return $summary;
}

/**
 * @param string $backupDir
 * @param string $currentPath
 * @param int $maxFiles
 * @param int $maxAgeDays
 * @return void
 */
function prunePreImportSafetyBackups($backupDir, $currentPath, $maxFiles = 5, $maxAgeDays = 30)
{
  $files = glob($backupDir . '/pre_import_*.sql');
  if (!is_array($files)) {
    return;
  }

  usort($files, function ($left, $right) use ($currentPath) {
    if ($left === $currentPath) {
      return -1;
    }
    if ($right === $currentPath) {
      return 1;
    }
    return (filemtime($right) ?: 0) <=> (filemtime($left) ?: 0);
  });

  $cutoff = time() - $maxAgeDays * 86400;
  foreach ($files as $index => $backupPath) {
    if ($backupPath === $currentPath) {
      continue;
    }

    $modifiedAt = filemtime($backupPath) ?: 0;
    if ($index >= $maxFiles || $modifiedAt < $cutoff) {
      @unlink($backupPath);
    }
  }
}

/**
 * @param resource $handle
 * @param string $data
 * @param callable|null $writer
 * @return int
 */
function writePreImportSafetyBackupData($handle, $data, $writer = null)
{
  $length = strlen($data);
  $offset = 0;

  while ($offset < $length) {
    $chunk = substr($data, $offset);
    $written = $writer ? $writer($handle, $chunk) : fwrite($handle, $chunk);
    if (!is_int($written) || $written < 1 || $written > strlen($chunk)) {
      throw new RuntimeException('Could not complete the pre-import safety backup write.');
    }
    $offset += $written;
  }

  return $offset;
}

/**
 * @param PDO $pdo
 * @return array{filename: string, relativePath: string}
 */
function createPreImportSafetyBackup($pdo)
{
  $backupDir = __DIR__ . '/../data/backups';
  if (!is_dir($backupDir) && !mkdir($backupDir, 0755, true) && !is_dir($backupDir)) {
    throw new Exception('Could not create pre-import safety backup directory.');
  }

  $htaccessPath = $backupDir . '/.htaccess';
  if (!file_exists($htaccessPath)) {
    $protectionWritten = file_put_contents(
      $htaccessPath,
      "<IfModule !mod_authz_core.c>\n  Deny from all\n</IfModule>\n<IfModule mod_authz_core.c>\n  Require all denied\n</IfModule>\nOptions -Indexes\n",
    );
    if ($protectionWritten === false) {
      throw new Exception('Could not protect the pre-import safety backup directory.');
    }
  }

  $filename = 'pre_import_' . date('Y-m-d_His') . '_' . bin2hex(random_bytes(4)) . '.sql';
  $path = $backupDir . '/' . $filename;
  $handle = fopen($path, 'wb');

  if (!$handle) {
    throw new Exception('Could not create pre-import safety backup file.');
  }

  try {
    writePreImportSafetyBackupData($handle, "-- VonCMS Pre-Import Safety Backup\n");
    writePreImportSafetyBackupData($handle, '-- Generated: ' . date('Y-m-d H:i:s') . "\n");
    writePreImportSafetyBackupData(
      $handle,
      "-- Reason: destructive Database Manager import confirmation\n",
    );
    writePreImportSafetyBackupData(
      $handle,
      "-- --------------------------------------------------------\n\n",
    );
    writePreImportSafetyBackupData($handle, "SET FOREIGN_KEY_CHECKS=0;\n\n");

    $bufferedQueryAttribute = getImportMysqlBufferedQueryAttribute();
    $restoreBufferedQueries = $bufferedQueryAttribute !== null;
    $previousBufferedQueryMode = true;

    if ($restoreBufferedQueries) {
      $previousBufferedQueryMode = $pdo->getAttribute($bufferedQueryAttribute);
      $pdo->setAttribute($bufferedQueryAttribute, false);
    }

    try {
      $tables = DataBoundary::column(
        DataBoundary::statement($pdo->query('SHOW TABLES'))->fetchAll(PDO::FETCH_COLUMN),
      );
      foreach ($tables as $table) {
        $table = (string) $table;
        if (RelatedPostIndex::isDerivedTable($table)) {
          continue;
        }
        $quotedTable = quoteImportBackupMysqlIdentifier($table);
        $tableLabel = sanitizeImportBackupCommentLabel($table);
        $createStmt = DataBoundary::statement($pdo->query("SHOW CREATE TABLE {$quotedTable}"));
        $createRow = DataBoundary::row($createStmt->fetch(PDO::FETCH_ASSOC));
        $createStmt->closeCursor();
        if (!$createRow || !is_string($createRow['Create Table'] ?? null)) {
          throw new RuntimeException('Cannot verify table definition for the safety backup.');
        }

        writePreImportSafetyBackupData($handle, "-- \n");
        writePreImportSafetyBackupData($handle, "-- Table structure: {$tableLabel}\n");
        writePreImportSafetyBackupData($handle, "-- \n");
        writePreImportSafetyBackupData($handle, "DROP TABLE IF EXISTS {$quotedTable};\n");
        writePreImportSafetyBackupData($handle, $createRow['Create Table'] . ";\n\n");

        $columns = VonCMSDatabaseBackup::writableColumns($pdo, $table);
        $quotedColumns = array_map('quoteImportBackupMysqlIdentifier', $columns);
        $columnList = implode(', ', $quotedColumns);
        $stmt = DataBoundary::statement($pdo->query("SELECT {$columnList} FROM {$quotedTable}"));
        while ($row = DataBoundary::row($stmt->fetch(PDO::FETCH_ASSOC))) {
          $values = [];
          foreach ($row as $value) {
            $values[] = $value === null ? 'NULL' : $pdo->quote((string) $value);
          }

          writePreImportSafetyBackupData(
            $handle,
            "INSERT INTO {$quotedTable} (" .
              implode(', ', $quotedColumns) .
              ') VALUES (' .
              implode(', ', $values) .
              ");\n",
          );
        }
        $stmt->closeCursor();
        writePreImportSafetyBackupData($handle, "\n");
      }
    } finally {
      if ($restoreBufferedQueries) {
        $pdo->setAttribute($bufferedQueryAttribute, $previousBufferedQueryMode);
      }
    }

    writePreImportSafetyBackupData($handle, "SET FOREIGN_KEY_CHECKS=1;\n");
    writePreImportSafetyBackupData($handle, "-- End of pre-import safety backup\n");

    if (!fflush($handle)) {
      throw new RuntimeException('Could not flush the pre-import safety backup file.');
    }

    $expectedFileSize = ftell($handle);
    if (!is_int($expectedFileSize) || $expectedFileSize < 1) {
      throw new RuntimeException('Could not verify the pre-import safety backup size.');
    }

    $closed = fclose($handle);
    $handle = null;
    if (!$closed) {
      throw new RuntimeException('Could not close the pre-import safety backup file.');
    }

    clearstatcache(true, $path);
    $savedFileSize = filesize($path);
    if (!is_int($savedFileSize) || $savedFileSize !== $expectedFileSize) {
      throw new RuntimeException('Pre-import safety backup size verification failed.');
    }
  } catch (Throwable $e) {
    if (is_resource($handle)) {
      @fclose($handle);
    }
    @unlink($path);
    throw $e;
  }

  @chmod($path, 0600);
  prunePreImportSafetyBackups($backupDir, $path);

  return [
    'filename' => $filename,
    'relativePath' => 'public/data/backups/' . $filename,
  ];
}

/**
 * @param PDO $pdo
 * @return void
 */
function safeRollbackImport($pdo)
{
  if ($pdo->inTransaction()) {
    $pdo->rollBack();
  }
}

// Reject before backup, preflight or import cleanup can have any side effect.
requireCompatibleImportSqlMode($pdo);

try {
  if (($file['size'] ?? 0) <= 0) {
    ResponseHelper::sendError('Empty SQL file', 400);
  }

  $executed = 0;
  $safetyBackup = null;
  $hasExecutableStatements = false;
  $generatedColumns = getImportGeneratedColumns(iterateSqlStatementsFromFile($file['tmp_name']));

  foreach (iterateSqlStatementsFromFile($file['tmp_name']) as $rawStatement) {
    $statement = stripLeadingSqlComments($rawStatement);
    if (empty($statement)) {
      continue;
    }

    $hasExecutableStatements = true;
    if (getAllowedImportStatementType($statement) === '') {
      ResponseHelper::sendError(
        'Only unqualified DROP TABLE IF EXISTS, CREATE TABLE, INSERT INTO, and SET FOREIGN_KEY_CHECKS statements from a VonCMS backup are allowed.',
        403,
      );
    }
    requireImportWritableColumns($statement, $generatedColumns);
  }

  if (!$hasExecutableStatements) {
    ResponseHelper::sendError('Empty SQL file', 400);
  }

  $destructiveSummary = detectDestructiveImportStatements(
    iterateSqlStatementsFromFile($file['tmp_name']),
  );
  $confirmedDestructiveImport =
    isset($_POST['confirm_destructive_import']) && $_POST['confirm_destructive_import'] === 'yes';

  if ($destructiveSummary['count'] > 0 && !$confirmedDestructiveImport) {
    echo json_encode([
      'success' => false,
      'requiresConfirmation' => true,
      'message' =>
        'This SQL contains DROP/CREATE statements and may overwrite the current database.',
      'destructiveStatements' => $destructiveSummary['statements'],
      'destructiveTables' => $destructiveSummary['tables'],
    ]);
    exit();
  }

  if ($destructiveSummary['count'] > 0) {
    $safetyBackup = createPreImportSafetyBackup($pdo);
    voncms_clear_publication_capability_marker();
    // Also discard probes made during DDL, including a partially failed or exited restore.
    register_shutdown_function(static function (): void {
      try {
        voncms_clear_display_name_cache();
      } catch (Throwable $error) {
        error_log('VonCMS SQL restore: optional schema read cache could not be cleared.');
      }
    });
  }

  $archiveRepairRequired = RelatedPostIndex::isConfigured();
  // Remote images stay visible after a restore, also a partial one. Nothing is sent or deleted
  // until the Primary Admin confirms the storage again.
  register_shutdown_function(static function () use ($pdo): void {
    try {
      VonCmsMediaOffloadConfig::disconnect($pdo);
      VonCmsMediaOffloadService::relink($pdo);
    } catch (Throwable $error) {
      error_log('VonCMS SQL restore: remote media records need Database Repair.');
    }
  });
  $archiveRestoreGuard = RelatedPostIndex::beforeRestore($pdo);
  register_shutdown_function(static function () use ($archiveRestoreGuard): void {
    RelatedPostIndex::afterRestore($archiveRestoreGuard);
  });
  // Transaction protects against partial imports for DML statements (INSERT, SET).
  // Note: MySQL/MariaDB DDL statements (DROP, CREATE) cause implicit commits,
  // so a truncated or interrupted import may still leave the database partially restored.
  $pdo->beginTransaction();

  // Disable foreign key checks during import
  $pdo->exec('SET FOREIGN_KEY_CHECKS=0');

  foreach (iterateSqlStatementsFromFile($file['tmp_name']) as $rawStatement) {
    $statement = stripLeadingSqlComments($rawStatement);

    if (empty($statement)) {
      continue;
    }

    if (getAllowedImportStatementType($statement) === '') {
      safeRollbackImport($pdo);
      $pdo->exec('SET FOREIGN_KEY_CHECKS=1');
      ResponseHelper::sendError(
        'Only unqualified DROP TABLE IF EXISTS, CREATE TABLE, INSERT INTO, and SET FOREIGN_KEY_CHECKS statements from a VonCMS backup are allowed.',
        403,
      );
    }

    try {
      $pdo->exec($statement);
      $executed++;
    } catch (Exception $e) {
      safeRollbackImport($pdo);
      $pdo->exec('SET FOREIGN_KEY_CHECKS=1');
      ResponseHelper::sendError($e);
    }
  }

  // Re-enable foreign key checks and commit
  $pdo->exec('SET FOREIGN_KEY_CHECKS=1');
  if ($pdo->inTransaction()) {
    $pdo->commit();
  }
  $remoteNotice =
    VonCmsMediaOffloadConfig::tableExists($pdo) && VonCmsMediaOffloadConfig::read($pdo) !== null
      ? ' Remote image storage is paused. Confirm it in Settings > Media > Storage.'
      : '';
  $repairRequired = false;
  if ($destructiveSummary['count'] > 0) {
    try {
      if (
        voncms_schema_missing_columns($pdo, 'posts', ['published_at']) === [] &&
        voncms_schema_missing_columns($pdo, 'pages', ['published_at']) === []
      ) {
        voncms_mark_publication_columns_ready(
          voncms_schema_listing_capabilities($pdo),
          voncms_schema_has_capability($pdo, 'post_daily_views'),
        );
      } else {
        $repairRequired = true;
      }
    } catch (Throwable $capabilityError) {
      $repairRequired = true;
      error_log('VonCMS SQL restore: publication capability refresh requires Database Repair.');
    }
  }
  voncms_public_cache_clear();

  echo json_encode([
    'success' => true,
    'message' => "Import complete. Executed $executed statements." . $remoteNotice,
    'executed' => $executed,
    'safetyBackup' => $safetyBackup,
    'repairRequired' => $repairRequired,
    'archiveRepairRequired' => $archiveRepairRequired,
  ]);
} catch (Exception $e) {
  // Always re-enable FK checks even if something unexpected fails
  try {
    $pdo->exec('SET FOREIGN_KEY_CHECKS=1');
  } catch (Throwable $ignored) {
  }
  ResponseHelper::sendError($e);
}
