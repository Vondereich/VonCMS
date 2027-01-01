import { useContext, useLayoutEffect, useMemo, useRef, useState, type RefObject } from 'react';
import { ArticleTocContext } from '../components/articleTocContext';
import { buildArticleToc, findHeadingByHash, type ArticleToc } from '../utils/articleToc';
import { sanitizeHtml } from '../utils/security';

const NO_IDS: ReadonlySet<string> = new Set();

/**
 * Contents box data for the article in `rootRef`, or null when the feature does not apply.
 * Links stay ordinary #targets, so the browser itself handles clicks, Back and Forward.
 */
export function useArticleToc(
  isArticle: boolean,
  html: string,
  rootRef: RefObject<HTMLElement | null>
): ArticleToc | null {
  const visit = useContext(ArticleTocContext);
  const isEnabled = !!visit && isArticle && !!html;
  const [reservedIds, setReservedIds] = useState(NO_IDS);
  const followedPath = useRef('');
  const toc = useMemo(
    () =>
      isEnabled
        ? buildArticleToc(sanitizeHtml(html), {
            pageUrl: window.location.origin + window.location.pathname,
            reservedIds,
          })
        : null,
    [html, isEnabled, reservedIds]
  );

  useLayoutEffect(() => {
    const root = rootRef.current;
    if (!toc || !root) return;

    // The ids around the article are only known once the page is drawn. Move a heading that
    // shares one before anything is painted.
    const taken = Array.from(root.querySelectorAll(':is(h1, h2, h3, h4, h5, h6)[id]'))
      .map((heading) => heading.id)
      .filter((id) =>
        Array.from(document.querySelectorAll(`[id="${CSS.escape(id)}"]`)).some(
          (element) => !root.contains(element)
        )
      );
    if (taken.length > 0) {
      setReservedIds((current) => new Set([...current, ...taken]));
      return;
    }

    // The browser looked for the #target before the article arrived. Go there once per article.
    const { pathname, hash } = window.location;
    if (followedPath.current === pathname) return;
    followedPath.current = pathname;
    if (hash && visit === 'visit')
      findHeadingByHash(root, hash)?.scrollIntoView({ behavior: 'instant' });
  }, [rootRef, toc, visit]);

  return toc;
}
