import React, { useLayoutEffect, useRef } from 'react';
import PublicRouteLoader from '../../../components/PublicRouteLoader';

type ArticleLeadProps = React.PropsWithChildren<{
  pending: boolean;
  hasSidebar: boolean;
}>;

/**
 * Hold the article header's space while the next article loads. The spinner sits in the
 * featured image area, and the desktop sidebar stays below the lead instead of moving up.
 */
export default function ArticleLead({ pending, hasSidebar, children }: ArticleLeadProps) {
  const ref = useRef<HTMLDivElement>(null);
  const lastHeight = useRef(0);

  useLayoutEffect(() => {
    const element = ref.current;
    if (!element) return;
    if (pending) {
      if (lastHeight.current > 0) {
        element.style.setProperty('--article-lead-height', `${lastHeight.current}px`);
      }
      return;
    }
    const measure = () => {
      lastHeight.current = element.getBoundingClientRect().height;
    };
    measure();
    if (typeof ResizeObserver === 'undefined') return;
    const observer = new ResizeObserver(measure);
    observer.observe(element);
    return () => observer.disconnect();
  }, [pending]);

  return (
    <div
      ref={ref}
      data-voncms-article-lead
      className={`relative flow-root min-w-0 ${pending && hasSidebar ? 'lg:h-[var(--article-lead-height,auto)]' : ''}`}
    >
      {pending ? (
        <div className="voncms-article-lead-pending">
          <div className="voncms-article-lead-line w-24" />
          <div className="voncms-article-lead-line is-title w-4/5" />
          <div className="voncms-article-lead-line w-48" />
          <div data-voncms-article-lead-frame className="voncms-article-lead-frame">
            <span className="voncms-theme-image-placeholder is-loading" aria-hidden="true" />
            <PublicRouteLoader />
          </div>
        </div>
      ) : (
        children
      )}
    </div>
  );
}
