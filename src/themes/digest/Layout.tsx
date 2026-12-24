import PublicRouteLoader from '../../components/PublicRouteLoader';
import React, { useState, useMemo } from 'react';
import { NavItem } from '../../types';
import { Menu, X, ChevronLeft, Search, ChevronDown, Moon, Sun } from 'lucide-react';
import { ThemeLayoutProps } from '../types';
import {
  getOverflowNavigationItems,
  getVisibleNavigationItems,
  shouldUseTabletBurgerMenu,
} from '../../utils/navigation';
import { getPublicHomeHref, isPublicHomeTarget, getPublicProfileHref } from '../../utils/siteUtils';
import { handleCrawlableLinkClick } from '../../utils/linkEvents';
import ThemeLogo from '../shared/components/ThemeLogo';
import PublicNavigationLink from '../shared/components/PublicNavigationLink';

// Theme SDK
import {
  VonSEO,
  ContentRenderer,
  VpComments,
  getContentAuthorUsername,
  AuthorLink,
  VpSidebarWidget,
  StickySidebar,
  ArticleLead,
  VonNewsletter,
  ShareButtons,
  LoadMoreButton,
  VonLogo,
  usePublicProfile,
  useAdsPopup,
  PUBLIC_SEARCH_MAX_LENGTH,
  normalizePublicSearchInput,
  usePublicPostsQuery,
  ThemeSkeleton,
  getArticleLeadPost,
  skeletonPosts,
  PublicDiscoveryRefreshStatus,
  hasActiveSidebarContent,
  useAISummary,
  useRelatedPosts,
  decodeEntities,
  sanitizeHtml,
  ArticleHero,
  useArticlePresentation,
  AdBlock,
  VonPopupAd,
  formatDateTime,
  getPostPublishTimestamp,
} from '../shared';
import {
  getHeaderIdentityState,
  getSameSiteCategoryNavigation,
  normalizeSiteUrl,
} from '../../utils/siteUtils';
import { isSystemPluginActive } from '../../utils/pluginRuntime';
import { DigestSettings, defaultDigestSettings, getColors } from './digestTheme';
import DigestThemeStyles from './components/DigestThemeStyles';
import TrendingTicker from './components/TrendingTicker';
import DigestAvatar from './components/DigestAvatar';
import CategoryBadge from './components/CategoryBadge';
import DigestHero from './components/DigestHero';
import DigestCard from './components/DigestCard';
import DigestFooter from './components/DigestFooter';
import DigestProfile from './components/DigestProfile';

// ==========================================
// DIGEST THEME v1.0
// Modern Magazine Theme
// ==========================================

// ==========================================
// MAIN LAYOUT COMPONENT
// ==========================================

