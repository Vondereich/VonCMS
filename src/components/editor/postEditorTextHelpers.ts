import { decodeEntities } from '../../utils/textUtils';
import { truncateSchemaText } from '../../utils/articleSchema';
import { htmlToPlainText } from '../../utils/security';

export const getPostEditorCleanText = (html: string, limit?: number) => {
  if (!html) return '';

  let text = htmlToPlainText(html, {
    preserveLiteralComparisons: true,
    preserveBlockSpacing: true,
  });

  if (text.match(/&[#a-zA-Z0-9]+;/)) {
    text = decodeEntities(text);
  }

  text = text.replace(/\s+/g, ' ').trim();

  return limit ? truncateSchemaText(text, limit) : text;
};

const UNSPACED_LETTERS =
  /[\p{Script=Han}\p{Script=Hiragana}\p{Script=Katakana}\p{Script=Thai}\p{Script=Lao}\p{Script=Khmer}\p{Script=Myanmar}]/u;

// Chinese, Japanese and Thai write words without spaces, so the browser finds the word ends.
const splitUnspacedWords = (token: string, limit: number): string[] => {
  if (
    !UNSPACED_LETTERS.test(token) ||
    /^(?:https?:\/\/|www\.)/iu.test(token) ||
    typeof Intl.Segmenter !== 'function'
  )
    return [token];
  // Text past the limit is never used; the margin keeps the last kept word whole.
  const words = new Intl.Segmenter(undefined, { granularity: 'word' }).segment(
    token.slice(0, limit + 50)
  );
  return Array.from(words, ({ segment }) => segment);
};

// Editor button suggestions only; stored text and public snippet truncation stay unchanged.
export const getPostEditorAutofillText = (html: string, limit: number): string => {
  if (!Number.isFinite(limit) || limit < 1) return '';
  const text = getPostEditorCleanText(html);
  const finish = (value: string) => {
    const sentence = value.trim().replace(/[.\u2026]+(?=["'\u201d\u2019\u00bb)\]}]*$)/u, '.');
    if (
      /[.!?\u061f\u06d4\u0964\u0965\u3002\uff01\uff1f]["'\u201d\u2019\u00bb)\]}]*$/u.test(sentence)
    )
      return sentence;
    const open = sentence.replace(/[\u3001\uff0c\uff1a\uff1b]+$/u, '');
    if (/[\p{Script=Han}\p{Script=Hiragana}\p{Script=Katakana}]$/u.test(open))
      return `${open}\u3002`;
    // Thai, Lao, Khmer and Burmese sentences do not end with a Latin full stop.
    return UNSPACED_LETTERS.test(open.replace(/\p{M}+$/u, '').slice(-1)) ? open : `${open}.`;
  };

  let suggestion = '';
  // ASCII and Arabic stops need whitespace/end (not decimals/URLs); CJK and Indic stops do not.
  for (const match of text.matchAll(
    /[\u06d4\u0964\u0965\u3002\uff01\uff1f]+["'\u201d\u2019\u00bb)\]}]*|[.!?\u061f\u2026]+["'\u201d\u2019\u00bb)\]}]*(?=\s|$)/gu
  )) {
    const prefix = text.slice(0, match.index + match[0].length);
    const token = prefix.match(/\S+$/u)?.[0] || '';
    if (/^(?:https?:\/\/|www\.)/iu.test(token)) continue;
    if (
      /(?:^|\s)(?:dr|mr|mrs|ms|prof|sr|jr|st|vs|etc|sdn|bhd|en|pn|tn|a\.m|p\.m)\.$/iu.test(prefix)
    )
      continue;
    if (/^(?:[a-z]\.){2,}$/iu.test(token)) continue;
    const candidate = finish(prefix);
    if (candidate.length > limit) break;
    suggestion = candidate;
  }
  if (suggestion) return suggestion;

  // Reserve the final stop within the textarea budget; never split an oversized token.
  let prefix = '';
  const words = text
    .split(/\s+/u)
    .filter(Boolean)
    .flatMap((token) => [' ', ...splitUnspacedWords(token, limit)]);
  for (const word of words) {
    const next = prefix + word;
    if (word === ' ') {
      prefix = prefix && next;
      continue;
    }
    const candidate = finish(next);
    if (candidate.length > limit) break;
    prefix = next;
    suggestion = candidate;
  }
  return suggestion;
};
