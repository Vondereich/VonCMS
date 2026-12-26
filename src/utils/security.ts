import DOMPurify, { type Config as DOMPurifyConfig } from 'dompurify';
import { BASE_PATH } from '../config/site.config';
import { normalizeEditorLinkRel } from '../components/editor/editorLinkUtils';

/** Match PHP's new-password symbol check; whitespace alone is not a symbol. */
export const hasPasswordSpecialCharacter = (password: string): boolean =>
  /[\p{P}\p{S}]/u.test(password);

// Safe CSS properties that are needed for editor alignment and layout
const ALLOWED_STYLE_PROPS = new Set([
  'text-align',
  'display',
  'margin-left',
  'margin-right',
  'margin',
  'max-width',
  'width',
  'height',
  'aspect-ratio',
  'float',
  'border-left', // blockquote styling
  'border-radius',
  'padding',
  'padding-left',
  'padding-right',
  'padding-top',
  'padding-bottom',
  'font-style', // italic for blockquotes
  'min-width',
  'overflow',
  // Typography and Colors
  'color',
  'background-color',
  'font-size',
  'font-family',
  'font-weight',
  'line-height',
  'letter-spacing',
]);

export const AD_ALLOWED_STYLE_PROPS = new Set([
  ...ALLOWED_STYLE_PROPS,
  'align-items',
  'background',
  'border',
  'border-bottom',
  'border-color',
  'border-top',
  'box-shadow',
  'box-sizing',
  'flex',
  'flex-basis',
  'flex-direction',
  'flex-grow',
  'flex-shrink',
  'flex-wrap',
  'gap',
  'justify-content',
  'max-height',
  'min-height',
  'opacity',
  'text-decoration',
  'text-transform',
  'white-space',
]);

const EDITOR_ALLOWED_PASTE_STYLE_PROPS = new Set([
  'text-align',
  'font-weight',
  'font-style',
  'line-height',
]);

const EDITOR_DROP_TAGS = new Set([
  'script',
  'style',
  'noscript',
  'template',
  'svg',
  'canvas',
  'form',
  'button',
  'input',
  'select',
  'option',
  'textarea',
]);

const EDITOR_REMOVE_CHROME_TAGS = new Set(['header', 'footer', 'nav', 'aside']);
const EDITOR_INLINE_TAGS = new Set(
  'a abbr b cite code del em font i ins kbd mark q s small span strike strong sub sup u'.split(' ')
);
const EDITOR_UNWRAP_TAGS = new Set(['article', 'section', 'main']);
const normalizeHost = (host: string): string => host.toLowerCase().replace(/^www\./, '');
const matchesHost = (host: string, domain: string): boolean =>
  host === domain || host.endsWith(`.${domain}`);

const parseHttpUrl = (value: string): URL | null => {
  try {
    const parsed = new URL(value);
    return (parsed.protocol === 'http:' || parsed.protocol === 'https:') &&
      !parsed.username &&
      !parsed.password &&
      !parsed.port
      ? parsed
      : null;
  } catch {
    return null;
  }
};

const isRecognizedVideoEmbedUrl = (src: string): boolean => {
  const parsed = parseHttpUrl(src);
  if (!parsed) return false;

  const host = normalizeHost(parsed.hostname);
  const path = parsed.pathname;

  if (matchesHost(host, 'youtube.com') || matchesHost(host, 'youtube-nocookie.com')) {
    return path.startsWith('/embed/');
  }

  if (host === 'player.vimeo.com') {
    return path.startsWith('/video/');
  }

  if (matchesHost(host, 'facebook.com')) {
    return path === '/plugins/video.php';
  }

  if (matchesHost(host, 'tiktok.com')) {
    return path.startsWith('/player/v1/');
  }

  if (matchesHost(host, 'instagram.com')) {
    return path.startsWith('/reel/') && path.endsWith('/embed');
  }

  return false;
};
const EDITOR_ALLOWED_PASTE_TAGS = [
  'a',
  'b',
  'blockquote',
  'br',
  'code',
  'div',
  'em',
  'font',
  'h1',
  'h2',
  'h3',
  'h4',
  'h5',
  'h6',
  'hr',
  'i',
  'iframe',
  'img',
  'li',
  'ol',
  'p',
  'pre',
  'span',
  'strong',
  'table',
  'tbody',
  'td',
  'th',
  'thead',
  'tr',
  'u',
  'ul',
];
const EDITOR_ALLOWED_PASTE_ATTRS = [
  'allow',
  'allowfullscreen',
  'alt',
  'colspan',
  'data-id',
  'frameborder',
  'height',
  'href',
  'loading',
  'rel',
  'rowspan',
  'scrolling',
  'src',
  'start',
  'style',
  'target',
  'title',
  'width',
];

