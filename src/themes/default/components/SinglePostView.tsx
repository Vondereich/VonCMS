import React from 'react';
import { Post, User, Comment, SiteSettings } from '../../../types';
import { ArrowLeft } from 'lucide-react';
import {
  getPublicCategoryHref,
  getPublicHomeHref,
  getPublicProfileHref,
} from '../../../utils/siteUtils';
import { handleCrawlableLinkClick } from '../../../utils/linkEvents';

// Theme SDK
import {
  ContentRenderer,
  VpComments,
  getContentAuthorUsername,
  AuthorLink,
  ShareButtons,
  useAISummary,
  useRelatedPosts,
  formatDateTime,
  getPostPublishTimestamp,
  decodeEntities,
  sanitizeHtml,
  ArticleHero,
  type ArticlePresentation,
} from '../../shared';
import UserAvatar from './UserAvatar';

type SinglePostViewProps = {
  post: Post;
  presentation: ArticlePresentation;
  onBack: () => void;
  user: User | null;
  comments: Comment[];
  onAddComment: (postId: string, content: string) => void;
  onLikeComment: (commentId: string) => boolean | Promise<boolean>;
  onReplyComment: (commentId: string, content: string) => void;
  onLoadMoreComments?: () => Promise<void>;
  hasMoreComments?: boolean;
  commentsLoading?: boolean;
  commentsError?: string | null;
  onLogin: () => void;
  settings: SiteSettings;
  onViewProfile: (username: string) => void;
  allUsers?: User[];
  posts: Post[];
  onPostClick: (id: string) => void;
  onCategoryClick?: (category: string) => void;
  isDarkMode: boolean;
};

export const SinglePostLead: React.FC<
  Pick<
    SinglePostViewProps,
    | 'post'
    | 'presentation'
    | 'onBack'
    | 'settings'
    | 'onViewProfile'
    | 'allUsers'
    | 'onCategoryClick'
  >
> = ({ post, presentation, onBack, settings, onViewProfile, allUsers = [], onCategoryClick }) => {
  const authorUsername = getContentAuthorUsername(post);
  const authorEmail = allUsers.find((u) => u.username === authorUsername)?.email;
  const authorAvatar =
    post.author_data?.avatar || allUsers.find((u) => u.username === authorUsername)?.avatar;
  return (
    <div className="flow-root min-w-0">
      <a
        href={getPublicHomeHref()}
        onClick={(event) => handleCrawlableLinkClick(event, onBack)}
        className="flex items-center gap-3 text-neutral-400 hover:text-neutral-900 dark:hover:text-white mb-12 transition-colors group font-medium"
      >
        <div className="p-2 rounded-full bg-neutral-100 dark:bg-neutral-800 group-hover:bg-neutral-200 dark:group-hover:bg-neutral-700 transition-colors">
          <ArrowLeft size={18} className="group-hover:-translate-x-1 transition-transform" />
        </div>
        Back
      </a>

      <header className="mb-12 text-center lg:text-left">
        <div className="flex items-center justify-center lg:justify-start gap-4 text-sm font-bold mb-8 uppercase tracking-widest">
          <a
            href={getPublicCategoryHref(post.category)}
            className="px-4 py-1.5 bg-neutral-100 dark:bg-neutral-800 rounded-full text-primary-600 dark:text-primary-400 cursor-pointer hover:bg-primary-100 dark:hover:bg-primary-900/40 transition-colors"
            onClick={(event) =>
              handleCrawlableLinkClick(event, () => onCategoryClick?.(post.category))
            }
          >
            {post.category}
          </a>
          <span className="text-neutral-300">•</span>
          <span>{post.readTime || '5 min read'}</span>
        </div>
        <h1
          id="default-post-title"
          className="text-2xl sm:text-3xl md:text-4xl lg:text-5xl font-extrabold text-neutral-900 dark:text-white mb-10 leading-[1.15] wrap-anywhere"
        >
          {decodeEntities(post.title)}
        </h1>
        <div className="flex flex-col sm:flex-row items:center justify-center lg:justify-start gap-6 pt-8 border-t border-neutral-100 dark:border-neutral-800">
          <div className="flex items-center gap-4">
            <AuthorLink
              author={post}
              href={getPublicProfileHref(authorUsername)}
              onClick={(event) =>
                handleCrawlableLinkClick(event, () => onViewProfile(authorUsername))
              }
              aria-label={`View ${post.author}'s profile`}
            >
              <UserAvatar
                name={post.author}
                url={authorAvatar}
                email={authorEmail}
                size="w-12 h-12"
                className="cursor-pointer hover:opacity-80 shadow-md border-2 border-white dark:border-neutral-800"
              />
            </AuthorLink>
            <div className="text-left">
              <AuthorLink
                author={post}
                href={getPublicProfileHref(authorUsername)}
                className="font-bold text-neutral-900 dark:text-white cursor-pointer hover:text-primary-600 transition-colors"
                onClick={(event) =>
                  handleCrawlableLinkClick(event, () => onViewProfile(authorUsername))
                }
              >
                {post.author}
              </AuthorLink>
              <p className="text-xs text-neutral-500 uppercase tracking-wide">Main Author</p>
            </div>
          </div>
          <div className="hidden sm:block h-10 w-px bg-neutral-200 dark:bg-neutral-800"></div>
          <div className="text-left">
            <p className="font-bold text-neutral-900 dark:text-white">
              {formatDateTime(
                getPostPublishTimestamp(post),
                settings.timeZone,
                settings.dateFormat
              )}
            </p>
            <p className="text-xs text-neutral-500 uppercase tracking-wide">Post Date</p>
          </div>
        </div>
      </header>

      <ArticleHero
        post={post}
        presentation={presentation}
        className="mb-10"
        frameClassName="rounded-2xl shadow-lg"
      />
    </div>
  );
};

