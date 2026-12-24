import React from 'react';
import ThemeSkeleton from './ThemeSkeleton';

type ArticleLeadProps = React.PropsWithChildren<{ pending: boolean }>;

/**
 * Full-width article header above the reading column and sidebar. While an article loads, pass
 * the pending or placeholder post so its own header holds the space.
 */
export default function ArticleLead({ pending, children }: ArticleLeadProps) {
  return (
    <div data-voncms-article-lead className="relative flow-root min-w-0">
      <ThemeSkeleton active={pending} variant="article">
        {children}
      </ThemeSkeleton>
    </div>
  );
}
