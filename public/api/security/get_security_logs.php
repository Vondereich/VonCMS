<?php

require_once __DIR__ . '/../../core/DataBoundary.php';
/**
 * Get Security Logs API
 * Fetch logs for Admin Dashboard
 */

// 1. Load Security Layer FIRST
require_once __DIR__ . '/../../security.php';

// 2. Send Headers immediately
sendApiHeaders('GET, OPTIONS');

// 3. Exit for Preflight
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
  exit(0);
}

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
  http_response_code(405);
  echo json_encode(['success' => false, 'message' => 'Method Not Allowed']);
  exit();
}

// 4. Load Database Config LAST
if (file_exists(__DIR__ . '/../../von_config.php')) {
  require_once __DIR__ . '/../../von_config.php';
}

SessionManager::requireAdmin();
$pdo = DataBoundary::database($GLOBALS['pdo'] ?? null);
require_once __DIR__ . '/../../core/CmsClock.php';
voncms_apply_site_timezone($pdo);
if (session_status() === PHP_SESSION_ACTIVE) {
  session_write_close();
}

// Authorization is captured above; database work no longer holds the PHP session lock.

// Admin only access

function sanitizeSecurityCsvCell(mixed $value): string
{
  $text = (string) DataBoundary::scalar($value);
  if (preg_match('/^[\t\r\n]/', $text) || preg_match('/^[\x00-\x20]*[=+\-@]/', $text)) {
    return "'" . $text;
  }

  return $text;
}

