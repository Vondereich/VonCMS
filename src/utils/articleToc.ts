import { slugify } from './slugify';

export interface ArticleTocItem {
  id: string;
  text: string;
  level: 2 | 3;
}

export interface ArticleToc {
  html: string;
  items: ArticleTocItem[];
}

interface ArticleTocOptions {
  /** Address of the article, to recognise links that name it in full. */
  pageUrl?: string;
  /** Ids the page around the article already uses. */
  reservedIds?: ReadonlySet<string>;
}

const MINIMUM_HEADINGS = 3;
const HEADINGS = 'h1, h2, h3, h4, h5, h6';
const INVISIBLE = /[\u00AD\u200B-\u200F\u2060\uFEFF]/g;

const cleanText = (text: string) => text.replace(INVISIBLE, '').replace(/\s+/g, ' ').trim();

const headingText = (heading: Element): string => {
  const copy = heading.cloneNode(true) as Element;
  copy.querySelectorAll('br').forEach((lineBreak) => lineBreak.replaceWith(' '));
  return cleanText(copy.textContent || '');
};

// Turkish capitals are lower-cased differently in other languages: I is i or ı, İ is i.
const compareKey = (text: string) =>
  cleanText(text)
    .normalize('NFKC')
    .toLowerCase()
    .replace(/i\u0307/g, 'i')
    .replace(/ı/g, 'i');

/** "1.", "2.3", "4)" or "三、" before a title. A plain "2025 prices" has no such number. */
const LIST_NUMBER =
  /^(?:\(?(\d+(?:\.\d+)*|[一二三四五六七八九十百]+)[.):、](?!\d)|(\d+(?:\.\d+)+)(?=\s)|[-*•–—](?=\s))\s*(?=\S)/;
const splitNumber = (key: string) => {
  const match = LIST_NUMBER.exec(key);
  return {
    number: match?.[1] || match?.[2] || '',
    title: match ? key.slice(match[0].length) : key,
  };
};

const idFromText = (text: string): string => {
  const slug =
    slugify(text) ||
    text
      .normalize('NFC')
      .toLowerCase()
      .replace(/[^\p{L}\p{M}\p{N}]+/gu, '-');
  // The prefix keeps a title such as "Search" away from the ids of the page itself.
  return `toc-${
    Array.from(slug)
      .slice(0, 80)
      .join('')
      .replace(/^-+|-+$/g, '') || 'section'
  }`;
};

/** The decoded #target of a link within this article, or '' for any other link. */
const fragmentOf = (link: Element, pageUrl?: string): string => {
  const href = link.getAttribute('href') || '';
  let fragment = href.startsWith('#') ? href.slice(1) : '';
  try {
    if (!fragment && pageUrl && href.includes('#')) {
      const page = new URL(pageUrl);
      const target = new URL(href, page);
      // Older articles can still name the site with http or www.
      const path = (url: URL) => url.host.replace(/^www\./, '') + url.pathname.replace(/\/+$/, '');
      if (path(target) === path(page)) fragment = target.hash.slice(1);
    }
    return decodeURIComponent(fragment);
  } catch {
    return '';
  }
};

const hasText = (node: Node | null) => !!cleanText(node?.textContent || '');

/** The heading a target stands for: itself, one around it, one it starts with, or the next one. */
const headingOfTarget = (target: Element | undefined): Element | null => {
  if (!target) return null;
  const around = target.closest(HEADINGS);
  if (around) return around;
  if (hasText(target)) {
    const first = target.querySelector(HEADINGS);
    for (let node: Element | null = first; node && node !== target; node = node.parentElement) {
      for (let before = node.previousSibling; before; before = before.previousSibling)
        if (hasText(before)) return null;
    }
    return first;
  }
  for (let node: Element | null = target; node; node = node.parentElement) {
    let next = node.nextSibling;
    while (next && !hasText(next)) next = next.nextSibling;
    if (next) return next instanceof Element && next.matches(HEADINGS) ? next : null;
  }
  return null;
};

