<?php

declare(strict_types=1);
// Install and Database Repair must keep comparing R2 paths letter by letter. The real repair code
// runs against a small copy of MySQL's catalogue, where converting a table resets its columns.
$root = dirname(__DIR__, 2);
require_once $root . '/public/api/schema_repair_helper.php';
$checks = 0;
function schemaCheck(bool $condition, string $description): void
{
  global $checks;
  $checks++;
  if (!$condition) {
    throw new RuntimeException($description);
  }
}
final class CataloguePdo extends PDO
{
  /** @var list<string> */
  public array $changes = [];

  public function exec(string $statement): int|false
  {
    if (!str_starts_with($statement, 'ALTER TABLE')) {
      return parent::exec($statement);
    }
    $this->changes[] = $statement;
    preg_match('/^ALTER TABLE `([a-z_]+)`/', $statement, $table);
    if (str_contains($statement, 'CONVERT TO CHARACTER SET utf8mb4')) {
      parent::exec(
        "UPDATE information_schema.TABLES SET TABLE_COLLATION='utf8mb4_0900_ai_ci' WHERE TABLE_NAME='{$table[1]}'",
      );
      parent::exec(
        "UPDATE information_schema.COLUMNS SET CHARACTER_SET_NAME='utf8mb4',COLLATION_NAME='utf8mb4_0900_ai_ci' WHERE TABLE_NAME='{$table[1]}'",
      );
      return 0;
    }
    $count = preg_match_all(
      '/MODIFY COLUMN `([a-z_]+)` VARCHAR\(\d+\) CHARACTER SET (\w+) COLLATE (\w+) NOT NULL/',
      $statement,
      $columns,
      PREG_SET_ORDER,
    );
    schemaCheck($count > 0, 'Unexpected change: ' . $statement);
    foreach ($columns as $column) {
      parent::exec(
        "UPDATE information_schema.COLUMNS SET CHARACTER_SET_NAME='{$column[2]}',COLLATION_NAME='{$column[3]}' WHERE TABLE_NAME='{$table[1]}' AND COLUMN_NAME='{$column[1]}'",
      );
    }
    return 0;
  }
}

$exact = voncms_schema_exact_text_columns()['media_offload_objects'];
schemaCheck(
  array_keys($exact) === ['logical_path', 'source_path', 'object_key', 'delivery_url'],
  'Every R2 path and key is compared exactly',
);
$install = (string) file_get_contents($root . '/public/install.sql');
schemaCheck(
  preg_match('/CREATE TABLE IF NOT EXISTS media_offload_objects[^;]+;/', $install, $installed) ===
    1,
  'Installed table',
);
foreach ([voncms_schema_runtime_table_sql()['media_offload_objects'], $installed[0]] as $sql) {
  foreach ($exact as $column => $type) {
    schemaCheck(
      preg_match(
        "/\\b{$column} " .
          preg_quote($type) .
          ' CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL/',
        $sql,
      ) === 1,
      "{$column} is created with an exact comparison",
    );
  }
}
foreach (voncms_schema_runtime_table_sql() as $table => $sql) {
  schemaCheck(
    preg_match('/CHARACTER SET (?!utf8mb4\b)/i', $sql) === 0,
    "Repair would convert {$table} and reset its comparisons",
  );
}

$scenario = static function (string $tableCollation, string $collation, int $rows) use (
  $exact,
): CataloguePdo {
  $pdo = new CataloguePdo('sqlite::memory:', null, null, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
  ]);
  $pdo->sqliteCreateFunction('DATABASE', static fn(): string => 'qa', 0);
  $pdo->exec("ATTACH ':memory:' AS information_schema");
  $pdo->exec(
    'CREATE TABLE information_schema.TABLES (TABLE_SCHEMA,TABLE_NAME,ENGINE,TABLE_COLLATION)',
  );
  $pdo->exec(
    'CREATE TABLE information_schema.COLUMNS (TABLE_SCHEMA,TABLE_NAME,COLUMN_NAME,CHARACTER_SET_NAME,COLLATION_NAME)',
  );
  $addTable = $pdo->prepare("INSERT INTO information_schema.TABLES VALUES ('qa',?,'InnoDB',?)");
  $addColumn = $pdo->prepare("INSERT INTO information_schema.COLUMNS VALUES ('qa',?,?,?,?)");
  foreach (array_keys(voncms_schema_runtime_table_sql()) as $table) {
    $own = $table === 'media_offload_objects';
    $addTable->execute([$table, $own ? $tableCollation : 'utf8mb4_0900_ai_ci']);
    $addColumn->execute([$table, 'state', 'utf8mb4', 'utf8mb4_0900_ai_ci']);
  }
  foreach (array_keys($exact) as $column) {
    $addColumn->execute(['media_offload_objects', $column, strtok($collation, '_'), $collation]);
  }
  $pdo->exec('CREATE TABLE media_offload_objects (id INTEGER)');
  for ($row = 0; $row < $rows; $row++) {
    $pdo->exec('INSERT INTO media_offload_objects VALUES (1)');
  }
  return $pdo;
};
foreach (
  [
    // table default, path comparison, rows, expected changes
    ['utf8mb4_0900_ai_ci', 'utf8mb4_bin', 1, 0],
    ['utf8mb4_0900_ai_ci', 'utf8mb4_0900_ai_ci', 1, 1],
    ['utf8mb4_unicode_ci', 'utf8mb4_unicode_ci', 1, 1],
    ['utf8mb4_0900_ai_ci', 'ascii_bin', 1, 1],
    ['latin1_swedish_ci', 'latin1_swedish_ci', 0, 3],
  ]
  as [$tableCollation, $collation, $rows, $expected]
) {
  $pdo = $scenario($tableCollation, $collation, $rows);
  $inexact = voncms_schema_inexact_columns($pdo, 'media_offload_objects');
  schemaCheck(
    count($inexact) === ($collation === 'utf8mb4_bin' ? 0 : 4),
    "The alert sees {$collation}",
  );
  voncms_schema_repair_runtime_storage($pdo);
  schemaCheck(
    voncms_schema_inexact_columns($pdo, 'media_offload_objects') === [],
    "Repair leaves {$collation} compared exactly",
  );
  schemaCheck(
    voncms_schema_table_storage_matches(voncms_schema_table_storage($pdo, 'media_offload_objects')),
    "Repair leaves {$collation} without storage drift",
  );
  schemaCheck(count($pdo->changes) === $expected, "Changes for {$collation}");
  voncms_schema_repair_runtime_storage($pdo);
  schemaCheck(count($pdo->changes) === $expected, "A second Repair changes nothing: {$collation}");
}
echo "PASS Media Offload Schema: {$checks} checks; R2 paths keep an exact comparison after install and Repair, also in populated tables. MySQL's catalogue is simulated.\n";
