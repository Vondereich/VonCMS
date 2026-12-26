<?php
/** Shared Post/Page slug reservation. Public routing priority is deliberately unchanged. */
if (
  is_string($_SERVER['SCRIPT_FILENAME'] ?? null) &&
  realpath($_SERVER['SCRIPT_FILENAME']) === realpath(__FILE__)
) {
  http_response_code(403);
  exit('Forbidden');
}
require_once __DIR__ . '/../core/DataBoundary.php';

// Keep both tables identical to src/utils/slugify.ts.
// These letters lose their meaning once accents are removed, so they are replaced first.
const VONCMS_SLUG_COMPOSED_LETTERS = [
  'й' => 'y',
  'ё' => 'e',
  'ї' => 'yi',
  'ѓ' => 'gj',
  'ќ' => 'kj',
  'ў' => 'u',
];

const VONCMS_SLUG_LATIN_LETTERS = [
  'ª' => 'a',
  'º' => 'o',
  'ß' => 'ss',
  'æ' => 'ae',
  'œ' => 'oe',
  'ø' => 'o',
  'ł' => 'l',
  'đ' => 'd',
  'ð' => 'd',
  'þ' => 'th',
  'ı' => 'i',
  'ħ' => 'h',
  'ŧ' => 't',
  'ŋ' => 'n',
  'ə' => 'e',
  'ου' => 'ou',
  'α' => 'a',
  'β' => 'v',
  'γ' => 'g',
  'δ' => 'd',
  'ε' => 'e',
  'ζ' => 'z',
  'η' => 'i',
  'θ' => 'th',
  'ι' => 'i',
  'κ' => 'k',
  'λ' => 'l',
  'μ' => 'm',
  'ν' => 'n',
  'ξ' => 'x',
  'ο' => 'o',
  'π' => 'p',
  'ρ' => 'r',
  'σ' => 's',
  'ς' => 's',
  'τ' => 't',
  'υ' => 'y',
  'φ' => 'f',
  'χ' => 'ch',
  'ψ' => 'ps',
  'ω' => 'o',
  'а' => 'a',
  'б' => 'b',
  'в' => 'v',
  'г' => 'g',
  'ґ' => 'g',
  'д' => 'd',
  'е' => 'e',
  'є' => 'ye',
  'ж' => 'zh',
  'з' => 'z',
  'и' => 'i',
  'і' => 'i',
  'к' => 'k',
  'л' => 'l',
  'м' => 'm',
  'н' => 'n',
  'о' => 'o',
  'п' => 'p',
  'р' => 'r',
  'с' => 's',
  'т' => 't',
  'у' => 'u',
  'ф' => 'f',
  'х' => 'kh',
  'ц' => 'ts',
  'ч' => 'ch',
  'ш' => 'sh',
  'щ' => 'shch',
  'ъ' => '',
  'ы' => 'y',
  'ь' => '',
  'э' => 'e',
  'ю' => 'yu',
  'я' => 'ya',
  'ђ' => 'dj',
  'ј' => 'j',
  'љ' => 'lj',
  'њ' => 'nj',
  'ћ' => 'c',
  'џ' => 'dz',
  'ѕ' => 'dz',
];

/**
 * Build an ASCII address. The optional intl extension reads letters outside the tables, such as
 * Chinese or Arabic. Without it they are left out.
 */
function voncms_normalize_ascii_content_slug(string $value): string
{
  if (preg_match('/[^\x00-\x7F]/', $value) === 1 && mb_check_encoding($value, 'UTF-8')) {
    // Without the optional intl extension, accented letters still become separators.
    $hasNormalizer = class_exists('Normalizer');
    if ($hasNormalizer) {
      $value = (string) Normalizer::normalize($value, Normalizer::FORM_C);
    }
    $value = strtr(mb_strtolower($value, 'UTF-8'), VONCMS_SLUG_COMPOSED_LETTERS);
    if ($hasNormalizer) {
      $value = (string) Normalizer::normalize($value, Normalizer::FORM_D);
    }
    $value = (string) preg_replace('/[\x{0300}-\x{036F}]/u', '', $value);
    $value = strtr($value, VONCMS_SLUG_LATIN_LETTERS);
    if ($hasNormalizer && preg_match('/[^\P{L}\p{Lm}a-z]/u', $value) === 1) {
      return voncms_transliterate_content_slug($value);
    }
  }
  return trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower($value)), '-');
}