const unwrapElement = (element: Element) => {
  const parent = element.parentNode;
  if (!parent) return;
  while (element.firstChild) {
    parent.insertBefore(element.firstChild, element);
  }
  parent.removeChild(element);
};

const isAllowedIframeSrc = (src: string): boolean => {
  if (!src) return false;
  return isRecognizedVideoEmbedUrl(src);
};

const createEditorDocument = (content: string): Document => {
  const doc = document.implementation.createHTMLDocument('');
  const fragment = DOMPurify.sanitize(content, {
    ADD_TAGS: ['iframe'],
    ADD_ATTR: [
      ...EDITOR_ALLOWED_PASTE_ATTRS,
      'data-id',
      'data-von-video-aspect',
      'data-von-image-size',
      'data-von-image-align',
    ],
    ALLOW_DATA_ATTR: false,
    RETURN_DOM_FRAGMENT: true,
  }) as unknown as DocumentFragment;

  doc.body.appendChild(fragment);
  return doc;
};

const shouldConvertDivToParagraph = (element: HTMLElement): boolean => {
  if (element.tagName.toLowerCase() !== 'div') return false;
  if (
    element.querySelector(
      'div, p, img, iframe, table, pre, blockquote, ul, ol, h1, h2, h3, h4, h5, h6, hr'
    )
  ) {
    return false;
  }
  const text = element.textContent?.replace(/\u00A0/g, ' ').trim() || '';
  return text.length > 0;
};
// A pasted block is page furniture only when a label is all it says. A sentence that mentions
// one of these words, or a list of links, is the writer's content.
const EDITOR_CHROME_LABEL =
  /^(advertisement|sponsored|promoted|related posts?|recommended( for you)?|you may also like|share this( (article|post|story))?|follow us|newsletter|subscribe( now)?|cookie policy|privacy policy|terms of use)[\s:.!]*$/i;

const looksLikeNonContentBlock = (element: HTMLElement): boolean => {
  const tag = element.tagName.toLowerCase();
  if (!['div', 'p', 'ul', 'ol', 'table'].includes(tag)) return false;
  if (element.closest('blockquote, pre, code, li, td, th')) return false;

  const text =
    element.textContent
      ?.replace(/\u00A0/g, ' ')
      .replace(/\s+/g, ' ')
      .trim() || '';
  return text ? EDITOR_CHROME_LABEL.test(text) : !element.querySelector('img, iframe, table');
};

/**
 * TipTap drops a text node that is only a line break when it opens an article, even between two
 * formatted words or inside highlighted code. Store those breaks in a form that it keeps.
 */
const keepInlineLineBreaks = (doc: Document) => {
  doc.body.normalize();
  const isInline = (node: Node | null | undefined) =>
    node instanceof Text ||
    (node instanceof Element && EDITOR_INLINE_TAGS.has(node.tagName.toLowerCase()));
  // The nearest content beside a node, also when the node is at the edge of formatted text.
  const beside = (node: Node, side: 'previousSibling' | 'nextSibling') => {
    let current: Node | null = node;
    while (current && !current[side] && isInline(current.parentNode)) current = current.parentNode;
    return current?.[side];
  };

  const isBreak = (node: Node | null | undefined) =>
    !node || /^(BR|HR|P|DIV|H[1-6]|[UO]L|LI|TABLE|BLOCKQUOTE|FIGURE|IMG)$/.test(node.nodeName);

  const texts: Text[] = [];
  const walker = doc.createTreeWalker(doc.body, NodeFilter.SHOW_TEXT);
  while (walker.nextNode()) texts.push(walker.currentNode as Text);
  let codeText: Text | null = null;
  texts.forEach((text, index) => {
    const pre = text.parentElement?.closest('pre');
    if (!/^\s*\n\s*$/.test(text.data)) {
      codeText = pre ? text : null;
    } else if (pre) {
      // Preformatted text keeps the break itself, joined to the text just before or after it.
      const next = texts[index + 1];
      if (codeText && pre.contains(codeText) && !isBreak(beside(text, 'previousSibling'))) {
        codeText.data += text.data;
        text.remove();
      } else if (next && pre.contains(next) && !isBreak(beside(text, 'nextSibling'))) {
        next.data = text.data + next.data;
        text.remove();
      }
    } else if (isInline(beside(text, 'previousSibling')) && isInline(beside(text, 'nextSibling'))) {
      text.data = ' ';
    }
  });
};