export const SinglePostBody: React.FC<Pick<SinglePostViewProps, 'presentation' | 'settings'>> = ({
  presentation,
  settings,
}) => (
  <ContentRenderer
    articleMedia
    mediaPerformance={settings.media?.performance}
    html={sanitizeHtml(presentation.bodyHtml)}
    className="prose prose-lg md:prose-xl dark:prose-invert max-w-none prose-headings:font-bold prose-headings:text-neutral-900 dark:prose-headings:text-white prose-p:text-neutral-600 dark:prose-p:text-neutral-200 prose-p:leading-loose prose-p:font-light prose-img:rounded-2xl prose-img:shadow-lg"
    style={
      {
        '--tw-prose-links': 'var(--color-primary)',
      } as React.CSSProperties & { '--tw-prose-links': string }
    }
  />
);

const SinglePostView: React.FC<
  Omit<SinglePostViewProps, 'onBack' | 'allUsers' | 'onCategoryClick'>
> = ({
  post,
  presentation,
  user,
  comments,
  onAddComment,
  onLikeComment,
  onReplyComment,
  onLoadMoreComments,
  hasMoreComments,
  commentsLoading,
  commentsError,
  onLogin,
  settings,
  onViewProfile,
  posts,
  onPostClick,
  isDarkMode,
}) => {
  // Plugin Hooks (v1.9.9)
  const { component: aiSummary, position: aiSummaryPos } = useAISummary(
    settings,
    post.content || ''
  ) || {
    component: null,
    position: 'top',
  };
  const relatedPosts = useRelatedPosts(settings, post, posts, (p) => onPostClick(p.id), {
    primary: settings.theme.primaryColor || '#0ea5ff',
    surface: isDarkMode ? '#1a1a1a' : '#ffffff',
    surfaceAlt: isDarkMode ? '#121212' : '#f8fafc',
    border: isDarkMode ? '#2a2a2a' : '#e2e8f0',
    text: isDarkMode ? '#E5E7EB' : '#1e293b',
    textSecondary: isDarkMode ? '#9CA3AF' : '#64748b',
  });

  return (
    <article aria-labelledby="default-post-title">
      {/* Share buttons (top) — rendered if admin selected top placement */}
      {settings.sharePlacement === 'top' && (
        <div className="mb-8">
          <ShareButtons
            url={typeof window !== 'undefined' ? window.location.href : ''}
            title={decodeEntities(post.title)}
          />
        </div>
      )}

      {/* AI Summary Plugin */}
      {aiSummaryPos === 'top' && aiSummary}

      <SinglePostBody presentation={presentation} settings={settings} />
      {aiSummaryPos === 'bottom' && aiSummary}

      {/* Share buttons (bottom) — rendered if placement is not 'none' */}
      {settings.sharePlacement !== 'none' && settings.sharePlacement !== 'top' && (
        <div className="mt-12 pt-8 border-t border-neutral-100 dark:border-neutral-800">
          <ShareButtons
            url={typeof window !== 'undefined' ? window.location.href : ''}
            title={decodeEntities(post.title)}
          />
        </div>
      )}

      {/* Keywords/Tags Section */}
      {post.keywords && (
        <div className="mt-12 pt-8 border-t border-neutral-100 dark:border-neutral-800">
          <h4 className="text-sm font-bold uppercase tracking-widest text-neutral-500 dark:text-neutral-400 mb-4">
            Tags
          </h4>
          <div className="flex flex-wrap gap-2">
            {post.keywords.split(',').map((keyword, idx) => (
              <span
                key={idx}
                className="px-4 py-2 text-sm font-medium rounded-full bg-neutral-100 dark:bg-neutral-800 text-neutral-600 dark:text-neutral-300 hover:bg-primary-100 dark:hover:bg-primary-900/30 hover:text-primary-700 dark:hover:text-primary-400 transition-colors cursor-pointer"
              >
                {keyword.trim()}
              </span>
            ))}
          </div>
        </div>
      )}

      {/* Related Posts Plugin */}
      {relatedPosts}

      {/* USING NEW VpComments COMPONENT */}
      <VpComments
        comments={comments.filter((c) => String(c.postId) === String(post.id))}
        user={user}
        onAddComment={(content) => onAddComment(post.id, content)}
        onLikeComment={onLikeComment}
        onReplyComment={onReplyComment}
        onLoadMoreComments={onLoadMoreComments}
        hasMoreComments={hasMoreComments}
        commentsLoading={commentsLoading}
        commentsError={commentsError}
        onLogin={onLogin}
        settings={settings}
        onViewProfile={onViewProfile}
        id="default-comments"
        themeColors={{
          primary: settings.theme.primaryColor || '#0ea5ff',
          surface: isDarkMode ? '#171717' : '#ffffff',
          surfaceAlt: isDarkMode ? '#0a0a0a' : '#f8fafc',
          border: isDarkMode ? '#262626' : '#e2e8f0',
          text: isDarkMode ? '#fafafa' : '#0f172a',
          textSecondary: isDarkMode ? '#a3a3a3' : '#64748b',
        }}
      />
    </article>
  );
};

export default SinglePostView;