const DigestLayout: React.FC<ThemeLayoutProps> = ({
  posts,
  pages = [],
  settings,
  isDarkMode,
  toggleDarkMode,
  onPostClick,
  currentView,
  selectedPost,
  selectedPage,
  onBackToHome,
  onPageClick,
  user,
  isAuthLoading = false,
  isRoutePending = false,
  isPostRoutePending = false,
  pendingPost,
  onLogin,
  onLogout,
  onNavigateAdmin,
  onViewProfile,
  comments,
  onAddComment,
  onLikeComment,
  onReplyComment,
  onLoadMoreComments,
  hasMoreComments,
  commentsLoading,
  commentsError,
  selectedProfile,
  selectedCategory,
  onCategoryClick,
  allUsers,
  onUpdateUser,
  publicSearchQuery = '',
  onPublicSearchChange,
}) => {
  // Theme settings
  const digestSettings: DigestSettings = { ...defaultDigestSettings, ...settings.theme?.digest };
  const colors = getColors(isDarkMode, digestSettings.accentColor);
  const digestRootStyle = {
    background: colors.background,
    '--color-primary': colors.accent,
    '--digest-accent': colors.accent,
  } as React.CSSProperties & {
    '--color-primary': string;
    '--digest-accent': string;
  };
  const shouldRenderVonSEO = !isRoutePending && isSystemPluginActive(settings, 'vp_von_seo');

  // State
  const searchQuery = publicSearchQuery;
  const postsPerPage = settings.postsPerPage || 6;
  const [isMobileMenuOpen, setIsMobileMenuOpen] = useState(false);
  const [showUserDropdown, setShowUserDropdown] = useState(false);

  const [showMoreDropdown, setShowMoreDropdown] = useState(false);

  const navigationItems = settings.navigation || [];
  const visibleNavigationItems = getVisibleNavigationItems(navigationItems);
  const overflowNavigationItems = getOverflowNavigationItems(navigationItems);
  const useTabletBurgerMenu = shouldUseTabletBurgerMenu(navigationItems);
  const desktopNavigationClassName = `${
    useTabletBurgerMenu ? 'hidden lg:flex' : 'hidden md:flex'
  } items-center gap-6`;
  const compactNavigationClassName = useTabletBurgerMenu ? 'lg:hidden' : 'md:hidden';

  const handleReturnHome = () => {
    onBackToHome();
  };

  const handleSearchChange = (query: string) => onPublicSearchChange?.(query);

  // Shared Hooks (v1.9.5)
  const { showPopup, closePopup } = useAdsPopup(settings.ads, currentView, 5000);
  const { targetProfile } = usePublicProfile(selectedProfile, allUsers, settings.adminProfile);

  // Published posts
  const publishedPosts = useMemo(() => posts.filter((p) => p.status === 'published'), [posts]);

  // Filter by category
  const categoryFilteredPosts = useMemo(
    () =>
      selectedCategory
        ? publishedPosts.filter((p) => p.category === selectedCategory)
        : publishedPosts,
    [selectedCategory, publishedPosts]
  );

  const publicPosts = usePublicPostsQuery({
    initialPosts: categoryFilteredPosts,
    category: selectedCategory,
    search: searchQuery,
    limit: postsPerPage,
    enabled: currentView === 'home' || currentView === 'category',
  });

  const displayedPosts = publicPosts.posts;

  const hasActiveSearch = searchQuery.trim().length > 0;
  const searchResultsAreExact = publicPosts.meta?.totalIsExact !== false;
  const visibleSearchCount = publicPosts.posts.length;
  const searchResultsCount = searchResultsAreExact ? publicPosts.total : visibleSearchCount;
  const visibleSearchLabel = visibleSearchCount === 1 ? 'result' : 'results';
  const searchResultsLabel = searchResultsCount === 1 ? 'result' : 'results';
  const searchResultsCopy = searchResultsAreExact
    ? `${searchResultsCount} ${searchResultsLabel} found`
    : publicPosts.hasMore
      ? `Showing first ${visibleSearchCount} results`
      : `Showing ${visibleSearchCount} ${visibleSearchLabel}`;
  const categoryArticlesLabel = displayedPosts.length === 1 ? 'article' : 'articles';

  // Load More Logic
  const paginatedPosts = publicPosts.posts;
  const hasMorePosts = publicPosts.hasMore;
  const handleLoadMore = publicPosts.loadMore;
  const loadingMore = publicPosts.loadingMore;
  const isSearching = publicPosts.isLoading;
  const isCategoryRefreshing =
    Boolean(selectedCategory) && publicPosts.isLoading && displayedPosts.length > 0;

  const isInitialDiscoveryLoading = isSearching && paginatedPosts.length === 0;
  const showHero = digestSettings.showHero && !searchQuery && !selectedCategory;
  const listPosts = isInitialDiscoveryLoading
    ? skeletonPosts(digestSettings.gridColumns * 2 + (showHero ? 1 : 0))
    : paginatedPosts;

  // Hero article (first post when not searching)
  const heroArticle = showHero && listPosts[0];
  const gridPosts = heroArticle ? listPosts.slice(1) : listPosts;

  // Navigation handler
  const handleNavClick = (nav: NavItem) => {
    if (isPublicHomeTarget(nav.url)) {
      handleReturnHome();
    } else if (nav.url.startsWith('page:') && onPageClick) {
      const pageId = nav.url.split(':')[1];
      const pg = pages.find((p) => p.id === pageId);
      onPageClick(pg?.slug || pageId);
    } else if (nav.url.startsWith('post:') && onPostClick) {
      onPostClick(nav.url.split(':')[1]);
    } else {
      const categoryTarget = getSameSiteCategoryNavigation(nav.url);
      if (categoryTarget !== null && onCategoryClick) {
        onCategoryClick(categoryTarget);
        return;
      }
      window.location.href = normalizeSiteUrl(nav.url);
    }
  };

  const headerIdentity = getHeaderIdentityState(settings);

  // ===== HEADER =====
  const header = (
    <header
      className="sticky top-0 z-50 backdrop-blur-lg border-b transition-colors"
      style={{
        background: isDarkMode ? 'rgba(13, 13, 18, 0.85)' : 'rgba(250, 249, 247, 0.85)',
        borderColor: colors.border,
      }}
    >
      <div className="max-w-7xl mx-auto px-5 py-4">
        <div className="flex items-center justify-between gap-3">
          {/* Logo & Site Info */}
          <a
            href={getPublicHomeHref()}
            className="min-w-0 flex items-center gap-3 cursor-pointer"
            onClick={(event) => handleCrawlableLinkClick(event, handleReturnHome)}
          >
            {headerIdentity.showUploadedLogo ? (
              <ThemeLogo
                src={settings.logoUrl || ''}
                alt={settings.siteName}
                useLogoAsTitle={headerIdentity.logoUsesTitleSlot}
                invertLogoInDarkMode={settings.invertLogoInDarkMode}
                className="min-w-0 shrink!"
              />
            ) : headerIdentity.showFallbackMark ? (
              <VonLogo variant="default" className="w-10! h-10! mr-0!" />
            ) : null}
            {headerIdentity.showTitle && (
              <div className="min-w-0 max-w-32 sm:max-w-50 lg:max-w-65">
                <span
                  className="text-xl font-black tracking-tight block truncate"
                  style={{ color: colors.text }}
                >
                  {settings.siteName}
                </span>
                {settings.siteDescription && (
                  <span
                    className="text-xs font-medium block truncate opacity-80"
                    style={{ color: colors.textMuted }}
                  >
                    {settings.siteDescription}
                  </span>
                )}
              </div>
            )}
          </a>

          {/* Desktop Nav */}
          <nav className={desktopNavigationClassName}>
            {visibleNavigationItems.map((nav) => (
              <PublicNavigationLink
                key={nav.id}
                nav={nav}
                settings={settings}
                posts={posts}
                pages={pages}
                onNavigate={() => handleNavClick(nav)}
                className="text-sm font-semibold hover:opacity-70 transition-opacity"
                style={{ color: colors.text }}
              >
                {nav.label}
              </PublicNavigationLink>
            ))}

            {/* More Dropdown */}
            {overflowNavigationItems.length > 0 && (
              <div className="relative">
                <button
                  onClick={() => setShowMoreDropdown(!showMoreDropdown)}
                  className="flex items-center gap-1 text-sm font-semibold hover:opacity-70 transition-opacity"
                  style={{ color: colors.text }}
                >
                  More{' '}
                  <ChevronDown
                    size={14}
                    className={`transition-transform ${showMoreDropdown ? 'rotate-180' : ''}`}
                  />
                </button>

                {showMoreDropdown && (
                  <div
                    className="absolute top-full right-0 mt-2 w-48 rounded-xl shadow-2xl border overflow-hidden z-50"
                    style={{ background: colors.surface, borderColor: colors.border }}
                  >
                    {overflowNavigationItems.map((nav) => (
                      <PublicNavigationLink
                        key={nav.id}
                        nav={nav}
                        settings={settings}
                        posts={posts}
                        pages={pages}
                        onNavigate={() => {
                          handleNavClick(nav);
                          setShowMoreDropdown(false);
                        }}
                        className="block w-full px-4 py-3 text-left text-sm font-medium hover:opacity-70 transition-opacity"
                        style={{ color: colors.text }}
                      >
                        {nav.label}
                      </PublicNavigationLink>
                    ))}
                  </div>
                )}
              </div>
            )}
          </nav>

          {/* Right Actions */}
          <div className="flex shrink-0 items-center gap-3">
            {/* Dark Mode Toggle */}
            <button
              onClick={toggleDarkMode}
              className="w-10 h-10 rounded-full flex items-center justify-center transition-all hover:scale-105"
              style={{ background: colors.surface, color: colors.text }}
              aria-label="Toggle Dark Mode"
            >
              {isDarkMode ? (
                <Moon size={20} className="text-blue-400" />
              ) : (
                <Sun size={20} className="text-amber-500" />
              )}
            </button>

            {/* User Menu */}
            {isAuthLoading ? (
              <span
                className="block h-10 w-24 shrink-0 rounded-full border pointer-events-none"
                style={{ backgroundColor: colors.surfaceAlt, borderColor: colors.border }}
                data-auth-placeholder="true"
                aria-hidden="true"
              />
            ) : user ? (
              <div className="relative">
                <button
                  onClick={() => setShowUserDropdown(!showUserDropdown)}
                  className="flex items-center gap-2 px-3 py-2 rounded-full transition-all hover:opacity-80"
                  style={{ background: colors.surface }}
                  aria-label="User Menu"
                >
                  <DigestAvatar
                    url={user.avatar}
                    name={user.username}
                    email={user.email}
                    size="w-8 h-8"
                  />
                  <span
                    className="text-sm font-medium hidden sm:block"
                    style={{ color: colors.text }}
                  >
                    {user.username}
                  </span>
                </button>

                {showUserDropdown && (
                  <div
                    className="absolute right-0 mt-2 w-48 rounded-xl shadow-2xl border overflow-hidden z-50"
                    style={{ background: colors.surface, borderColor: colors.border }}
                  >
                    <a
                      href={getPublicProfileHref(user.username)}
                      onClick={(event) =>
                        handleCrawlableLinkClick(event, () => {
                          onViewProfile(user.username);
                          setShowUserDropdown(false);
                        })
                      }
                      className="block w-full px-4 py-3 text-left text-sm font-medium hover:opacity-70"
                      style={{ color: colors.text }}
                    >
                      View Profile
                    </a>
                    {['Admin', 'Moderator', 'Writer'].includes(user.role) && (
                      <button
                        onClick={() => {
                          onNavigateAdmin();
                          setShowUserDropdown(false);
                        }}
                        className="w-full px-4 py-3 text-left text-sm font-medium hover:opacity-70"
                        style={{ color: colors.text }}
                      >
                        Dashboard
                      </button>
                    )}
                    <div className="border-t" style={{ borderColor: colors.border }} />
                    <button
                      onClick={() => {
                        onLogout();
                        setShowUserDropdown(false);
                      }}
                      className="w-full px-4 py-3 text-left text-sm font-medium text-red-500"
                    >
                      Logout
                    </button>
                  </div>
                )}
              </div>
            ) : (
              <button
                onClick={onLogin}
                className="px-5 py-2 rounded-full text-sm font-bold transition-all hover:scale-105 shadow-md"
                style={{ background: colors.safeAccent, color: colors.accentContrast }}
              >
                Sign In
              </button>
            )}

            {/* Mobile Menu Toggle */}
            <button
              onClick={() => setIsMobileMenuOpen(!isMobileMenuOpen)}
              className={`${compactNavigationClassName} w-10 h-10 rounded-full flex items-center justify-center`}
              style={{ background: colors.surface, color: colors.text }}
              aria-label={isMobileMenuOpen ? 'Close Menu' : 'Open Menu'}
            >
              {isMobileMenuOpen ? <X size={20} /> : <Menu size={20} />}
            </button>
          </div>
        </div>
      </div>

      {/* Mobile Menu */}
      {isMobileMenuOpen && (
        <div
          className={`${compactNavigationClassName} border-t mt-4 pt-4`}
          style={{ borderColor: colors.border }}
        >
          <nav className="flex flex-col gap-2">
            {navigationItems.map((nav) => (
              <PublicNavigationLink
                key={nav.id}
                nav={nav}
                settings={settings}
                posts={posts}
                pages={pages}
                onNavigate={() => {
                  handleNavClick(nav);
                  setIsMobileMenuOpen(false);
                }}
                className="text-left px-4 py-3 rounded-lg font-semibold"
                style={{ color: colors.text, background: colors.surfaceHover }}
              >
                {nav.label}
              </PublicNavigationLink>
            ))}
          </nav>
        </div>
      )}
    </header>
  );
  // Plugin Hooks (v1.9.9) - Must be at top level
  const leadPost = getArticleLeadPost(selectedPost, pendingPost);
  const articlePresentation = useArticlePresentation(leadPost.image, leadPost.content);
  const articleBody = (
    <ContentRenderer
      articleMedia
      mediaPerformance={settings.media?.performance}
      html={sanitizeHtml(articlePresentation.bodyHtml)}
      className="prose prose-lg max-w-none dark:prose-invert digest-content"
      style={{ color: colors.text }}
    />
  );
  const { component: aiSummary, position: aiSummaryPos } = useAISummary(
    settings,
    selectedPost?.content || ''
  ) || { component: null, position: 'top' };
  const relatedPosts = useRelatedPosts(
    settings,
    selectedPost,
    posts,
    (p) => onPostClick && onPostClick(p.id),
    {
      primary: colors.accent,
      secondary: colors.textSecondary,
      surface: colors.surface,
      surfaceAlt: colors.nav,
      border: colors.border,
      text: colors.text,
      textSecondary: colors.textMuted,
    }
  );

  const renderLayout = (content: React.ReactNode, showHomePopup = false) => (
    <div
      className={`min-h-screen flex flex-col transition-colors ${isDarkMode ? 'dark' : ''}`}
      style={digestRootStyle}
    >
      <DigestThemeStyles />
      {showHomePopup &&
        !selectedCategory &&
        !searchQuery &&
        digestSettings.showTrending !== false && (
          <ThemeSkeleton active={isInitialDiscoveryLoading} label="Loading latest stories">
            <TrendingTicker
              posts={listPosts.slice(0, 5)}
              settings={settings}
              colors={colors}
              onPostClick={onPostClick}
              enableMarquee={digestSettings.enableMarquee !== false}
            />
          </ThemeSkeleton>
        )}
      {header}
      {content}
      <DigestFooter settings={settings} colors={colors} />
      {showHomePopup && (
        <VonPopupAd show={showPopup} onClose={closePopup} content={settings.ads.popupAd} />
      )}
    </div>
  );

  if (isRoutePending && !isPostRoutePending) {
    return renderLayout(
      <main className="flex-1">
        <PublicRouteLoader />
      </main>
    );
  }

  // ===== SINGLE POST VIEW =====
  if ((currentView === 'single-post' && selectedPost) || isPostRoutePending) {
    const authorUsername = getContentAuthorUsername(leadPost);
    const authorUser = allUsers.find((u) => u.username === authorUsername);
    const authorAvatar = leadPost.author_data?.avatar || authorUser?.avatar;
    const authorEmail = authorUser?.email;
    const hasSinglePostSidebar = digestSettings.showSidebar && hasActiveSidebarContent(settings);
    return renderLayout(
      <>
        {shouldRenderVonSEO && (
          <VonSEO settings={settings} currentView={currentView} selectedPost={selectedPost} />
        )}

        {/* Header Ad */}
        {settings.ads?.adsEnabled && settings.ads?.headerAd && (
          <div className="py-4 border-b border-slate-100 dark:border-slate-800 bg-slate-50/50 dark:bg-black/20">
            <div className="max-w-7xl mx-auto px-5 ad-slot-flex">
              <AdBlock content={settings.ads.headerAd} slotId="header" />
            </div>
          </div>
        )}

        <main className="flex-1 max-w-7xl mx-auto px-5 py-12 w-full">
          <a
            href={getPublicHomeHref()}
            onClick={(event) => handleCrawlableLinkClick(event, handleReturnHome)}
            className="mb-8 text-sm font-semibold hover:opacity-70 flex items-center gap-2"
            style={{ color: colors.textSecondary }}
          >
            <ChevronLeft size={16} /> Back to Home
          </a>

          <ArticleLead pending={isRoutePending || !selectedPost}>
            <header className="mb-8">
              <CategoryBadge
                category={leadPost.category}
                onClick={() => onCategoryClick?.(leadPost.category)}
                size="md"
                colors={colors}
              />
              <h1
                id="digest-post-title"
                className="text-2xl sm:text-3xl md:text-4xl lg:text-5xl font-black mt-4 mb-6 leading-tight wrap-anywhere"
                style={{ color: colors.text }}
              >
                {decodeEntities(leadPost.title)}
              </h1>

              <div
                className="flex items-center gap-4 pb-6 border-b"
                style={{ borderColor: colors.border }}
              >
                {/* Author & Date */}
                <AuthorLink
                  author={leadPost}
                  href={getPublicProfileHref(authorUsername)}
                  className="flex items-center gap-3 cursor-pointer hover:opacity-80"
                  onClick={(event) =>
                    handleCrawlableLinkClick(event, () => onViewProfile(authorUsername))
                  }
                >
                  <DigestAvatar
                    name={leadPost.author}
                    email={authorEmail}
                    url={authorAvatar}
                    size="w-12 h-12"
                  />
                  <div className="min-w-0">
                    <p className="font-bold" style={{ color: colors.text }}>
                      {leadPost.author}
                    </p>
                    <div className="flex flex-wrap items-center gap-x-2 gap-y-1">
                      <p className="text-sm" style={{ color: colors.textMuted }}>
                        {formatDateTime(
                          getPostPublishTimestamp(leadPost),
                          settings.timeZone,
                          settings.dateFormat
                        )}
                      </p>
                      <span
                        className="inline-flex items-center gap-2 text-sm"
                        style={{ color: colors.textMuted }}
                      >
                        <span aria-hidden="true">&bull;</span>
                        <span className="font-medium">{leadPost.readTime || '5 min read'}</span>
                      </span>
                    </div>
                  </div>
                </AuthorLink>
              </div>
            </header>

            <ArticleHero
              post={leadPost}
              presentation={articlePresentation}
              className="mb-8"
              frameClassName="rounded-2xl"
            />
          </ArticleLead>
          <div className={`flex flex-col ${hasSinglePostSidebar ? 'lg:flex-row' : ''} gap-8`}>
            {/* Main Content */}
            <div
              className={`flex-1 ${hasSinglePostSidebar ? 'w-full' : 'max-w-4xl mx-auto'} min-w-0`}
            >
              {!isRoutePending && selectedPost ? (
                <>
                  <article aria-labelledby="digest-post-title">
                    {/* Header */}

                    {/* Share Buttons (Top) */}
                    {settings.sharePlacement === 'top' && (
                      <div className="mb-8">
                        <ShareButtons
                          url={window.location.href}
                          title={decodeEntities(selectedPost.title)}
                        />
                      </div>
                    )}

                    {/* AI Summary Plugin */}
                    {aiSummaryPos === 'top' && aiSummary}

                    {/* Content */}
                    {articleBody}
                    {aiSummaryPos === 'bottom' && aiSummary}

                    {/* Related Posts Plugin */}

                    {/* Share Buttons (Bottom) */}
                    {settings.sharePlacement === 'bottom' && (
                      <div className="mt-12 pt-8 border-t" style={{ borderColor: colors.border }}>
                        <ShareButtons
                          url={window.location.href}
                          title={decodeEntities(selectedPost.title)}
                        />
                      </div>
                    )}

                    {/* Tags */}
                    {selectedPost.keywords && (
                      <div className="mt-8 pt-8 border-t" style={{ borderColor: colors.border }}>
                        <div className="flex flex-wrap gap-2">
                          {selectedPost.keywords.split(',').map((tag, i) => (
                            <span
                              key={i}
                              className="px-3 py-1.5 text-sm rounded-full"
                              style={{ background: colors.surface, color: colors.textSecondary }}
                            >
                              #{tag.trim()}
                            </span>
                          ))}
                        </div>
                      </div>
                    )}

                    {/* Related Posts Plugin */}
                    {relatedPosts}
                  </article>

                  {/* Comments */}
                  <div className="mt-16 pt-8 border-t" style={{ borderColor: colors.border }}>
                    <h3 className="text-2xl font-bold mb-8" style={{ color: colors.text }}>
                      Discussion
                    </h3>
                    <VpComments
                      comments={comments.filter((c) => c.postId === selectedPost.id)}
                      user={user}
                      onAddComment={(content) => onAddComment(selectedPost.id, content)}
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
                        surface: colors.surface,
                        surfaceAlt: colors.surfaceHover,
                        border: colors.border,
                        text: colors.text,
                        textSecondary: colors.textSecondary,
                        primary: colors.accent,
                      }}
                      id="digest-comments"
                    />
                  </div>
                </>
              ) : (
                <ThemeSkeleton active variant="article-body" className="min-h-dvh">
                  {articleBody}
                </ThemeSkeleton>
              )}
            </div>

            {/* Sidebar */}
            {hasSinglePostSidebar && (
              <StickySidebar className="lg:w-95 shrink-0 space-y-6">
                {/* Newsletter Widget (Sidebar) */}
                {settings.newsletter?.enabled &&
                  (settings.newsletter?.position === 'sidebar' ||
                    settings.newsletter?.position === 'both') && (
                    <VonNewsletter
                      settings={settings.newsletter}
                      variant="sidebar"
                      accentColor={colors.accent}
                      themeColors={{
                        surface: colors.surface,
                        surfaceAlt: colors.surfaceHover,
                        border: colors.border,
                        text: colors.text,
                        textSecondary: colors.textSecondary,
                      }}
                    />
                  )}

                {/* Widgets */}
                {settings.sidebarLayout
                  .filter((widget) => widget.isVisible !== false && widget.type !== 'search')
                  .map((widget) => (
                    <VpSidebarWidget
                      key={widget.id}
                      widget={widget}
                      settings={settings}
                      posts={posts}
                      onPostClick={onPostClick}
                      onCategoryClick={onCategoryClick}
                      currentPostId={selectedPost?.id}
                      themeColors={{
                        surface: colors.surface,
                        border: colors.border,
                        text: colors.text,
                        textSecondary: colors.textSecondary,
                      }}
                    />
                  ))}
              </StickySidebar>
            )}
          </div>
        </main>
      </>
    );
  }

  // ===== PAGE VIEW =====
  if (currentView === 'page' && selectedPage) {
    return renderLayout(
      <>
        {shouldRenderVonSEO && (
          <VonSEO settings={settings} currentView={currentView} selectedPage={selectedPage} />
        )}

        {/* Header Ad */}
        {settings.ads?.adsEnabled && settings.ads?.headerAd && (
          <div className="py-4 border-b border-slate-100 dark:border-slate-800 bg-slate-50/50 dark:bg-black/20">
            <div className="max-w-7xl mx-auto px-5 ad-slot-flex">
              <AdBlock content={settings.ads.headerAd} slotId="header" />
            </div>
          </div>
        )}

        <main className="flex-1 max-w-4xl mx-auto px-5 py-12 w-full">
          <a
            href={getPublicHomeHref()}
            onClick={(event) => handleCrawlableLinkClick(event, handleReturnHome)}
            className="mb-8 text-sm font-semibold hover:opacity-70 flex items-center gap-2"
            style={{ color: colors.textSecondary }}
          >
            <ChevronLeft size={16} /> Back
          </a>

          <h1
            className="text-3xl sm:text-4xl md:text-5xl font-black mb-8"
            style={{ color: colors.text }}
          >
            {selectedPage.title}
          </h1>

          <ContentRenderer
            html={sanitizeHtml(selectedPage.content)}
            className="prose prose-lg max-w-none dark:prose-invert digest-content"
            style={{ color: colors.text }}
          />
        </main>
      </>
    );
  }

  // ===== PROFILE VIEW =====
  if (currentView === 'profile' && targetProfile) {
    return renderLayout(
      <>
        {shouldRenderVonSEO && (
          <VonSEO settings={settings} currentView={currentView} selectedProfile={targetProfile} />
        )}

        <main className="flex-1 max-w-6xl mx-auto px-5 py-12 w-full">
          <a
            href={getPublicHomeHref()}
            onClick={(event) => handleCrawlableLinkClick(event, handleReturnHome)}
            className="mb-8 text-sm font-semibold hover:opacity-70 flex items-center gap-2"
            style={{ color: colors.textSecondary }}
          >
            <ChevronLeft size={16} /> Back
          </a>

          <DigestProfile
            key={targetProfile.id}
            targetUser={targetProfile}
            currentUser={user}
            posts={posts}
            comments={comments}
            colors={colors}
            settings={settings}
            onViewPost={onPostClick}
            onBack={handleReturnHome}
            onNavigateAdmin={onNavigateAdmin}
            onUpdateUser={onUpdateUser}
            postsPerPage={settings.postsPerPage || 6}
          />
        </main>
      </>
    );
  }

  // ===== HOME / CATEGORY VIEW =====
  return renderLayout(
    <>
      {shouldRenderVonSEO && (
        <VonSEO settings={settings} currentView={currentView} selectedCategory={selectedCategory} />
      )}

      <div className="max-w-7xl mx-auto px-5 py-8 border-b" style={{ borderColor: colors.border }}>
        <div className="relative group mx-auto w-full max-w-full md:w-2xl lg:w-208 xl:w-232">
          <input
            aria-label="Search"
            id="digest-search"
            name="search"
            type="text"
            placeholder={isSearching ? 'Searching...' : 'Search articles...'}
            value={searchQuery}
            maxLength={PUBLIC_SEARCH_MAX_LENGTH}
            onChange={(e) => handleSearchChange(normalizePublicSearchInput(e.target.value))}
            className="w-full pl-8 pr-14 py-4 text-lg rounded-full outline-hidden transition-all shadow-xs focus:shadow-md"
            style={{
              background: colors.surface,
              color: colors.text,
              border: `2px solid ${colors.border}`,
            }}
          />
          {searchQuery.length >= PUBLIC_SEARCH_MAX_LENGTH && (
            <p className="mt-2 text-center text-xs font-semibold" style={{ color: colors.accent }}>
              Search is limited to {PUBLIC_SEARCH_MAX_LENGTH} characters.
            </p>
          )}
          <button
            className="absolute right-2 top-1/2 -translate-y-1/2 p-2 rounded-full cursor-pointer hover:scale-110 transition-transform"
            onClick={() => handleSearchChange(searchQuery.trim())}
            style={{ color: colors.accent, background: 'transparent', border: 'none' }}
          >
            <Search size={22} />
          </button>
          {searchQuery && (
            <button
              onClick={() => {
                handleSearchChange('');
              }}
              className="absolute right-12 top-1/2 -translate-y-1/2 p-1 rounded-full hover:bg-black/10 transition-colors"
              style={{ color: colors.textMuted }}
            >
              <X size={16} />
            </button>
          )}
        </div>
      </div>

      {/* Header Ad */}
      {settings.ads?.adsEnabled && settings.ads?.headerAd && (
        <div className="py-4 border-b border-slate-100 dark:border-slate-800 bg-slate-50/50 dark:bg-black/20">
          <div className="max-w-7xl mx-auto px-5 ad-slot-flex">
            <AdBlock content={settings.ads.headerAd} slotId="header" />
          </div>
        </div>
      )}

      <main
        className="flex-1 max-w-7xl mx-auto px-5 py-8 w-full"
        style={{ minHeight: publicPosts.posts.length === 0 ? '100svh' : undefined }}
        aria-busy={isCategoryRefreshing || undefined}
      >
        {/* Search / Category Header */}
        {hasActiveSearch ? (
          <div className="mb-8 pb-6 border-b" style={{ borderColor: colors.border }}>
            <h2
              className="text-2xl sm:text-3xl md:text-4xl font-black"
              style={{ color: colors.text }}
            >
              Results for <span style={{ color: colors.accent }}>"{searchQuery.trim()}"</span>
            </h2>
            <p className="mt-2" style={{ color: colors.textSecondary }}>
              {searchResultsCopy}
            </p>
          </div>
        ) : (
          selectedCategory && (
            <div className="mb-8 pb-6 border-b" style={{ borderColor: colors.border }}>
              <h2
                className="text-2xl sm:text-3xl md:text-4xl font-black"
                style={{ color: colors.text }}
              >
                <span style={{ color: colors.accent }}>{selectedCategory}</span>
              </h2>
              <p className="mt-2" style={{ color: colors.textSecondary }}>
                {isInitialDiscoveryLoading
                  ? 'Loading articles'
                  : `${displayedPosts.length} ${categoryArticlesLabel}`}
              </p>
              <PublicDiscoveryRefreshStatus
                active={isCategoryRefreshing}
                className="mt-3"
                style={{ color: colors.accent }}
              />
            </div>
          )
        )}

        {/* Hero Section */}
        <ThemeSkeleton active={isInitialDiscoveryLoading}>
          {heroArticle && (
            <DigestHero
              article={heroArticle}
              colors={colors}
              settings={settings}
              onClick={onPostClick}
              onCategoryClick={onCategoryClick}
              authorEmail={
                allUsers.find((u) => u.username === getContentAuthorUsername(heroArticle))?.email
              }
              authorAvatar={
                heroArticle.author_data?.avatar ||
                allUsers.find((u) => u.username === getContentAuthorUsername(heroArticle))?.avatar
              }
            />
          )}

          {/* Articles Grid */}
          {gridPosts.length > 0 && (
            <div
              className={`grid gap-6 ${
                digestSettings.gridColumns === 4
                  ? 'grid-cols-1 sm:grid-cols-2 md:grid-cols-2 lg:grid-cols-4'
                  : digestSettings.gridColumns === 3
                    ? 'grid-cols-1 sm:grid-cols-2 md:grid-cols-2 lg:grid-cols-3'
                    : 'grid-cols-1 sm:grid-cols-2 md:grid-cols-2'
              }`}
            >
              {gridPosts.map((post, idx) => (
                <React.Fragment key={post.id}>
                  <DigestCard
                    article={post}
                    colors={colors}
                    settings={settings}
                    onClick={onPostClick}
                    onCategoryClick={onCategoryClick}
                    imageMode={
                      digestSettings.gridColumns === 4
                        ? 'gridFourSm'
                        : digestSettings.gridColumns === 3
                          ? 'gridThreeSm'
                          : 'gridTwoSm'
                    }
                    authorEmail={
                      allUsers.find((u) => u.username === getContentAuthorUsername(post))?.email
                    }
                    authorAvatar={
                      post.author_data?.avatar ||
                      allUsers.find((u) => u.username === getContentAuthorUsername(post))?.avatar
                    }
                  />
                  {/* In-Feed Ad - Dynamic: Grid 2/3 -> every 6, Grid 4 -> every 8 */}
                  {!isInitialDiscoveryLoading &&
                    settings.ads?.adsEnabled &&
                    settings.ads?.inFeedAd &&
                    (() => {
                      const adInterval =
                        settings.ads.inFeedFrequency || (digestSettings.gridColumns === 4 ? 8 : 6);
                      return (idx + 1) % adInterval === 0;
                    })() && (
                      <div
                        className={`${
                          digestSettings.gridColumns === 4
                            ? 'col-span-1 sm:col-span-2 md:col-span-2 lg:col-span-4'
                            : digestSettings.gridColumns === 3
                              ? 'col-span-1 sm:col-span-2 md:col-span-2 lg:col-span-3'
                              : 'col-span-1 sm:col-span-2 md:col-span-2'
                        } py-4 ad-slot-flex`}
                      >
                        <AdBlock content={settings.ads.inFeedAd} slotId="infeed" />
                      </div>
                    )}
                </React.Fragment>
              ))}
            </div>
          )}
        </ThemeSkeleton>
        {gridPosts.length > 0 || isSearching ? null : publicPosts.error ? (
          <p role="alert" className="py-12 text-center text-sm" style={{ color: colors.textMuted }}>
            {publicPosts.error}
          </p>
        ) : (
          <div className="text-center py-20">
            <p className="text-lg" style={{ color: colors.textMuted }}>
              No articles found.
            </p>
          </div>
        )}

        {/* Load More Button */}
        <LoadMoreButton
          loading={loadingMore}
          hasMore={hasMorePosts}
          onLoadMore={handleLoadMore}
          href={publicPosts.nextPageHref}
          label="Load More Articles"
          style={{ background: colors.accent }}
        />
      </main>
    </>,
    true
  );
};

export default DigestLayout;
