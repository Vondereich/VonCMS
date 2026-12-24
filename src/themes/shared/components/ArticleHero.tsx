import React, { useState } from 'react';
import { getResponsiveImageAttributes } from '../../../utils/siteUtils';
import { decodeEntities } from '../../../utils/textUtils';
import { sanitizeHtml } from '../../../utils/security';
import type { Post } from '../../../types';
import { useIsSkeleton } from '../../../components/skeletonContext';
import type { ArticlePresentation } from '../articlePresentation';

type ArticleHeroProps = React.PropsWithChildren<{
  post: Post;
  presentation: ArticlePresentation;
  className?: string;
  frameClassName?: string;
  frameStyle?: React.CSSProperties;
}>;

export default function ArticleHero({
  post,
  presentation,
  className = '',
  frameClassName = '',
  frameStyle,
  children,
}: ArticleHeroProps) {
  const isSkeleton = useIsSkeleton();
  const [settledSource, setSettledSource] = useState('');
  if (!presentation.showHero) return null;
  if (isSkeleton) {
    return (
      <figure className={className}>
        <div
          className={`relative w-full aspect-video overflow-hidden ${frameClassName}`}
          style={frameStyle}
        >
          <span
            className="voncms-theme-image-placeholder is-loading"
            data-voncms-skeleton-hero
            aria-hidden="true"
          />
        </div>
      </figure>
    );
  }
  const { link, alt, caption, captionAlign } = presentation;
  const imageAttributes = getResponsiveImageAttributes(post, 'wideArticleHero');
  const source = `${post.id}\u0000${imageAttributes.src ?? ''}`;
  const settle = () => setSettledSource(source);
  const image = (
    <img
      id={presentation.imageId}
      data-voncms-article-hero
      key={source}
      {...imageAttributes}
      alt={alt ?? decodeEntities(post.title)}
      loading="eager"
      fetchPriority="high"
      onLoad={settle}
      onError={settle}
      className="w-full h-full object-cover"
    />
  );
  return (
    <figure id={presentation.figureId} className={className}>
      <div
        className={`relative w-full aspect-video overflow-hidden ${frameClassName}`}
        style={frameStyle}
      >
        <span
          className={`voncms-theme-image-placeholder ${settledSource === source ? 'is-loaded' : 'is-loading'}`}
          aria-hidden="true"
        />
        {children}
        {link ? (
          <a {...link} className="block h-full w-full">
            {image}
          </a>
        ) : (
          <button
            type="button"
            data-voncms-hero-trigger
            aria-label={`Open image: ${alt || decodeEntities(post.title)}`}
            className="block h-full w-full cursor-zoom-in focus-visible:outline-2 focus-visible:outline-offset-[-2px]"
          >
            {image}
          </button>
        )}
      </div>
      {caption && (
        <figcaption
          id={presentation.captionId}
          className="mt-2 text-xs italic opacity-75"
          style={{ textAlign: (captionAlign || 'center') as React.CSSProperties['textAlign'] }}
          // nosemgrep: react-dangerouslysetinnerhtml -- caption HTML uses the public content sanitizer.
          dangerouslySetInnerHTML={{ __html: sanitizeHtml(caption) }}
        />
      )}
    </figure>
  );
}