function voncms_transliterate_content_slug(string $value): string
{
  $transliterator = Transliterator::create(
    'NFC; Any-Latin; [\u02B0-\u02FF\u2018\u2019] Remove; Latin-ASCII; Lower()',
  );
  $latin = $transliterator?->transliterate($value);
  $slug = trim(
    (string) preg_replace('/[^a-z0-9]+/', '-', is_string($latin) ? $latin : $value),
    '-',
  );
  if (strlen($slug) <= 255) {
    return $slug;
  }
  // One letter can become several, so end a long address on a whole word.
  $cut = substr($slug, 0, 256);
  $lastHyphen = strrpos($cut, '-');
  return $lastHyphen === false ? substr($slug, 0, 255) : substr($cut, 0, $lastHyphen);
}

final class VonCmsContentSlugLock
{
  private function __construct(private PDO $pdo, private ?string $name) {}

  public static function acquire(PDO $pdo): self
  {
    // SQLite is used only by isolated, single-connection endpoint fixtures.
    if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
      return new self($pdo, null);
    }

    $databaseStatement = $pdo->query('SELECT DATABASE()');
    if ($databaseStatement === false) {
      throw new RuntimeException('Content save could not identify the database.');
    }
    $database = $databaseStatement->fetchColumn();
    if (!is_string($database) || $database === '') {
      throw new RuntimeException('Content save could not identify the database.');
    }
    $name = 'voncms:content-slugs:' . substr(hash('sha256', $database), 0, 32);
    $statement = $pdo->prepare('SELECT GET_LOCK(?, ?)');
    $statement->execute([$name, 3]);
    if ((int) $statement->fetchColumn() !== 1) {
      throw new RuntimeException('Content save is busy. Please try again.');
    }
    return new self($pdo, $name);
  }

  public function release(): void
  {
    if ($this->name === null) {
      return;
    }
    $name = $this->name;
    $this->name = null;
    try {
      $statement = $this->pdo->prepare('SELECT RELEASE_LOCK(?)');
      $statement->execute([$name]);
    } catch (Throwable $error) {
      error_log('VonCMS content slug lock release failed');
    }
  }

  public function __destruct()
  {
    $this->release();
  }
}

function voncms_content_slug_conflicts(PDO $pdo, string $contentType, string $slug): bool
{
  if (!in_array($contentType, ['post', 'page'], true)) {
    throw new InvalidArgumentException('Invalid content type');
  }
  $otherTable = $contentType === 'post' ? 'pages' : 'posts';
  $statement = $pdo->prepare("SELECT 1 FROM {$otherTable} WHERE slug = ? LIMIT 1");
  $statement->bindValue(1, $slug, PDO::PARAM_STR);
  $statement->execute();
  return $statement->fetchColumn() !== false;
}

/**
 * Capture the inserted identity before MySQL's unlock SELECT resets PDO::lastInsertId().
 * @param array<array-key, mixed> $values PDO execution parameters.
 */
function voncms_insert_with_slug_reservation(
  PDO $pdo,
  string $contentType,
  string $slug,
  PDOStatement $statement,
  array $values,
): string {
  $lock = VonCmsContentSlugLock::acquire($pdo);
  try {
    if (voncms_content_slug_conflicts($pdo, $contentType, $slug)) {
      throw new RuntimeException(
        'Slug is reserved by another content type. Choose a different slug.',
        409,
      );
    }
    $table = $contentType === 'post' ? 'posts' : 'pages';
    $existing = $pdo->prepare("SELECT 1 FROM {$table} WHERE slug = ? LIMIT 1");
    $existing->bindValue(1, $slug, PDO::PARAM_STR);
    $existing->execute();
    if ($existing->fetchColumn() !== false) {
      throw new PDOException('Slug already exists.', 23000);
    }
    $statement->execute($values);
    return (string) $pdo->lastInsertId();
  } finally {
    $lock->release();
  }
}