/** The heading of this article that an address such as `/post#target` points to. */
export const findHeadingByHash = (root: ParentNode, hash: string): Element | null => {
  let id: string;
  try {
    id = decodeURIComponent(hash.replace(/^#/, ''));
  } catch {
    return null;
  }
  if (!id) return null;
  const target =
    Array.from(root.querySelectorAll('[id]')).find((element) => element.id === id) ||
    Array.from(root.querySelectorAll('a[name]')).find(
      (element) => element.getAttribute('name') === id
    );
  return headingOfTarget(target);
};

const isHidden = (heading: Element): boolean => {
  for (let node: Element | null = heading; node; node = node.parentElement) {
    if (node.hasAttribute('hidden') || (node as HTMLElement).style?.display === 'none') return true;
  }
  return false;
};

interface PageLink {
  link: Element;
  fragment: string;
}

const LINK = '\uE000';
const LINE = '\uE001';
const countWords = (text: string) => (text.match(/\p{L}[\p{L}\p{M}\p{N}'’]*/gu) || []).length;
/** "Step 1:", "a)" or nothing at all, but not the start of a sentence. */
const isItemStart = (text: string) =>
  countWords(text) === 0 || (countWords(text) <= 3 && /[.):\]、：）．|•–—-]\s*$/.test(text));
/** Nothing more, or a note such as "(2 min)". */
const isListEnd = (text: string) => countWords(text.replace(/[(（][^)）]*[)）]/g, '')) === 0;

/** The text of a block with a mark for each of these links and for each line break. */
const outline = (block: Element, links: PageLink[]): string => {
  const copy = block.cloneNode(true) as Element;
  const originals = Array.from(block.querySelectorAll('a'));
  const copies = Array.from(copy.querySelectorAll('a'));
  links.forEach(({ link }) =>
    copies[originals.indexOf(link as HTMLAnchorElement)]?.replaceWith(LINK)
  );
  copy.querySelectorAll('ul, ol').forEach((list) => list.remove());
  copy.querySelectorAll('br').forEach((lineBreak) => lineBreak.replaceWith(LINE));
  return cleanText(copy.textContent || '');
};

/** True when a block is a row or a column of links, perhaps with a label, and not a sentence. */
const isLinkBlock = (text: string): boolean => {
  const lines = text.split(LINE).filter((line) => line.trim());
  const first = lines.findIndex((line) => line.includes(LINK));
  const linkLines = lines.filter((line) => line.includes(LINK));
  if (linkLines.length > 1 && linkLines.every((line) => line.split(LINK).length === 2))
    return linkLines.every((line) => isItemStart(line.split(LINK)[0]));
  const parts = lines.slice(first).join(' ').split(LINK);
  const start = parts.shift() || '';
  const end = parts.pop() || '';
  // "Jump to A | B | C" has no colon, but nothing between its links either.
  const isRow = parts.length > 1 && countWords(start) <= 3 && !parts.some(countWords);
  return (
    (isItemStart(start) || /[:：]\s*$/.test(start) || isRow) &&
    parts.every((part) => countWords(part) <= 3) &&
    isListEnd(end)
  );
};

/** Accents are often left out in capitals, and plugins add "[hide]". */
const labelKey = (text: string): string =>
  compareKey(text)
    .normalize('NFKD')
    .replace(/\p{M}/gu, '')
    .replace(/\[[^\]]*\]|\([^)]*\)/g, '')
    .replace(/^[^\p{L}]+|[^\p{L}]+$/gu, '');

/** What authors write above a contents list, in the languages that are common on the web. */
const CONTENTS_LABELS = new Set(
  (
    'contents|table of contents|toc|in this article|in this post|in this guide|on this page|' +
    'isi kandungan|kandungan|senarai kandungan|dalam artikel ini|daftar isi|isi artikel|' +
    'içindekiler|bu yazıda|índice|contenido|contenidos|tabla de contenido|tabla de contenidos|' +
    'en este artículo|sumário|conteúdo|neste artigo|sommaire|table des matières|' +
    'dans cet article|inhaltsverzeichnis|inhalt|in diesem artikel|indice|sommario|' +
    'in questo articolo|inhoudsopgave|inhoud|in dit artikel|spis treści|cuprins|obsah|' +
    'jadual kandungan|kandungan artikel|isi kandungan artikel|daftar isi artikel|di halaman ini|' +
    'article contents|page contents|inhaltsübersicht|innehåll|innehållsförteckning|innhold|' +
    'indhold|indholdsfortegnelse|innholdsfortegnelse|sisällys|sisällysluettelo|' +
    'tartalomjegyzék|sadržaj|съдържание|תוכן עניינים|সূচিপত্র|' +
    'содержание|оглавление|зміст|περιεχόμενα|المحتويات|جدول المحتويات|فهرس المحتويات|' +
    'فهرست مطالب|विषय सूची|目录|目錄|目次|목차|สารบัญ|mục lục'
  )
    .split('|')
    .map(labelKey)
);

/** The last line of a text, without the numbers, punctuation and symbols around it. */
const lastLine = (text: string): string =>
  labelKey(text.split(LINE).filter(countWords).pop() || '');