try {
  // Pagination
  $page = min(1000000, max(1, isset($_GET['page']) ? DataBoundary::inputInt($_GET['page']) : 1));
  $limit = min(100, max(1, isset($_GET['limit']) ? DataBoundary::inputInt($_GET['limit']) : 20));
  $offset = ($page - 1) * $limit;

  // Filters
  $where = [];
  $params = [];

  if (isset($_GET['event_type']) && !empty($_GET['event_type'])) {
    $where[] = 'event_type = ?';
    $params[] = $_GET['event_type'];
  }

  if (isset($_GET['severity']) && !empty($_GET['severity'])) {
    $where[] = 'severity = ?';
    $params[] = $_GET['severity'];
  }

  // Date range (YYYY-MM-DD)
  if (isset($_GET['start_date']) && !empty($_GET['start_date'])) {
    if (
      !is_string($_GET['start_date']) ||
      !preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2}$/D', $_GET['start_date'])
    ) {
      ResponseHelper::sendError('Invalid start date', 400);
    }
    $start = DateTimeImmutable::createFromFormat(
      '!Y-m-d',
      DataBoundary::inputText($_GET['start_date']),
    );
    if (!$start || $start->format('Y-m-d') !== $_GET['start_date']) {
      ResponseHelper::sendError('Invalid start date', 400);
    }
    $where[] = 'created_at >= FROM_UNIXTIME(?)';
    $params[] = $start->getTimestamp();
  }

  if (isset($_GET['end_date']) && !empty($_GET['end_date'])) {
    if (
      !is_string($_GET['end_date']) ||
      !preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2}$/D', $_GET['end_date'])
    ) {
      ResponseHelper::sendError('Invalid end date', 400);
    }
    $end = DateTimeImmutable::createFromFormat(
      '!Y-m-d',
      DataBoundary::inputText($_GET['end_date']),
    );
    if (!$end || $end->format('Y-m-d') !== $_GET['end_date']) {
      ResponseHelper::sendError('Invalid end date', 400);
    }
    $where[] = 'created_at < FROM_UNIXTIME(?)';
    $params[] = $end->modify('+1 day')->getTimestamp();
  }

  if (isset($_GET['search']) && !empty($_GET['search'])) {
    $where[] = '(ip_address LIKE ? OR endpoint LIKE ?)';
    $searchTerm = '%' . DataBoundary::inputText($_GET['search']) . '%';
    $params[] = $searchTerm;
    $params[] = $searchTerm;
  }

  $whereClause = count($where) > 0 ? 'WHERE ' . implode(' AND ', $where) : '';

  // CSV Export Handling
  if (isset($_GET['format']) && $_GET['format'] === 'csv') {
    $filename = 'security_logs_' . date('Y-m-d_H-i-s') . '.csv';
    header('Content-Type: text/csv');
    header('Content-Disposition: attachment; filename="' . $filename . '"');

    $output = fopen('php://output', 'w');
    if ($output === false) {
      ResponseHelper::sendError('Unable to open security log export', 500);
    }

    // CSV Headers
    // No escape character: a backslash before a quote must not end the cell.
    fputcsv(
      $output,
      [
        'ID',
        'Event Type',
        'IP Address',
        'User Agent',
        'Endpoint',
        'Severity',
        'Details',
        'Blocked',
        'Time',
      ],
      escape: '',
    );

    // Fetch ALL matching records (no limit for export, but maybe cap at 5000 for safety)
    $sql = "SELECT *,UNIX_TIMESTAMP(created_at) AS _created_epoch FROM security_logs $whereClause ORDER BY created_at DESC LIMIT 5000";
    $stmt = $pdo->prepare($sql);

    // Bind params again
    $paramIndex = 1;
    foreach ($params as $param) {
      $stmt->bindValue($paramIndex++, $param);
    }

    $stmt->execute();

    while ($row = DataBoundary::row($stmt->fetch(PDO::FETCH_ASSOC))) {
      $row = voncms_project_timestamp_row($row);
      fputcsv(
        $output,
        array_map('sanitizeSecurityCsvCell', [
          $row['id'],
          $row['event_type'],
          $row['ip_address'],
          $row['user_agent'],
          $row['endpoint'],
          $row['severity'],
          $row['details'],
          $row['blocked'] ? 'Yes' : 'No',
          $row['created_at'],
        ]),
        escape: '',
      );
    }

    fclose($output);
    exit();
  }

  // Get Logs (Normal JSON)
  $sql = "SELECT *,UNIX_TIMESTAMP(created_at) AS _created_epoch FROM security_logs $whereClause ORDER BY created_at DESC LIMIT ? OFFSET ?";
  $stmt = $pdo->prepare($sql);

  // Bind params
  $paramIndex = 1;
  foreach ($params as $param) {
    $stmt->bindValue($paramIndex++, $param);
  }
  $stmt->bindValue($paramIndex++, $limit, PDO::PARAM_INT);
  $stmt->bindValue($paramIndex++, $offset, PDO::PARAM_INT);

  $stmt->execute();
  $logs = array_map(
    'voncms_project_timestamp_row',
    DataBoundary::rows($stmt->fetchAll(PDO::FETCH_ASSOC)),
  );

  // Get Total Count
  $countSql = "SELECT COUNT(*) as total FROM security_logs $whereClause";
  $countStmt = $pdo->prepare($countSql);
  $countStmt->execute($params);
  $total = (int) $countStmt->fetchColumn();

  // Get Aggregates (if requesting page 1)
  $stats = [];
  $includeStats = isset($_GET['include_stats']) ? $_GET['include_stats'] === '1' : $page === 1;
  if ($includeStats) {
    $today = new DateTimeImmutable('today');
    $todayEpoch = $today->getTimestamp();
    // One indexed-friendly aggregate replaces three separate COUNT queries.
    $summarySql = "
            SELECT
                SUM(created_at >= FROM_UNIXTIME($todayEpoch) AND blocked = 1) AS blocked_today,
                SUM(created_at >= DATE_SUB(NOW(), INTERVAL 1 HOUR)) AS active_last_hour,
                SUM(created_at >= FROM_UNIXTIME($todayEpoch) AND severity IN ('high', 'critical')) AS high_severity_today
            FROM security_logs
            WHERE created_at >= DATE_SUB(NOW(), INTERVAL 30 DAY)
        ";
    $summary =
      DataBoundary::row(
        DataBoundary::statement($pdo->query($summarySql))->fetch(PDO::FETCH_ASSOC),
      ) ?:
      [];
    $stats['blocked_today'] = (int) ($summary['blocked_today'] ?? 0);
    $stats['active_last_hour'] = (int) ($summary['active_last_hour'] ?? 0);
    $stats['high_severity_today'] = (int) ($summary['high_severity_today'] ?? 0);

    // Top attacker today
    $topSql = "SELECT ip_address, COUNT(*) as count FROM security_logs WHERE created_at >= FROM_UNIXTIME($todayEpoch) GROUP BY ip_address ORDER BY count DESC LIMIT 1";
    $stmt = $pdo->query($topSql);
    $topAttacker = DataBoundary::row(DataBoundary::statement($stmt)->fetch(PDO::FETCH_ASSOC));
    $stats['top_attacker'] = $topAttacker ? $topAttacker['ip_address'] : 'None';

    // Daily Trends (Last 7 days) - For Line Chart
    $days = [];
    for ($ago = 6; $ago >= 0; $ago--) {
      $day = $today->modify('-' . $ago . ' days');
      $after = $day->modify('+1 day');
      $days[] =
        'WHEN created_at >= FROM_UNIXTIME(' .
        $day->getTimestamp() .
        ') AND created_at < FROM_UNIXTIME(' .
        $after->getTimestamp() .
        ") THEN '" .
        $day->format('Y-m-d') .
        "'";
    }
    $dayCase = 'CASE ' . implode(' ', $days) . ' ELSE NULL END';
    $firstDayEpoch = $today->modify('-6 days')->getTimestamp();
    $trendSql =
      "
            SELECT 
                $dayCase as date,
                event_type,
                COUNT(*) as count
            FROM security_logs 
            WHERE created_at >= FROM_UNIXTIME($firstDayEpoch) AND created_at < FROM_UNIXTIME(" .
      $today->modify('+1 day')->getTimestamp() .
      ")
            GROUP BY date, event_type
            ORDER BY date ASC
        ";
    $stmt = $pdo->query($trendSql);
    $stats['trends'] = DataBoundary::rows(
      DataBoundary::statement($stmt)->fetchAll(PDO::FETCH_ASSOC),
    );

    // Event Distribution - For Pie Chart
    $distSql = 'SELECT event_type, COUNT(*) as count FROM security_logs GROUP BY event_type';
    $stmt = $pdo->query($distSql);
    $stats['distribution'] = DataBoundary::rows(
      DataBoundary::statement($stmt)->fetchAll(PDO::FETCH_ASSOC),
    );

    // Top IPs - For Bar Chart
    $topIpsSql =
      'SELECT ip_address, COUNT(*) as count FROM security_logs GROUP BY ip_address ORDER BY count DESC LIMIT 10';
    $stmt = $pdo->query($topIpsSql);
    $stats['top_ips'] = DataBoundary::rows(
      DataBoundary::statement($stmt)->fetchAll(PDO::FETCH_ASSOC),
    );
  }

  echo json_encode([
    'success' => true,
    'logs' => $logs,
    'pagination' => [
      'current_page' => $page,
      'total_pages' => ceil($total / $limit),
      'total_items' => $total,
      'limit' => $limit,
    ],
    'stats' => $stats,
  ]);
} catch (Exception $e) {
  ResponseHelper::sendError($e);
}