const normalizeEditorMarkup = (content: string, mode: 'paste' | 'save' = 'save'): string => {
  if (!content) return '';

  const doc = createEditorDocument(content);

  Array.from(doc.body.childNodes).forEach((node) => {
    if (node.nodeType === Node.COMMENT_NODE) {
      node.parentNode?.removeChild(node);
    }
  });

  Array.from(doc.body.querySelectorAll('*')).forEach((node) => {
    const element = node as HTMLElement;
    const tag = element.tagName.toLowerCase();

    if (EDITOR_DROP_TAGS.has(tag) || EDITOR_REMOVE_CHROME_TAGS.has(tag)) {
      element.remove();
      return;
    }

    if (EDITOR_UNWRAP_TAGS.has(tag)) {
      unwrapElement(element);
    }
  });

  Array.from(doc.body.querySelectorAll('*')).forEach((node) => {
    let element = node as HTMLElement;
    let tag = element.tagName.toLowerCase();

    if (tag === 'iframe') {
      const src = element.getAttribute('src') || '';
      if (!isAllowedIframeSrc(src)) {
        element.remove();
        return;
      }
    }

    if (tag === 'div' && shouldConvertDivToParagraph(element)) {
      const paragraph = doc.createElement('p');
      paragraph.innerHTML = element.innerHTML;
      element.replaceWith(paragraph);
      element = paragraph;
      tag = 'p';
    }

    Array.from(element.attributes).forEach((attr) => {
      const name = attr.name.toLowerCase();
      const value = attr.value.trim();
      const keepInternalDataId = mode === 'save' && tag === 'img' && name === 'data-id';
      const keepVideoAspectData =
        tag === 'iframe' &&
        name === 'data-von-video-aspect' &&
        (value === 'portrait' || value === 'landscape');
      const keepImageSizeData =
        tag === 'img' &&
        name === 'data-von-image-size' &&
        (value === '25' || value === '50' || value === '75' || value === '100');
      const keepImageAlignmentData =
        tag === 'img' &&
        name === 'data-von-image-align' &&
        (value === 'left' || value === 'center' || value === 'right');

      if (name === 'class' || name === 'id' || name === 'role' || name.startsWith('aria-')) {
        element.removeAttribute(attr.name);
        return;
      }

      if (
        name.startsWith('data-') &&
        !keepInternalDataId &&
        !keepVideoAspectData &&
        !keepImageSizeData &&
        !keepImageAlignmentData
      ) {
        element.removeAttribute(attr.name);
        return;
      }

      if (mode === 'paste' && name === 'style') {
        const filteredStyle = filterPasteStyles(value);
        if (filteredStyle) {
          element.setAttribute(attr.name, filteredStyle);
        } else {
          element.removeAttribute(attr.name);
        }
        return;
      }

      if ((name === 'href' || name === 'src') && /^\s*javascript:/i.test(value)) {
        element.removeAttribute(attr.name);
      }
    });

    if (mode === 'paste' && looksLikeNonContentBlock(element)) {
      element.remove();
      return;
    }
  });

  Array.from(doc.body.querySelectorAll('*'))
    .reverse()
    .forEach((node) => {
      const element = node as HTMLElement;
      const tag = element.tagName.toLowerCase();
      if (['img', 'iframe', 'br', 'hr', 'td', 'th'].includes(tag)) return;
      const text = element.textContent?.replace(/\u00A0/g, ' ').trim() || '';
      if (text || element.children.length > 0) return;
      // A space alone in bold or coloured text still separates two words.
      if (element.textContent && EDITOR_INLINE_TAGS.has(tag)) {
        // Word and browsers write a pasted single space as a non-breaking one.
        const space = element.textContent;
        element.replaceWith(
          doc.createTextNode(mode === 'paste' && space === '\u00A0' ? ' ' : space)
        );
      } else {
        element.remove();
      }
    });

  keepInlineLineBreaks(doc);
  return doc.body.innerHTML;
};
/**
 * Filters a CSS style string to keep only safe, layout-related properties.
 * Strips colors, backgrounds, font-size, etc. to maintain theme consistency & dark mode.
 */
