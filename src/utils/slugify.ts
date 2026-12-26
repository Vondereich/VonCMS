// Keep both tables identical to public/api/content_slug_helper.php.
// These letters lose their meaning once accents are removed, so they are replaced first.
const COMPOSED_LETTERS: Record<string, string> = {
  й: 'y',
  ё: 'e',
  ї: 'yi',
  ѓ: 'gj',
  ќ: 'kj',
  ў: 'u',
};

const LATIN_LETTERS: Record<string, string> = {
  ª: 'a',
  º: 'o',
  ß: 'ss',
  æ: 'ae',
  œ: 'oe',
  ø: 'o',
  ł: 'l',
  đ: 'd',
  ð: 'd',
  þ: 'th',
  ı: 'i',
  ħ: 'h',
  ŧ: 't',
  ŋ: 'n',
  ə: 'e',
  ου: 'ou',
  α: 'a',
  β: 'v',
  γ: 'g',
  δ: 'd',
  ε: 'e',
  ζ: 'z',
  η: 'i',
  θ: 'th',
  ι: 'i',
  κ: 'k',
  λ: 'l',
  μ: 'm',
  ν: 'n',
  ξ: 'x',
  ο: 'o',
  π: 'p',
  ρ: 'r',
  σ: 's',
  ς: 's',
  τ: 't',
  υ: 'y',
  φ: 'f',
  χ: 'ch',
  ψ: 'ps',
  ω: 'o',
  а: 'a',
  б: 'b',
  в: 'v',
  г: 'g',
  ґ: 'g',
  д: 'd',
  е: 'e',
  є: 'ye',
  ж: 'zh',
  з: 'z',
  и: 'i',
  і: 'i',
  к: 'k',
  л: 'l',
  м: 'm',
  н: 'n',
  о: 'o',
  п: 'p',
  р: 'r',
  с: 's',
  т: 't',
  у: 'u',
  ф: 'f',
  х: 'kh',
  ц: 'ts',
  ч: 'ch',
  ш: 'sh',
  щ: 'shch',
  ъ: '',
  ы: 'y',
  ь: '',
  э: 'e',
  ю: 'yu',
  я: 'ya',
  ђ: 'dj',
  ј: 'j',
  љ: 'lj',
  њ: 'nj',
  ћ: 'c',
  џ: 'dz',
  ѕ: 'dz',
};

/**
 * Build an ASCII address. Returns an empty string when the text has letters without a Latin form
 * here, such as Chinese or Arabic, so the server builds the whole address instead of part of it.
 */
export const slugify = (text: string): string => {
  const latin = text
    .normalize('NFC')
    .toLowerCase()
    .replace(/[йёїѓќў]/g, (letter) => COMPOSED_LETTERS[letter])
    .normalize('NFD')
    .replace(/[\u0300-\u036f]/g, '')
    .replace(/ου|[\u0080-\uffff]/g, (letter) => LATIN_LETTERS[letter] ?? letter);
  if (/[^\P{L}\p{Lm}a-z]/u.test(latin)) return '';
  return latin.replace(/[^a-z0-9]+/g, '-').replace(/^-+|-+$/g, '');
};
