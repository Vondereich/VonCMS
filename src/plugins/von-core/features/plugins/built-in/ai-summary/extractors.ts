import { SummaryPoint } from './types';

/**
 * AI Summary Extractors
 * Intelligent NLP-based extraction using browser-native APIs.
 */

let domParser: DOMParser | null = null;
const MIN_SUMMARY_WORDS = 180;
const SHORT_ARTICLE_WORDS = 500;
const MEDIUM_ARTICLE_WORDS = 1000;

type OrderedPoint = SummaryPoint & { order: number };

function getParser(): DOMParser {
  if (!domParser) domParser = new DOMParser();
  return domParser;
}

function parseArticle(cleanHtml: string): Document {
  const doc = getParser().parseFromString(cleanHtml, 'text/html');
  doc
    .querySelectorAll('script, style, iframe, pre, code, table, figure, figcaption')
    .forEach((node) => node.remove());
  return doc;
}

function withBlockSeparators(html: string): string {
  return html.replace(/<\/(p|div|h[1-6]|li|br)>/gi, '$&\n');
}

function articleText(doc: Document): string {
  return doc.body.innerText || doc.body.textContent || '';
}

function normalizePointText(text: string): string {
  const trimmed = text
    .replace(/\u00A0/g, ' ')
    .replace(/^[\s\-*•]+/, '')
    .replace(/\s+/g, ' ')
    .trim();

  if (!trimmed) return '';

  return /[.!?]$/.test(trimmed) ? trimmed : `${trimmed}.`;
}

function isDescriptiveHeading(text: string): boolean {
  const normalized = text.replace(/\s+/g, ' ').trim();
  if (!normalized) return false;

  const wordCount = normalized.split(/\s+/).filter(Boolean).length;
  if (wordCount < 5) return false;
  if (normalized.length < 32) return false;
  if (/[:;,\-—…]\.?$/.test(normalized)) return false;

  return true;
}

function pointKey(text: string): string {
  return text
    .toLocaleLowerCase()
    .replace(/[^\p{L}\p{N}\s]/gu, '')
    .replace(/\s+/g, ' ')
    .trim();
}

function isDuplicatePoint(key: string, seenText: Set<string>): boolean {
  if (!key || seenText.has(key)) return true;
  const candidateWords = new Set(key.split(' '));
  for (const selectedKey of seenText) {
    const selectedWords = new Set(selectedKey.split(' '));
    const shorterPointSize = Math.min(candidateWords.size, selectedWords.size);
    if (shorterPointSize < 4) continue;

    let sharedWords = 0;
    candidateWords.forEach((word) => {
      if (selectedWords.has(word)) sharedWords += 1;
    });
    if (sharedWords / shorterPointSize >= 0.8) return true;
  }
  return false;
}

function readSentences(rawText: string): string[] {
  const blocks = rawText
    .replace(/\u00A0/g, ' ')
    .split(/\n+/)
    .map((block) => block.replace(/\s+/g, ' ').trim())
    .filter(Boolean)
    .map((block) => (/[.!?]$/.test(block) ? block : `${block}.`));

  if (blocks.length === 0) return [];

  // 1. Tokenization using Intl.Segmenter
  try {
    const segmenter = new Intl.Segmenter(undefined, { granularity: 'sentence' });
    return blocks.flatMap((block) =>
      [...segmenter.segment(block)].map((s) => s.segment.trim()).filter((s) => s.length > 5)
    );
  } catch {
    // Fallback: Basic Regex split
    return blocks.flatMap((block) =>
      block
        .split(/[.!?]+(?:\s+|$)/)
        .map((s) => s.trim())
        .filter((s) => s.length > 5)
    );
  }
}

function rankSentences(
  sentences: string[],
  count: number,
  minChars: number,
  seenText: Set<string> = new Set()
): { text: string; index: number }[] {
  if (sentences.length === 0 || count < 1) return [];

  // 2. Intelligence: Scoring & Ranking
  // Calculate Global Word Frequency for Dynamic Filler Detection
  const wordFreq: Record<string, number> = {};
  const allWords: string[][] = [];

  try {
    const wordSegmenter = new Intl.Segmenter(undefined, { granularity: 'word' });
    sentences.forEach((s) => {
      const words = [...wordSegmenter.segment(s)]
        .filter((seg) => seg.isWordLike)
        .map((seg) => seg.segment.toLowerCase());
      allWords.push(words);
      words.forEach((w) => {
        wordFreq[w] = (wordFreq[w] || 0) + 1;
      });
    });
  } catch {
    // Fallback word tokenizer
    sentences.forEach((s) => {
      const words = s.toLowerCase().split(/\W+/).filter(Boolean);
      allWords.push(words);
      words.forEach((w) => {
        wordFreq[w] = (wordFreq[w] || 0) + 1;
      });
    });
  }

  // Identify "Fillers" (words that appear in too many sentences)
  const fillerThreshold = Math.max(2, sentences.length * 0.4);
  const fillers = new Set(
    Object.keys(wordFreq).filter((w) => wordFreq[w] > fillerThreshold || w.length < 3)
  );

  // Score sentences
  const scoredSentences = sentences.map((original, i) => {
    const words = allWords[i] || [];
    if (words.length === 0) return { text: original, score: 0, index: i };

    // Density of non-filler words
    const keywords = words.filter((w) => !fillers.has(w));
    let score = keywords.length / words.length;

    // Positional Boosting
    if (i === 0) score += 1.5; // Strong Intro Bias
    if (i === sentences.length - 1) score += 1.0; // Strong Conclusion Bias
    if (i < 3) score += 0.5; // Lead-in bias

    // Length Penalty/Bonus (prefer medium-long sentences, ignore snippets)
    if (original.length < minChars) score -= 2.0;
    if (original.length > 250) score -= 0.5; // Penalize run-on sentences

    return { text: original, score, index: i };
  });

  // Select the strongest distinct sentences, then restore article order.
  const selectedSentences: { text: string; index: number }[] = [];

  for (const candidate of scoredSentences.sort((a, b) => b.score - a.score)) {
    const normalizedText = normalizePointText(candidate.text);
    const normalizedKey = pointKey(normalizedText);
    if (isDuplicatePoint(normalizedKey, seenText)) continue;

    seenText.add(normalizedKey);
    selectedSentences.push({ index: candidate.index, text: normalizedText });
    if (selectedSentences.length >= count) break;
  }

  return selectedSentences.sort((a, b) => a.index - b.index);
}

