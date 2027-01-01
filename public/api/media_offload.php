<?php

require_once __DIR__ . '/../security.php';
require_once __DIR__ . '/../media_variants.php';
require_once __DIR__ . '/../core/media-storage/MediaOffloadService.php';
sendApiHeaders('GET, POST, OPTIONS');
header('Cache-Control: no-store');
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
  exit(0);
}
SessionManager::requirePrimaryAdmin();
require_once __DIR__ . '/role_capability_helper.php';
if (!voncms_role_has_capability(DataBoundary::userText('role'), 'media.admin_tools')) {
  ResponseHelper::sendError('Media administration access required.', 403);
}
if (!is_file(__DIR__ . '/../von_config.php')) {
  ResponseHelper::sendError('Database not configured.', 503);
}
require_once __DIR__ . '/../von_config.php';

function voncms_media_storage_problem(string $reason): string
{
  return match ($reason) {
    '' => '',
    'credentials'
      => 'Cloudflare refused these keys. Use an R2 token with Object Read & Write access to this bucket.',
    'bucket'
      => 'Cloudflare could not find this bucket. Check the bucket name, the Account ID and the EU option.',
    'network',
    'time'
      => 'This server could not reach Cloudflare R2 in time. Try again, or ask your host whether outgoing HTTPS is allowed.',
    'delivery'
      => 'The bucket accepted the image, but it did not open at the public image address. Check that public access is on for the bucket.',
    'delivery-blocked'
      => 'The bucket accepted the image, but Cloudflare blocked this server from opening it. Check the security rules of the image domain.',
    'busy' => 'Another storage task is running. Try again in a moment.',
    'off' => 'Turn on R2 before sending images.',
    default => 'Cloudflare R2 did not accept the image. Try again in a few minutes.',
  };
}

$db = DataBoundary::database($GLOBALS['pdo'] ?? null);
$uploadsDirectory = dirname(__DIR__) . '/uploads/';
$response = [];
try {
  if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    CSRFProtection::requireToken();
    $input = json_decode(CSRFProtection::getRequestBody(), true);
    if (!is_array($input) || !is_string($input['action'] ?? null)) {
      ResponseHelper::sendError('Invalid storage action.', 400);
    }
    // Storage work can take most of a minute; the admin can keep using other pages.
    session_write_close();
    if (function_exists('set_time_limit')) {
      @set_time_limit(90);
    }
    $after = $input['after'] ?? null;
    switch ($input['action']) {
      case 'save':
        VonCmsMediaOffloadConfig::save($db, $input);
        break;
      case 'connect':
        if (!is_string($input['kind'] ?? null) || !is_string($input['revision'] ?? null)) {
          ResponseHelper::sendError('Invalid storage action.', 400);
        }
        VonCmsMediaOffloadConfig::connect($db, $input['kind'], $input['revision']);
        break;
      case 'forget':
        if (!is_string($input['revision'] ?? null)) {
          ResponseHelper::sendError('Invalid storage action.', 400);
        }
        VonCmsMediaOffloadConfig::forget($db, $input['revision']);
        break;
      case 'send':
        $sent = VonCmsMediaOffloadService::sendBatch(
          $db,
          $uploadsDirectory,
          is_int($after) ? max(0, $after) : 0,
          failedInRow: is_int($input['failedInRow'] ?? null) ? $input['failedInRow'] : 0,
        );
        $response['batch'] = ['problem' => voncms_media_storage_problem($sent['problem'])] + $sent;
        break;
      case 'check':
        $response['batch'] = VonCmsMediaOffloadService::checkBatch(
          $db,
          $uploadsDirectory,
          is_string($after) ? $after : '',
          ($input['repair'] ?? false) === true,
        );
        break;
      default:
        ResponseHelper::sendError('Invalid storage action.', 400);
    }
  } elseif ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    ResponseHelper::sendError('Method not allowed.', 405);
  }
  if (!isset($response['batch']) || $response['batch']['after'] === null) {
    $response['configuration'] = VonCmsMediaOffloadConfig::status($db);
    $response['images'] = VonCmsMediaOffloadService::counts($db, $uploadsDirectory);
  }
  echo json_encode(['success' => true] + $response, JSON_THROW_ON_ERROR);
} catch (InvalidArgumentException $error) {
  ResponseHelper::sendError(
    'Check the Account ID, bucket name, public image address and keys. One of them is not in the right format.',
    400,
  );
} catch (VonCmsMediaStorageException $error) {
  ResponseHelper::sendError(voncms_media_storage_problem($error->reason), 503);
} catch (Throwable $error) {
  if ($error->getCode() === 409) {
    ResponseHelper::sendError($error->getMessage(), 409);
  }
  error_log('VonCMS media storage: ' . $error->getMessage());
  ResponseHelper::sendError(
    'Media storage is not available. Run Database Repair, then try again. If the saved keys cannot be read, enter both keys again.',
    503,
  );
}
