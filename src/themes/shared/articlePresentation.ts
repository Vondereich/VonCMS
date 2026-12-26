import { useMemo } from 'react';
import { hasEmbeddedVideoMarkup, sanitizeHtml } from '../../utils/security';

export interface ArticlePresentation {
  showHero: boolean;
  bodyHtml: string;
  alt?: string;
  caption?: string;
  captionAlign?: string;
  figureId?: string;
  imageId?: string;
  captionId?: string;
  link?: { href: string; target?: string; rel?: string; id?: string };
}

// Only move self-contained media. Preserve text, galleries and other complex article markup.
function containsOnly(parent: Element, allowed: Element[]): boolean {
  return Array.from(parent.childNodes).every(
    (node) =>
      allowed.includes(node as Element) || (node.nodeType === 3 && !node.textContent?.trim())
  );
}

// Compare the file, not its address: a saved upload keeps the scheme, domain and folder of its day.
function imageIdentity(value: string): string {
  try {
    const { host, pathname, search } = new URL(value, document.baseURI);
    const upload = pathname.lastIndexOf('/uploads/');
    return upload >= 0 ? pathname.slice(upload) : host + pathname + search;
  } catch {
    return value;
  }
}

function resolveArticlePresentation(image: string, content: string): ArticlePresentation {
  const original = { showHero: !!image, bodyHtml: content };
  if (!image || typeof document === 'undefined') return original;
  if (hasEmbeddedVideoMarkup(content)) return { ...original, showHero: false };

  // A template is inert. Sanitized markup is used only for the rendered article projection.
  const template = document.createElement('template');
  template.innerHTML = sanitizeHtml(content);
  const featured = imageIdentity(image);
  const matching = Array.from(template.content.querySelectorAll('img')).find((node) => {
    const src = node.getAttribute('src');
    return !!src && imageIdentity(src) === featured;
  });
  if (!matching) return original;

  const anchor = matching.parentElement?.tagName === 'A' ? matching.parentElement : null;
  if (anchor && !containsOnly(anchor, [matching])) return { ...original, showHero: false };
  const media = anchor || matching;
  const parent = media.parentElement;
  const caption =
    parent?.tagName === 'FIGURE' ? parent.querySelector<HTMLElement>(':scope > figcaption') : null;
  const standalone =
    parent &&
    ['FIGURE', 'P', 'DIV'].includes(parent.tagName) &&
    containsOnly(parent, caption ? [media, caption] : [media]);
  // Do not extract an image embedded in a sentence, gallery or complex nested figure.
  if (parent && !standalone) return { ...original, showHero: false };

  const href = anchor?.getAttribute('href');
  const block = standalone ? parent : media;
  // A seemingly standalone block can still be part of a linked card, gallery, or table.
  if (block.parentElement?.closest('a, figure, table, ul, ol, blockquote, pre, details, picture')) {
    return { ...original, showHero: false };
  }
  const result: ArticlePresentation = {
    showHero: true,
    bodyHtml: '',
    alt: matching.getAttribute('alt') ?? undefined,
    caption: caption?.innerHTML,
    // The editor aligns the image source on the figure, which stays behind when the image moves.
    captionAlign: caption?.style.textAlign || parent?.style.textAlign || undefined,
    figureId: standalone ? parent.id || undefined : undefined,
    imageId: matching.id || undefined,
    captionId: caption?.id || undefined,
    link: href
      ? {
          href,
          target: anchor?.getAttribute('target') ?? undefined,
          rel: anchor?.getAttribute('rel') ?? undefined,
          id: anchor?.id || undefined,
        }
      : undefined,
  };
  block.remove();
  result.bodyHtml = template.innerHTML;
  return result;
}

export function useArticlePresentation(image?: string, content?: string): ArticlePresentation {
  return useMemo(() => resolveArticlePresentation(image || '', content || ''), [image, content]);
}
