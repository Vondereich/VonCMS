import React, { useLayoutEffect, useRef } from 'react';
import PublicRouteLoader from '../../../components/PublicRouteLoader';

type ArticleLeadProps = React.PropsWithChildren<{
  pending: boolean;
  hasSidebar: boolean;
}>;

/** Keep the desktop sidebar below the previous lead while the next article loads. */
export default function ArticleLead({ pending, hasSidebar, children }: ArticleLeadProps) {
  const ref = useRef<HTMLDivElement>(null);
  const lastHeight = useRef(0);

  useLayoutEffect(() => {
    const element = ref.current;
    if (!element) return;
    if (pending) {
      element.style.setProperty('--article-lead-height', `${lastHeight.current}px`);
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
      className={`relative flow-root min-w-0 ${pending && hasSidebar ? 'lg:min-h-[var(--article-lead-height,0px)]' : ''}`}
    >
      {pending ? (
        <div className="pointer-events-none absolute inset-x-0 top-0">
          <PublicRouteLoader />
        </div>
      ) : (
        children
      )}
    </div>
  );
}