/**
 * Method 1: Rank distinct sentences, then restore their article order.
 */
export function extractSentences(
  html: string,
  count: number = 5,
  minChars: number = 25
): SummaryPoint[] {
  const text = articleText(parseArticle(withBlockSeparators(html)));
  return rankSentences(readSentences(text), count, minChars).map(({ text }) => ({
    text,
    type: 'sentence',
  }));
}

/**
 * Method 2: Heading Extraction
 * Extracts h2, h3, and h4 tags.
 */
export function extractHeadings(html: string, count: number = 5): SummaryPoint[] {
  // Include h4 for better coverage of detailed articles
  const headingRegex = /<h[234][^>]*>(.*?)<\/h[234]>/gi;
  const matches = html.match(headingRegex);

  if (!matches) return [];

  const parser = getParser();
  const headings = matches
    .map((h) => {
      const parsedDoc = parser.parseFromString(h, 'text/html');
      return normalizePointText(
        (parsedDoc.body.innerText || parsedDoc.body.textContent || '').trim()
      );
    })
    .filter((h) => h.length > 0);

  return headings.slice(0, count).map((text) => ({
    text,
    type: 'heading' as const,
  }));
}

/**
 * Method 3: Hybrid (Smart)
 * Blends descriptive headings with ranked factual sentences.
 */
export function extractHybrid(
  html: string,
  count: number = 5,
  headingLimit: number = 3
): SummaryPoint[] {
  if (count < 1) return [];
  const doc = parseArticle(withBlockSeparators(html));
  const text = articleText(doc);
  let markerId = 0;
  let boundary = '\uE000heading\uE001';
  while (text.includes(boundary)) boundary = `\uE000heading${++markerId}\uE001`;

  // Keep each heading's position in the parsed document without extracting it as narrative.
  const headingLabels = Array.from(doc.querySelectorAll('h1, h2, h3, h4, h5, h6'), (node) => {
    const label = /^H[234]$/.test(node.tagName) ? normalizePointText(node.textContent || '') : '';
    node.replaceWith(boundary);
    return label;
  });
  const headings: OrderedPoint[] = [];
  const sentences: { text: string; order: number }[] = [];
  let order = 0;
  articleText(doc)
    .split(boundary)
    .forEach((section, index) => {
      for (const text of readSentences(section)) {
        sentences.push({ text, order: order++ });
      }
      const label = headingLabels[index];
      if (label && isDescriptiveHeading(label)) {
        headings.push({ text: label, type: 'heading', order: order++ });
      }
    });

  const maximumHeadingPoints = count > 1 ? Math.max(1, Math.min(headingLimit, count - 1)) : 1;
  const seenText = new Set<string>();
  const selected: OrderedPoint[] = [];
  let headingIndex = 0;
  const addHeadings = (limit: number) => {
    while (headingIndex < headings.length && selected.length < limit) {
      const heading = headings[headingIndex++];
      const key = pointKey(heading.text);
      if (isDuplicatePoint(key, seenText)) continue;
      seenText.add(key);
      selected.push(heading);
    }
  };

  addHeadings(maximumHeadingPoints);
  for (const { index, text } of rankSentences(
    sentences.map((sentence) => sentence.text),
    count - selected.length,
    25,
    seenText
  )) {
    selected.push({ text, type: 'sentence', order: sentences[index].order });
  }
  addHeadings(count);

  return selected.sort((a, b) => a.order - b.order).map(({ text, type }) => ({ text, type }));
}

/**
 * Main switch-board for extraction
 */
export function extractSummary(
  html: string,
  method: 'sentences' | 'headings' | 'hybrid',
  count: number = 5
): SummaryPoint[] {
  const parsedDoc = parseArticle(html);

  const visibleText = articleText(parsedDoc)
    .replace(/\u00A0/g, ' ')
    .replace(/\s+/g, ' ')
    .trim();
  let wordCount: number;

  try {
    const wordSegmenter = new Intl.Segmenter(undefined, { granularity: 'word' });
    wordCount = [...wordSegmenter.segment(visibleText)].filter(
      (segment) => segment.isWordLike
    ).length;
  } catch {
    wordCount = visibleText ? visibleText.split(/\s+/).filter(Boolean).length : 0;
  }

  if (wordCount < MIN_SUMMARY_WORDS) return [];

  const effectiveCount =
    wordCount < SHORT_ARTICLE_WORDS
      ? Math.min(count, method === 'hybrid' ? 3 : 2)
      : wordCount < MEDIUM_ARTICLE_WORDS
        ? Math.min(count, 3)
        : count;

  switch (method) {
    case 'sentences':
      return extractSentences(html, effectiveCount);
    case 'headings':
      return extractHeadings(html, effectiveCount);
    case 'hybrid':
      return extractHybrid(html, effectiveCount);
    default:
      return extractHybrid(html, effectiveCount);
  }
}
