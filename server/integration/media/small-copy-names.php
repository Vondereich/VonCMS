<?php
// A file named like a small copy is one only when its size fits too. Temporary folder only.
if (PHP_SAPI !== 'cli') {
  exit(1);
}
define('VONCMS_CORE_LOADED', true);
$root = dirname(__DIR__, 3) . '/public';
require_once $root . '/core/DataBoundary.php';
require_once $root . '/security.php';
require_once $root . '/media_variants.php';
require_once $root . '/api/media_library_filter_helper.php';
require_once $root . '/core/media-storage/MediaOffloadService.php';

$checks = 0;
function copyCheck(bool $ok, string $message): void
{
  global $checks;
  if (!$ok) {
    throw new RuntimeException($message);
  }
  $checks++;
}
$site = sys_get_temp_dir() . '/voncms-copy-names-' . bin2hex(random_bytes(6));
$uploads = $site . '/uploads/';
mkdir($uploads, 0777, true);
register_shutdown_function(static function () use ($site): void {
  foreach (glob($site . '/*') ?: [] as $folder) {
    array_map('unlink', glob($folder . '/{,.}[!.]*', GLOB_BRACE) ?: []);
    @rmdir($folder);
  }
  @rmdir($site);
});
$make = static function (string $name, int $width, int $height, int $orientation = 1) use (
  $uploads,
): void {
  $image = imagecreatetruecolor($width, $height);
  ob_start();
  str_ends_with($name, '.png') ? imagepng($image) : imagejpeg($image);
  $bytes = (string) ob_get_clean();
  if ($orientation !== 1) {
    $tiff =
      "II*\0\x08\0\0\0\x01\0\x12\x01\x03\0\x01\0\0\0" . pack('v', $orientation) . "\0\0\0\0\0\0";
    $exif = "Exif\0\0" . $tiff;
    $bytes = "\xFF\xD8\xFF\xE1" . pack('n', strlen($exif) + 2) . $exif . substr($bytes, 2);
  }
  file_put_contents($uploads . $name, $bytes);
};
$isCopy = static fn(string $name): bool => voncms_is_generated_media_variant_path($name, $uploads);
$widths = static fn(string $name): array => array_column(
  voncms_build_responsive_image_data('/uploads/' . $name, $uploads)['candidates'],
  'width',
);
$sent = static function (string $name) use ($uploads): array {
  $set = new ReflectionMethod(VonCmsMediaOffloadService::class, 'localSet');
  return array_keys($set->invoke(null, $name, $uploads));
};

// An old copy without a record stays a copy; another picture with such a name does not.
$make('foto.jpg', 1600, 901);
$make('foto_480w.jpg', 480, 480);
$make('foto_768w.jpg', 768, 432);
$make('foto_960w.jpg', 700, 394);
copyCheck($isCopy('foto_768w.jpg'), 'An older copy without a record appeared in the Gallery');
copyCheck(!$isCopy('foto_480w.jpg'), 'Find Images skips a separate picture with another shape');
copyCheck(
  !$isCopy('foto_960w.jpg'),
  'Find Images skips a picture whose width differs from its name',
);
copyCheck(
  $widths('foto.jpg') === [768, 1600],
  'Phones would get another picture: ' . json_encode($widths('foto.jpg')),
);
copyCheck(
  $sent('foto.jpg') === ['foto.jpg', 'foto_768w.jpg'],
  'Another picture would be sent as a size: ' . json_encode($sent('foto.jpg')),
);

// A photo turned by the camera: its copies are already upright.
$make('tegak.jpg', 1600, 900, 6);
$make('tegak_480w.jpg', 480, 853);
copyCheck($isCopy('tegak_480w.jpg'), 'The copy of a turned photo is not recognised');
copyCheck(in_array(480, $widths('tegak.jpg'), true), 'A turned photo lost its phone size');

// An original that was made smaller later keeps its older, larger copies.
$make('kecil.png', 301, 200);
$make('kecil_480w.png', 480, 319);
copyCheck($isCopy('kecil_480w.png'), 'The copy of a smaller original is not recognised');
$make('tinggi.png', 555, 1200);
$make('tinggi_480w.png', 480, 1039);
copyCheck($isCopy('tinggi_480w.png'), 'The copy of a tall original that was made smaller is lost');

// A recorded copy is known by its content, whatever its size.
$make('rekod.png', 1000, 500);
$make('rekod_480w.png', 480, 300);
copyCheck(!$isCopy('rekod_480w.png'), 'The unrecorded control is a copy');
copyCheck(
  voncms_record_generated_media_variants(
    $uploads . 'rekod.png',
    [480 => $uploads . 'rekod_480w.png'],
    $uploads,
  ),
  'The fixture record was not saved',
);
copyCheck(
  $isCopy('rekod_480w.png') && in_array(480, $widths('rekod.png'), true),
  'A recorded copy is not recognised',
);

// Thumbnails have no width in their name, and files that are no image never have copies.
$make('lama.png', 900, 600);
$make('lama_thumb.png', 150, 150);
copyCheck($isCopy('lama_thumb.png'), 'An old thumbnail appeared in the Gallery');
file_put_contents($uploads . 'a.pdf', '%PDF');
file_put_contents($uploads . 'a_480w.pdf', '%PDF');
copyCheck(!$isCopy('a_480w.pdf'), 'A document was taken for a small copy');
echo "PASS Small copy names: $checks checks\n";