/** True when a list carries a contents label: inside it before the links, or right above it. */
const hasContentsLabel = (list: Element, links: PageLink[]): boolean => {
  const own = lastLine(outline(list, links).split(LINK)[0]);
  if (CONTENTS_LABELS.has(own)) return true;
  // The first item of a real list can be plain text. The label is above the list then.
  if (own && !list.matches('ul, ol, dl')) return false;
  for (let node: Element | null = list; node; node = node.parentElement) {
    let before = node.previousSibling;
    while (before && !hasText(before)) before = before.previousSibling;
    if (!before) continue;
    // Look at the last paragraph of a wrapper, not at the last words of a sentence.
    while (before instanceof Element && before.lastElementChild?.matches(`p, div, ${HEADINGS}`))
      before = before.lastElementChild;
    return CONTENTS_LABELS.has(
      lastLine(before instanceof Element ? outline(before, []) : before.textContent || '')
    );
  }
  return false;
};

interface LinkList {
  element: Element;
  links: PageLink[];
}

/** Groups of links that an author wrote as a list. Links inside sentences are in none of them. */
const findLinkLists = (links: PageLink[]): LinkList[] => {
  const blocks = new Map<Element, PageLink[]>();
  links.forEach((entry) => {
    const item = entry.link.closest('li, dt, dd, td, th');
    // Some imported articles are laid out in one big table or list.
    const block = item?.querySelector(HEADINGS) ? null : item;
    const key = block || entry.link.closest('p, div, td, th, li, nav, h4, h5, h6');
    if (key) blocks.set(key, [...(blocks.get(key) || []), entry]);
  });

  const lists = new Map<Element, { items: number; links: PageLink[] }>();
  const add = (list: Element, entries: PageLink[]) => {
    const group = lists.get(list) || { items: 0, links: [] };
    group.items += 1;
    group.links.push(...entries);
    lists.set(list, group);
  };
  const lone = new Map<Element, Element>();
  blocks.forEach((entries, block) => {
    const text = outline(block, entries);
    const nav = block.closest('nav');
    if (nav) {
      add(nav, entries);
    } else if (block.matches('li, dt, dd, td, th') && !block.querySelector(HEADINGS)) {
      const isItem = entries.length === 1 ? isItemStart(text.split(LINK)[0]) : isLinkBlock(text);
      if (!isItem) return;
      let list = block.closest('table, dl, ul, ol');
      // Nested lists belong to the outermost one.
      while (list?.parentElement?.matches('li')) list = list.parentElement.closest('ul, ol');
      if (list) add(list, entries);
    } else if (entries.length > 1) {
      if (isLinkBlock(text)) add(block, entries);
    } else {
      // One link in each paragraph: a list when the paragraphs follow each other.
      const [start, end] = text.split(LINK);
      if (!isItemStart(start) || !(isListEnd(end) || /^\s*[:：–—-]/.test(end))) return;
      let before = block.previousElementSibling;
      while (before && !hasText(before) && !before.querySelector('img, iframe, video'))
        before = before.previousElementSibling;
      const list = (before && lone.get(before)) || block;
      lone.set(block, list);
      add(list, entries);
    }
  });

  return Array.from(lists).flatMap(([list, group]) => {
    // Most items of the list have to be links of this kind.
    const total = list.matches('ul, ol, dl')
      ? list.querySelectorAll('li, dt').length
      : list.querySelectorAll('tr').length;
    return list.tagName === 'NAV' || group.items * 2 > total
      ? [{ element: list, links: group.links }]
      : [];
  });
};

/**
 * Prepare a contents box for sanitized article HTML. Headings without a usable id get one in the
 * returned HTML only. An author's own contents list is kept as the only one: its links get their
 * target back when label and heading match without doubt, and `items` stays empty.
 */
