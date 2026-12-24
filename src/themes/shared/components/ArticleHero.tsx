import React from 'react';
import { getResponsiveImageAttributes } from '../../../utils/siteUtils';
import { decodeEntities } from '../../../utils/textUtils';
import { sanitizeHtml } from '../../../utils/security';
import type { Post } from '../../../types';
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
  if (!presentation.showHero) return null;
  const { link, alt, caption, captionAlign } = presentation;
  const image = (
    <img
      id={presentation.imageId}
      data-voncms-article-hero
      {...getResponsiveImageAttributes(post, 'wideArticleHero')}
      alt={alt ?? decodeEntities(post.title)}
      loading="eager"
      fetchPriority="high"
      className="w-full h-full object-cover"
    />
  );
  return (
    <figure id={presentation.figureId} className={className}>
      <div className={`w-full aspect-video overflow-hidden ${frameClassName}`} style={frameStyle}>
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
