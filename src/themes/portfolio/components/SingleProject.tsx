import { Post } from '../../../types';
import { ThemeLayoutProps } from '../../types';
import { getPublicHomeHref } from '../../../utils/siteUtils';
import { handleCrawlableLinkClick } from '../../../utils/linkEvents';

// Theme SDK
import {
  ContentRenderer,
  VpComments,
  ShareButtons,
  useAISummary,
  useRelatedPosts,
  decodeEntities,
  ArticleHero,
  useArticlePresentation,
  formatDateTime,
  getPostPublishTimestamp,
} from '../../shared';
import { PortfolioColors } from '../portfolioTheme';

type SingleProjectProps = Pick<
  ThemeLayoutProps,
  | 'comments'
  | 'user'
  | 'onAddComment'
  | 'onLikeComment'
  | 'onReplyComment'
  | 'onLoadMoreComments'
  | 'hasMoreComments'
  | 'commentsLoading'
  | 'commentsError'
  | 'onLogin'
  | 'settings'
  | 'onViewProfile'
  | 'posts'
  | 'onPostClick'
> & {
  project: Post;
  colors: PortfolioColors;
  onBack: () => void;
};

// ===== PROJECT TEXT =====
export const ProjectBody = ({
  project,
  colors,
  settings,
}: Pick<SingleProjectProps, 'project' | 'colors' | 'settings'>) => {
  const articlePresentation = useArticlePresentation(project.image, project.content);
  return (
    <ContentRenderer
      className="prose prose-lg dark:prose-invert max-w-none"
      // The floating Back button sits below the menu, so a linked title needs more room.
      style={{ color: colors.text, '--voncms-scroll-offset': '9rem' } as React.CSSProperties}
      articleMedia
      mediaPerformance={settings.media?.performance}
      html={articlePresentation.bodyHtml}
    />
  );
};

// ===== PROJECT HEADER =====
export const ProjectLead = ({
  project,
  colors,
  settings,
  onBack,
}: Pick<SingleProjectProps, 'project' | 'colors' | 'settings' | 'onBack'>) => {
  const articlePresentation = useArticlePresentation(project.image, project.content);
  return (
    <>
      {/* Back button - Floating */}
      <a
        href={getPublicHomeHref()}
        onClick={(event) => handleCrawlableLinkClick(event, onBack)}
        className="fixed top-24 left-6 z-20 flex items-center gap-2 px-4 py-2 rounded-full text-white bg-black/30 backdrop-blur-xs hover:bg-black/50 transition-colors"
      >
        <svg className="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
          <path strokeLinecap="round" strokeLinejoin="round" strokeWidth={2} d="M15 19l-7-7 7-7" />
        </svg>
        Back
      </a>

      {/* Header Section */}
      <header className="relative py-32 px-6 md:px-16 text-center">
        <div
          className="absolute inset-0"
          style={{ background: colors.gradientDark, opacity: 0.95 }}
        />
        <div className="max-w-7xl mx-auto relative z-10">
          {project.category && (
            <span
              className="inline-block px-4 py-2 rounded-full text-sm font-medium text-white mb-4"
              style={{ background: `${colors.accent}CC` }}
            >
              {project.category}
            </span>
          )}
          <h1
            className="text-2xl sm:text-3xl md:text-4xl lg:text-5xl font-bold mb-4 wrap-anywhere"
            style={{ color: colors.text }}
          >
            {decodeEntities(project.title)}
          </h1>
          <div className="flex items-center justify-center gap-4">
            <div>
              <p className="text-sm" style={{ color: colors.textSecondary }}>
                {project.author} •{' '}
                {formatDateTime(
                  getPostPublishTimestamp(project),
                  settings.timeZone,
                  settings.dateFormat
                )}{' '}
                • {project.readTime || '5 min read'}
              </p>
            </div>
          </div>
        </div>
      </header>

      <ArticleHero
        post={project}
        presentation={articlePresentation}
        className="max-w-7xl mx-auto px-6 -mt-16 mb-16 relative z-10"
        frameClassName="rounded-2xl shadow-2xl"
      />
    </>
  );
};

// ===== SINGLE PROJECT VIEW =====
const SingleProject = ({
  project,
  colors,
  onBack,
  comments,
  user,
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
  posts, // Added
  onPostClick, // Added
}: SingleProjectProps) => {
  // Plugin Hooks (v1.9.9)
  const { component: aiSummary, position: aiSummaryPos } = useAISummary(
    settings,
    project.content || ''
  ) || { component: null, position: 'top' };
  const relatedPosts = useRelatedPosts(
    settings,
    project,
    posts || [],
    (p) => onPostClick && onPostClick(p.id),
    {
      primary: colors.accent,
      secondary: colors.textSecondary,
      surface: colors.bgSecondary,
      surfaceAlt: colors.bgTertiary,
      border: colors.cardBorder,
      text: colors.text,
      textSecondary: colors.textMuted,
    }
  );

  return (
    <article style={{ background: colors.bg }} className="min-h-screen">
      <ProjectLead project={project} colors={colors} settings={settings} onBack={onBack} />

      {/* AI Summary Plugin */}
      {aiSummaryPos === 'top' && aiSummary}

      {/* Content */}
      <div className="max-w-4xl mx-auto px-6 py-16">
        {/* Share Buttons (Top) */}
        {settings.sharePlacement === 'top' && (
          <div className="mb-8">
            <ShareButtons
              title={decodeEntities(project.title)}
              url={window.location.href}
              className="justify-start"
            />
          </div>
        )}

        <ProjectBody project={project} colors={colors} settings={settings} />
        {aiSummaryPos === 'bottom' && aiSummary}

        {/* Tags */}
        {project.keywords && (
          <div className="mt-8 pt-8 border-t" style={{ borderColor: colors.cardBorder }}>
            <div className="flex flex-wrap gap-2">
              {project.keywords.split(',').map((tag: string, i: number) => (
                <span
                  key={i}
                  className="px-3 py-1.5 text-sm rounded-full"
                  style={{ background: colors.bgTertiary, color: colors.textSecondary }}
                >
                  #{tag.trim()}
                </span>
              ))}
            </div>
          </div>
        )}
      </div>

      {/* Related Posts Plugin */}
      <div className="max-w-4xl mx-auto px-6 pb-8">{relatedPosts}</div>

      {/* Comments Section */}
      <div className="max-w-4xl mx-auto px-6 pb-16">
        {/* Share Buttons (Bottom) */}
        {(settings.sharePlacement === 'bottom' || !settings.sharePlacement) && (
          <div className="max-w-4xl mx-auto px-6 mb-8">
            <ShareButtons
              title={decodeEntities(project.title)}
              url={window.location.href}
              className="justify-start"
            />
          </div>
        )}

        <hr className="my-12 border-t" style={{ borderColor: colors.cardBorder }} />
        <VpComments
          comments={comments}
          user={user}
          onAddComment={(content: string) => onAddComment(project.id, content)}
          onLikeComment={onLikeComment}
          onReplyComment={onReplyComment}
          onLoadMoreComments={onLoadMoreComments}
          hasMoreComments={hasMoreComments}
          commentsLoading={commentsLoading}
          commentsError={commentsError}
          onLogin={onLogin}
          settings={settings}
          onViewProfile={onViewProfile}
          themeColors={{
            surface: colors.bgSecondary,
            surfaceAlt: colors.bgTertiary,
            border: colors.cardBorder,
            text: colors.text,
            textSecondary: colors.textSecondary,
            primary: colors.accent,
          }}
          id="portfolio-comments"
        />
      </div>
    </article>
  );
};

export default SingleProject;
