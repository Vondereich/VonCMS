import React from 'react';
import type { Post } from '../../../types';
import { SkeletonContext } from '../../../components/skeletonContext';

type ThemeSkeletonProps = React.PropsWithChildren<{
  /** Pass the loading state. When false the children render untouched, without a wrapper. */
  active: boolean;
  /** Use `article-body` for text drawn apart from its header; only the header is announced. */
  variant?: 'list' | 'article' | 'article-body';
  label?: string;
  className?: string;
}>;

/**
 * Loading state drawn from the theme's own markup. Wrap the real cards or article header and
 * feed them placeholder posts: text becomes grey lines and images become grey frames, so the
 * loading layout always follows the design and never needs a second copy.
 */
const ThemeSkeleton: React.FC<ThemeSkeletonProps> = ({
  active,
  variant = 'list',
  label = variant === 'list' ? 'Loading stories' : 'Loading article',
  className = '',
  children,
}) => {
  if (!active) return <>{children}</>;
  const status =
    variant === 'article-body'
      ? {}
      : { role: 'status', 'aria-label': label, 'aria-busy': true as const };
  return (
    <div
      className={`voncms-skeleton ${className}`.trim()}
      data-voncms-skeleton={variant}
      {...status}
    >
      {/* Placeholder links and buttons must not be reachable. */}
      <div aria-hidden="true" inert>
        <SkeletonContext value={true}>{children}</SkeletonContext>
      </div>
      <span className="voncms-skeleton-sweep" aria-hidden="true" />
    </div>
  );
};

/** Placeholder posts with ordinary text lengths. They are only ever drawn as grey lines. */
export const skeletonPosts = (count: number): Post[] =>
  Array.from({ length: count }, (_, index) => ({
    id: `skeleton-${index}`,
    slug: `skeleton-${index}`,
    title: 'Loading the headline of this article for the reader now',
    excerpt:
      'Loading the short introduction of this article. It fills the same lines as a normal excerpt on a card, so the cards below keep their place on the page.',
    content: '',
    image: 'skeleton',
    status: 'published',
    category: 'Loading',
    author: 'Loading',
    author_data: { username: 'loading' },
    createdAt: '2026-01-01T00:00:00Z',
    updatedAt: '2026-01-01T00:00:00Z',
    readTime: '5 min read',
  }));

/** The article shown in a header: the real one, else its card data, else a placeholder. */
export const getArticleLeadPost = (selectedPost: Post | null, pendingPost?: Post | null): Post =>
  selectedPost ?? pendingPost ?? skeletonPosts(1)[0];

export default ThemeSkeleton;