export const buildArticleToc = (
  html: string,
  { pageUrl, reservedIds }: ArticleTocOptions = {}
): ArticleToc => {
  // A template is inert: nothing in it loads or runs.
  const template = document.createElement('template');
  template.innerHTML = html;
  const article = template.content;
  const headings = Array.from(article.querySelectorAll(HEADINGS));
  if (headings.length === 0) return { html, items: [] };

  let changed = false;
  const targets = new Map<string, Element>();
  article.querySelectorAll('[id]').forEach((element) => {
    if (!targets.has(element.id)) targets.set(element.id, element);
  });
  article.querySelectorAll('a[name]').forEach((element) => {
    const name = element.getAttribute('name') || '';
    if (!targets.has(name)) targets.set(name, element);
  });
  const isFree = (id: string) => !targets.has(id) && !reservedIds?.has(id);
  const assignId = (heading: Element, id: string) => {
    heading.id = id;
    targets.set(id, heading);
    changed = true;
  };
  const assignNewId = (heading: Element) => {
    const base = idFromText(headingText(heading));
    let id = base;
    for (let count = 2; !isFree(id); count += 1) id = `${base}-${count}`;
    assignId(heading, id);
    return id;
  };

  const links = Array.from(article.querySelectorAll('a[href*="#"]')).flatMap<PageLink>((link) => {
    const fragment = fragmentOf(link, pageUrl);
    return fragment ? [{ link, fragment }] : [];
  });

  // A heading may not take over the target of a control on the page, such as its search box.
  headings.forEach((heading) => {
    const previous = heading.id;
    if (!previous || !reservedIds?.has(previous) || targets.get(previous) !== heading) return;
    const id = assignNewId(heading);
    links.forEach((entry) => {
      if (entry.fragment !== previous) return;
      entry.link.setAttribute('href', `#${encodeURIComponent(id)}`);
      entry.fragment = id;
    });
  });

  // Find the author's own contents list, by its targets or else by its labels.
  const listed = new Set<Element>();
  const claims: { heading: Element; id: string }[] = [];
  const otherClaims: typeof claims = [];
  const lists = links.length > 1 ? findLinkLists(links) : [];
  const titles = lists.length
    ? headings.flatMap((heading) => {
        // A list can be written in small headings. Those are labels, not titles.
        if (lists.some((list) => list.links.some(({ link }) => heading.contains(link)))) return [];
        const key = compareKey(headingText(heading));
        return key ? [{ heading, key, ...splitNumber(key) }] : [];
      })
    : [];
  const mainLevel = ['H2', 'H3'].find((level) =>
    titles.some(({ heading }) => heading.tagName === level)
  );
  const mainCount = titles.filter(({ heading }) => heading.tagName === mainLevel).length;
  lists.forEach((list) => {
    // "1 Title", "2 Title" without a dot: numbers only when the links count up.
    const keys = list.links.map(({ link }) => compareKey(link.textContent || ''));
    const highest = keys.reduce(
      (last, key) => (key.startsWith(`${last + 1} `) ? last + 1 : last),
      0
    );
    const found = new Set<Element>();
    const wanted: typeof claims = [];
    let count = 0;
    list.links.forEach(({ fragment }, index) => {
      const linked = headingOfTarget(targets.get(fragment));
      if (linked) {
        found.add(linked);
        return;
      }
      const key = keys[index];
      if (!key) return;
      const isCounted = highest > 1 && key.startsWith(`${count + 1} `);
      if (isCounted) count += 1;
      const label = isCounted
        ? { number: `${count}`, title: key.slice(`${count} `.length) }
        : splitNumber(key);
      const exact = titles.filter((title) => title.key === key);
      const matches = exact.length
        ? exact
        : titles.filter(
            ({ title, number }) =>
              title === label.title && (!number || !label.number || number === label.number)
          );
      matches.forEach(({ heading }) => found.add(heading));
      if (matches.length === 1) wanted.push({ heading: matches[0].heading, id: fragment });
    });
    otherClaims.push(...wanted);
    if (found.size < 2) return;
    // A few links to sections of a long article do not replace its contents box, unless the
    // author calls them the contents.
    const isPartial = found.size * 2 < mainCount && list.element.tagName !== 'NAV';
    if (isPartial && !hasContentsLabel(list.element, list.links)) return;
    found.forEach((heading) => listed.add(heading));
    claims.push(...wanted);
  });

  if (listed.size > 0) {
    // The contents list goes first. Its second column or part can be a list of its own.
    [claims, otherClaims].forEach((group) =>
      group.forEach(({ heading, id }) => {
        const isCertain = group.every((other) => (other.heading === heading) === (other.id === id));
        if (isCertain && !heading.id && !/\s/.test(id) && isFree(id)) assignId(heading, id);
      })
    );
    return { html: changed ? template.innerHTML : html, items: [] };
  }

  const entries = headings.flatMap((heading) => {
    const level = heading.tagName === 'H2' ? 2 : heading.tagName === 'H3' ? 3 : null;
    const text = level && headingText(heading);
    return level && text && !isHidden(heading) ? [{ heading, level, text } as const] : [];
  });
  if (entries.length < MINIMUM_HEADINGS)
    return { html: changed ? template.innerHTML : html, items: [] };

  const items = entries.map(({ heading, level, text }) => {
    const isUsable = heading.id && !/\s/.test(heading.id) && targets.get(heading.id) === heading;
    return { id: isUsable ? heading.id : assignNewId(heading), text, level };
  });
  return { html: changed ? template.innerHTML : html, items };
};