const filterStyleProps = (styleValue: string, allowedProps: Set<string>): string => {
  if (!styleValue) return '';
  return styleValue
    .split(';')
    .map((s) => s.trim())
    .filter((s) => {
      if (!s) return false;
      if (/\burl\s*\(/i.test(s) || /\bexpression\s*\(/i.test(s)) return false;
      const prop = s.split(':')[0]?.trim().toLowerCase();
      if (!prop || prop.startsWith('mso-')) return false;
      return prop && allowedProps.has(prop);
    })
    .join('; ');
};

const filterPasteStyles = (styleValue: string): string =>
  filterStyleProps(styleValue, EDITOR_ALLOWED_PASTE_STYLE_PROPS);

/**
 * Sanitizes HTML content to prevent XSS attacks.
 * Uses DOMPurify to strip dangerous tags and attributes.
 * Inline styles are filtered to allow only the selected safe property set.
 *
 * @param content The raw HTML content string
 * @param options Optional DOMPurify configuration
 * @returns Sanitized HTML string
 */
interface SanitizeHtmlOptions extends DOMPurifyConfig {
  styleAllowlist?: Set<string>;
  sandboxedAdContent?: boolean;
  // Only opt in when the resulting markup is guaranteed to use an opaque-origin iframe.
  preserveSandboxedAdStyles?: boolean;
  trustedPluginStyles?: boolean;
}

const SAFE_IFRAME_ATTRS = [
  'allow',
  'allowfullscreen',
  'frameborder',
  'scrolling',
  'loading',
  'target',
  'style',
];

export const sanitizeHtml = (content: string, options?: SanitizeHtmlOptions): string => {
  if (!content) return '';
  const {
    styleAllowlist,
    sandboxedAdContent = false,
    preserveSandboxedAdStyles = false,
    trustedPluginStyles = false,
    ...purifyOptions
  } = options || {};
  const hasStrictAllowlist = Boolean(purifyOptions.ALLOWED_TAGS || purifyOptions.ALLOWED_ATTR);
  const config: DOMPurifyConfig = hasStrictAllowlist
    ? { ...purifyOptions }
    : {
        ADD_TAGS: ['iframe'],
        ADD_ATTR: SAFE_IFRAME_ATTRS,
        ...purifyOptions,
      };
  // Public/editor HTML is not an interactive form surface.
  if (!sandboxedAdContent)
    config.FORBID_TAGS = [
      ...new Set([
        ...(config.FORBID_TAGS || []),
        'form',
        'input',
        'button',
        'select',
        'option',
        'textarea',
      ]),
    ];
  // Stored/imported articles must not install global rules or activate application classes.
  // Keep fragment IDs and safe inline formatting; only owner-authored plugins or isolated ads
  // deliberately opt into stylesheet/class support, without loosening the other HTML policies.
  if (!sandboxedAdContent && !trustedPluginStyles) {
    config.FORBID_TAGS = [...new Set([...(config.FORBID_TAGS || []), 'style', 'link'])];
    config.FORBID_ATTR = [...new Set([...(config.FORBID_ATTR || []), 'class'])];
  }
  const activeStyleAllowlist = styleAllowlist || ALLOWED_STYLE_PROPS;

  // Hook: filter inline styles to whitelist-only safe properties
  DOMPurify.addHook('uponSanitizeAttribute', (_node, data) => {
    if (data.attrName === 'style' && !(sandboxedAdContent && preserveSandboxedAdStyles)) {
      const filtered = filterStyleProps(data.attrValue, activeStyleAllowlist);
      if (filtered) {
        data.attrValue = filtered;
      } else {
        // No safe properties remain — remove the attribute entirely
        data.attrValue = '';
        data.forceKeepAttr = false;
      }
    }
  });

  // Keep only supported link relationships and enforce new-tab safety.
  DOMPurify.addHook('afterSanitizeAttributes', (node) => {
    if (node.tagName === 'IFRAME') {
      if (!sandboxedAdContent && !isAllowedIframeSrc(node.getAttribute('src') || '')) {
        node.remove();
        return;
      }
      if (!node.hasAttribute('allowfullscreen')) node.setAttribute('allowfullscreen', '');
    }

    if (node.tagName === 'A') {
      const rel = normalizeEditorLinkRel(
        node.getAttribute('rel'),
        node.getAttribute('target') === '_blank'
      );
      if (rel) node.setAttribute('rel', rel);
      else node.removeAttribute('rel');
    }
  });

  try {
    return DOMPurify.sanitize(content, config) as unknown as string;
  } finally {
    // Clean up hooks to prevent accumulation across calls
    DOMPurify.removeHook('uponSanitizeAttribute');
    DOMPurify.removeHook('afterSanitizeAttributes');
  }
};

export const sanitizeEditorHtml = (content: string): string => {
  if (!content) return '';

  const normalized = normalizeEditorMarkup(content, 'save');
  return sanitizeHtml(normalized, {
    ADD_ATTR: [
      ...SAFE_IFRAME_ATTRS,
      'data-id',
      'data-von-video-aspect',
      'data-von-image-size',
      'data-von-image-align',
    ],
    ALLOW_DATA_ATTR: false,
    FORBID_ATTR: ['class', 'id', 'role'],
    FORBID_TAGS: [
      'html',
      'head',
      'body',
      'meta',
      'link',
      'style',
      'script',
      'noscript',
      'template',
      'svg',
      'canvas',
      'header',
      'footer',
      'nav',
      'aside',
      'form',
      'button',
      'input',
      'select',
      'option',
      'textarea',
    ],
  });
};

export const sanitizePastedHtml = (content: string): string => {
  if (!content) return '';

  const normalized = normalizeEditorMarkup(content, 'paste');
  return sanitizeHtml(normalized, {
    ADD_ATTR: [],
    ADD_TAGS: [],
    ALLOW_DATA_ATTR: false,
    ALLOWED_ATTR: EDITOR_ALLOWED_PASTE_ATTRS,
    ALLOWED_TAGS: EDITOR_ALLOWED_PASTE_TAGS,
    FORBID_ATTR: ['class', 'id', 'role'],
    FORBID_TAGS: [
      'html',
      'head',
      'body',
      'meta',
      'link',
      'style',
      'script',
      'noscript',
      'template',
      'svg',
      'canvas',
      'header',
      'footer',
      'nav',
      'aside',
      'form',
      'button',
      'input',
      'select',
      'option',
      'textarea',
    ],
  });
};

export const htmlToPlainText = (
  content?: string | null,
  options: { preserveLiteralComparisons?: boolean; preserveBlockSpacing?: boolean } = {}
): string => {
  if (!content) return '';

  let normalizedContent = content;
  if (options.preserveBlockSpacing) {
    normalizedContent = normalizedContent
      .replace(/<(script|style|noscript|template)\b[^>]*>[\s\S]*?(?:<\/\1\s*>|$)/gi, '')
      .replace(/<(br|hr)(?=[\s/>])(?:[^<>"']|"[^"]*"|'[^']*')*>/gi, ' ')
      .replace(
        /<\/(p|div|section|article|blockquote|figure|figcaption|h[1-6]|li|tr|td|th|table|ul|ol|pre|dl|dt|dd)\s*>/gi,
        ' '
      );
  }
  if (options.preserveLiteralComparisons) {
    // Match PHP description parsing: incomplete comparisons are text, not HTML tags.
    normalizedContent = normalizedContent.replace(
      /<!--[\s\S]*?(?:-->|$)|<\?[\s\S]*?(?:\?>|$)|<!DOCTYPE[^>]*>/gi,
      ''
    );
    normalizedContent = normalizedContent.replace(
      /<(?!(?=[^<>]*>)\/?[a-z][a-z0-9:-]*(?:\s*\/?>|\s+[a-z_:][a-z0-9_.:-]*\s*=|\s+(?:allowfullscreen|autoplay|checked|controls|disabled|hidden|itemscope|loop|multiple|muted|open|readonly|required|selected)(?=[\s/>])))/gi,
      '&lt;'
    );
  }
  const sanitized = DOMPurify.sanitize(normalizedContent, {
    ALLOWED_TAGS: [],
    ALLOWED_ATTR: [],
  }) as string;
  const decoder = document.createElement('textarea');
  decoder.innerHTML = sanitized;

  return decoder.value
    .replace(/\u00A0/g, ' ')
    .replace(/\s+/g, ' ')
    .trim();
};

export const hasEmbeddedVideoMarkup = (content?: string | null): boolean => {
  if (!content) return false;

  const fragment = DOMPurify.sanitize(content, {
    ALLOWED_TAGS: ['iframe', 'video', 'source'],
    ALLOWED_ATTR: ['src'],
    RETURN_DOM_FRAGMENT: true,
  }) as unknown as DocumentFragment;

  if (fragment.querySelector('video')) {
    return true;
  }

  return Array.from(fragment.querySelectorAll('iframe[src]')).some((iframe) =>
    isRecognizedVideoEmbedUrl(iframe.getAttribute('src') || '')
  );
};
/**
 * Apply lazy loading to img and iframe tags in HTML content.
 * Adds loading="lazy" attribute to enable native browser lazy loading.
 *
 * @param content The HTML content string
 * @param options Options for lazy loading
 * @returns HTML string with lazy loading applied
 */
export const applyLazyLoad = (
  content: string,
  options: { images?: boolean; iframes?: boolean } = { images: true, iframes: true }
): string => {
  if (!content) return '';

  let result = content;

  // Add loading="lazy" to img tags that don't already have it or fetchpriority
  if (options.images) {
    result = result.replace(
      /<img\s+(?![^>]*loading=)(?![^>]*fetchPriority=)/gi,
      '<img loading="lazy" '
    );
  }

  // Add loading="lazy" to iframe tags that don't already have it
  if (options.iframes) {
    result = result.replace(/<iframe\s+(?![^>]*loading=)/gi, '<iframe loading="lazy" ');
  }

  return result;
};

/**
 * Get CSRF token from backend
 * Fetches from server and caches in memory
 */
let cachedCsrfToken: string = '';

/**
 * Set CSRF token manually (e.g. after login)
 */
export const setCsrfToken = (token: string) => {
  cachedCsrfToken = token;
};

export const getCsrfToken = async (): Promise<string> => {
  // Return cached token if available
  if (cachedCsrfToken) {
    return cachedCsrfToken;
  }

  try {
    // Try to fetch from PHP backend
    const response = await fetch(`${BASE_PATH}api.php?action=get_csrf_token`);
    if (response.ok) {
      const data = await response.json();
      if (data.csrf_token) {
        cachedCsrfToken = data.csrf_token;
        return cachedCsrfToken;
      }
    }
  } catch (error) {
    console.warn('Failed to fetch CSRF token from backend:', error);
  }

  // Checking meta tag as backup (Server Side Rendering support)
  const metaToken = document.querySelector('meta[name="csrf-token"]');
  if (metaToken) {
    cachedCsrfToken = metaToken.getAttribute('content') || '';
    return cachedCsrfToken;
  }

  return ''; // Return empty if failed (Backend should reject invalid token)
};

/**
 * Get secure headers with CSRF token
 * Merges provided headers with security headers
 */
export const getSecureHeaders = (
  existingHeaders: Record<string, string> = {}
): Record<string, string> => {
  // Note: This is now synchronous, but getCsrfToken is async
  // For immediate use, we use the cached token
  // Frontend should call getCsrfToken() on app init to populate cache

  return {
    ...existingHeaders,
    'X-CSRF-TOKEN': cachedCsrfToken,
  };
};
