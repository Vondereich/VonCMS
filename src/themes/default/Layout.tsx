import { CookiePreferencesButton } from '../../components/CookieBanner';
import PublicRouteLoader from '../../components/PublicRouteLoader';
import React, { useState, useMemo, useRef, useCallback } from 'react';
import { Post, NavItem } from '../../types';
import { ArrowLeft, User as UserIcon, Menu, X, FileQuestion, Moon, Sun, Rss } from 'lucide-react';
import { ThemeLayoutProps } from '../types';
import { getUserDisplayRole } from '../../utils/profileUtils';
import {
  getOverflowNavigationItems,
  getVisibleNavigationItems,
  shouldUseTabletBurgerMenu,
} from '../../utils/navigation';
import {
  getBasePathPrefix,
  getPublicHomeHref,
  isPublicHomeTarget,
  getPublicProfileHref,
} from '../../utils/siteUtils';
import { isSystemPluginActive } from '../../utils/pluginRuntime';
import { handleCrawlableLinkClick } from '../../utils/linkEvents';
import ThemeLogo from '../shared/components/ThemeLogo';
import PublicNavigationLink from '../shared/components/PublicNavigationLink';

// Theme SDK
import {
  VonSEO,
  ContentRenderer,
  VpSidebarWidget,
  StickySidebar,
  ArticleLead,
  getArticleLeadPost,
  skeletonPosts,
  ThemeSkeleton,
  VonNewsletter,
  VonLogo,
  usePublicProfile,
  useAdsPopup,
  useClickOutside,
  hasActiveSidebarContent,
  ProseDarkModeStyles,
  UserProfile,
  AdBlock,
  VonPopupAd,
  sanitizeHtml,
  useArticlePresentation,
} from '../shared';
import {
  getHeaderIdentityState,
  getSameSiteCategoryNavigation,
  normalizeSiteUrl,
} from '../../utils/siteUtils';
import UserAvatar from './components/UserAvatar';
import TrendingTicker from './components/TrendingTicker';
import HomeView from './components/HomeView';
import SinglePostView, { SinglePostBody, SinglePostLead } from './components/SinglePostView';

const DefaultLayout: React.FC<
  ThemeLayoutProps & {
    selectedCategory?: string | null;
    onCategoryClick?: (category: string) => void;
  }
> = ({
  posts,
  pages = [],
  user,
  isAuthLoading = false,
  isRoutePending = false,
  isPostRoutePending = false,
  pendingPost,
  comments,
  settings,
  onAddComment,
  onLikeComment,
  onReplyComment,
  onLoadMoreComments,
  hasMoreComments,
  commentsLoading,
  commentsError,
  onNavigateAdmin,
  onLogin,
  onLogout,
  isDarkMode,
  toggleDarkMode,
  allUsers,
  onUpdateUser,
  currentView,
  selectedPost,
  selectedPage,
  selectedProfile,
  selectedCategory,
  onPostClick,
  onPageClick,
  onViewProfile,
  onBackToHome,
  onCategoryClick,
  publicSearchQuery = '',
  onPublicSearchChange,
}) => {
  // Internal state for mobile menu only
  const [isMobileMenuOpen, setIsMobileMenuOpen] = useState(false);
  const activeSearchQuery = publicSearchQuery;
  const [publicTickerPosts, setPublicTickerPosts] = useState<Post[] | null>(null);
  const [showUserDropdown, setShowUserDropdown] = useState(false);
  const dropdownRef = useRef<HTMLDivElement>(null);
  const [resetKey, setResetKey] = useState(0); // Add reset key for pagination

  // Shared Hooks
  const { showPopup, closePopup } = useAdsPopup(settings.ads); // No currentView = show popup on any view
  const { targetProfile } = usePublicProfile(selectedProfile, allUsers, settings.adminProfile);
  const shouldRenderVonSEO = !isRoutePending && isSystemPluginActive(settings, 'vp_von_seo');
  useClickOutside(
    dropdownRef,
    useCallback(() => setShowUserDropdown(false), []),
    showUserDropdown
  );

  const leadPost = getArticleLeadPost(selectedPost, pendingPost);
  const articlePresentation = useArticlePresentation(leadPost.image, leadPost.content);
  const publishedPosts = useMemo(
    () => posts.filter((post) => post.status === 'published'),
    [posts]
  );

  // The ticker keeps its row while the first homepage list loads.
  const isTickerLoading = publicTickerPosts === null && publishedPosts.length === 0;
  const tickerPosts = isTickerLoading
    ? skeletonPosts(5)
    : (publicTickerPosts?.length ? publicTickerPosts : publishedPosts).slice(0, 5);

  // Helpers
  const goHome = () => {
    if (onBackToHome) onBackToHome();
    setResetKey((prev) => prev + 1); // Trigger reset
  };
  const viewPost = (id: string) => onPostClick && onPostClick(id);
  const viewProfile = (username: string) => onViewProfile && onViewProfile(username);

  // Derived state for legacy support
  const isProfileRoute = currentView === 'profile';
  const hasSinglePostSidebar = hasActiveSidebarContent(settings);

  const handleSearch = (query: string) => onPublicSearchChange?.(query);

  // Nav color: use custom color in light mode, original neutral in dark mode
  const customNavColor = settings.theme?.default?.navColor || '#171717'; // Default to Neutral 900 (Dark Header)
  const navColor = isDarkMode ? '#0a0a0a' : customNavColor; // Neutral 950 for Dark Mode

  // Auto-detect text contrast based on actual nav color being used
  const navTextColor = useMemo(() => {
    const hex = navColor.replace('#', '');
    const r = parseInt(hex.substr(0, 2), 16);
    const g = parseInt(hex.substr(2, 2), 16);
    const b = parseInt(hex.substr(4, 2), 16);
    const brightness = (r * 299 + g * 587 + b * 114) / 1000;
    return brightness > 128 ? '#1e293b' : '#ffffff';
  }, [navColor]);

  const navigationItems = settings.navigation || [];
  const visibleNavigationItems = getVisibleNavigationItems(navigationItems);
  const overflowNavigationItems = getOverflowNavigationItems(navigationItems);
  const useTabletBurgerMenu = shouldUseTabletBurgerMenu(navigationItems);
  const desktopNavigationClassName = `${
    useTabletBurgerMenu ? 'hidden lg:flex' : 'hidden md:flex'
  } items-center space-x-10`;
  const compactNavigationClassName = useTabletBurgerMenu ? 'lg:hidden' : 'md:hidden';

  const rssPath = `${getBasePathPrefix()}/rss`;
  const headerIdentity = getHeaderIdentityState(settings);

  const resolveNavigationLabel = (nav: NavItem): string => {
    if (nav.label) return nav.label;
    if (nav.url.startsWith('page:')) {
      const pageId = nav.url.split(':')[1];
      const page = pages.find((item) => item.id === pageId);
      return page ? page.title || 'Untitled Page' : nav.url;
    }
    if (nav.url.startsWith('post:')) {
      const postId = nav.url.split(':')[1];
      const post = posts.find((item) => item.id === postId);
      return post ? post.title || 'Untitled' : nav.url;
    }
    return nav.url;
  };

  const handleNavigationItem = (nav: NavItem, closeMobileMenu = false) => {
    if (closeMobileMenu) setIsMobileMenuOpen(false);
    if (isPublicHomeTarget(nav.url)) return goHome();
    if (nav.url.startsWith('page:')) {
      const pageId = nav.url.split(':')[1];
      const page = pages.find((item) => item.id === pageId);
      if (onPageClick) return onPageClick(page?.slug || pageId);
      return;
    }
    if (nav.url.startsWith('post:')) {
      return viewPost(nav.url.split(':')[1]);
    }
    const categoryTarget = getSameSiteCategoryNavigation(nav.url);
    if (categoryTarget !== null && onCategoryClick) {
      return onCategoryClick(categoryTarget);
    }
    window.location.href = normalizeSiteUrl(nav.url);
  };

  return (
    <div
      className={`min-h-screen flex justify-center transition-colors duration-300 ${isDarkMode ? 'dark' : ''} bg-(--bg-body) text-(--text-primary)`}
      style={
        {
          '--color-primary': settings.theme.primaryColor || '#0ea5ff',
          '--border-radius': settings.theme.borderRadius || '0.5rem',
          '--bg-nav': navColor,
          '--text-nav': navTextColor,
          '--bg-body': isDarkMode ? '#0a0a0a' : '#f8fafc',
          '--bg-card': isDarkMode ? '#171717' : '#ffffff',
          '--text-primary': isDarkMode ? '#fafafa' : '#0f172a',
          '--border-color': isDarkMode ? '#262626' : '#e2e8f0',
          '--card-shadow': isDarkMode ? 'none' : '0 4px 6px -1px rgba(0, 0, 0, 0.1)',
          fontFamily: settings.theme.fontFamily || 'Inter, sans-serif',
        } as React.CSSProperties
      }
    >
      {/* SEO Injector updates title/meta/JSON-LD for crawlers and social previews */}

      {shouldRenderVonSEO && (
        <VonSEO
          settings={settings}
          currentView={currentView}
          selectedPost={selectedPost}
          selectedPage={selectedPage}
          selectedProfile={targetProfile}
          selectedCategory={selectedCategory}
        />
      )}

      {/* Dark Mode Text Contrast Fix */}
      <ProseDarkModeStyles />
      <style>{`
                /* Dynamic Primary/Accent Color */
                .text-primary-600, .text-primary-500, .text-primary-400 { color: var(--color-primary) !important; }
                .bg-primary-600, .bg-primary-500 { background-color: var(--color-primary) !important; }
                .bg-primary-50, .bg-primary-100 { background-color: color-mix(in srgb, var(--color-primary) 10%, transparent) !important; }
                .hover\\:text-primary-600:hover, .hover\\:text-primary-400:hover { color: var(--color-primary) !important; }
                .hover\\:bg-primary-100:hover { background-color: color-mix(in srgb, var(--color-primary) 15%, transparent) !important; }
                .ring-primary-500, .focus\\:ring-primary-500:focus { --tw-ring-color: var(--color-primary) !important; }
                .shadow-primary-500\\/30 { --tw-shadow-color: var(--color-primary) !important; }
                .border-primary-400 { border-color: var(--color-primary) !important; }
            `}</style>

      <div
        className="w-full max-w-360 min-h-screen flex flex-col relative bg-(--bg-card) border-x border-(--border-color)"
        style={{ boxShadow: 'var(--card-shadow)' }}
      >
        {/* Navbar */}
        <nav className="sticky top-0 z-50 w-full bg-(--bg-nav) text-(--text-nav) border-b border-(--border-color) shadow-md transition-colors duration-300">
          <div className="w-full px-6 lg:px-12">
            <div className="flex justify-between items-center gap-3 h-20">
              <a
                href={getPublicHomeHref()}
                className="min-w-0 flex items-center cursor-pointer group gap-3"
                onClick={(event) => handleCrawlableLinkClick(event, goHome)}
              >
                {headerIdentity.showUploadedLogo ? (
                  <ThemeLogo
                    src={settings.logoUrl || ''}
                    alt={settings.siteName}
                    useLogoAsTitle={headerIdentity.logoUsesTitleSlot}
                    invertLogoInDarkMode={settings.invertLogoInDarkMode}
                    className="min-w-0 shrink! transition-all"
                  />
                ) : headerIdentity.showFallbackMark ? (
                  <VonLogo variant="default" />
                ) : null}
                {headerIdentity.showTitle && (
                  <div className="min-w-0 max-w-50 lg:max-w-65">
                    <span
                      className="font-extrabold text-2xl tracking-tight block leading-none truncate"
                      style={{ color: 'var(--text-nav)' }}
                      title={settings.siteName}
                    >
                      {settings.siteName}
                    </span>
                    {settings.siteDescription && (
                      <span className="text-[10px] font-medium opacity-70 tracking-wide mt-1 hidden sm:block truncate">
                        {settings.siteDescription}
                      </span>
                    )}
                  </div>
                )}
              </a>
              <div className={desktopNavigationClassName}>
                {visibleNavigationItems.map((nav: NavItem) => (
                  <PublicNavigationLink
                    key={nav.id}
                    nav={nav}
                    settings={settings}
                    posts={posts}
                    pages={pages}
                    onNavigate={() => handleNavigationItem(nav)}
                    className={`relative group text-sm font-semibold tracking-wide transition-opacity py-2 uppercase ${currentView === 'home' && nav.url === 'home' ? 'opacity-100' : 'opacity-70 hover:opacity-100'}`}
                  >
                    {resolveNavigationLabel(nav)}
                    <span
                      className={`absolute bottom-0 left-0 h-0.5 transition-all duration-300 group-hover:w-full ${currentView === 'home' && nav.url === 'home' ? 'w-full' : 'w-0'}`}
                      style={{ backgroundColor: 'var(--color-primary)' }}
                    />
                  </PublicNavigationLink>
                ))}
                {/* More Dropdown */}
                {overflowNavigationItems.length > 0 && (
                  <div className="relative group">
                    <button
                      className="relative group text-sm font-semibold tracking-wide transition-opacity py-2 uppercase flex items-center gap-1 opacity-70 hover:opacity-100"
                      style={{ color: 'inherit' }}
                      aria-label="More Navigation"
                    >
                      More
                      <svg
                        className="w-3 h-3 transition-transform group-hover:rotate-180"
                        fill="none"
                        stroke="currentColor"
                        viewBox="0 0 24 24"
                      >
                        <path
                          strokeLinecap="round"
                          strokeLinejoin="round"
                          strokeWidth={2}
                          d="M19 9l-7 7-7-7"
                        />
                      </svg>
                    </button>
                    <div
                      className="absolute top-full right-0 mt-2 w-48 py-2 rounded-lg shadow-2xl opacity-0 invisible group-hover:opacity-100 group-hover:visible group-focus-within:opacity-100 group-focus-within:visible transition-all z-50 before:absolute before:-top-2 before:left-0 before:right-0 before:h-2 before:content-['']"
                      style={{
                        backgroundColor: 'var(--bg-nav)',
                        border: '1px solid rgba(128,128,128,0.3)',
                      }}
                    >
                      {overflowNavigationItems.map((nav: NavItem) => (
                        <PublicNavigationLink
                          key={nav.id}
                          nav={nav}
                          settings={settings}
                          posts={posts}
                          pages={pages}
                          onNavigate={() => handleNavigationItem(nav)}
                          className="block w-full px-4 py-2 text-left text-sm transition-opacity opacity-70 hover:opacity-100"
                        >
                          {resolveNavigationLabel(nav)}
                        </PublicNavigationLink>
                      ))}
                    </div>
                  </div>
                )}
              </div>
              <div className="hidden md:flex shrink-0 items-center gap-6">
                <button
                  onClick={toggleDarkMode}
                  className="p-2 text-neutral-400 hover:text-neutral-900 dark:hover:text-white transition-colors"
                  aria-label="Toggle Dark Mode"
                >
                  {isDarkMode ? (
                    <Sun size={20} className="text-amber-500" />
                  ) : (
                    <Moon size={20} className="text-blue-400" />
                  )}
                </button>
                <div className="h-6 w-px bg-neutral-700"></div>
                {isAuthLoading ? (
                  <span
                    className="block h-10 w-24 shrink-0 rounded-lg border pointer-events-none"
                    style={{
                      backgroundColor: `${navTextColor}14`,
                      borderColor: `${navTextColor}29`,
                    }}
                    data-auth-placeholder="true"
                    aria-hidden="true"
                  />
                ) : user ? (
                  <div className="relative" ref={dropdownRef}>
                    {/* User Avatar Button */}
                    <button
                      onClick={() => setShowUserDropdown(!showUserDropdown)}
                      className="flex items-center gap-3 px-3 py-2 rounded-lg transition-all hover:bg-black/5 dark:hover:bg-white/10"
                      aria-label="User Menu"
                    >
                      <div className="text-right hidden lg:block">
                        <p
                          className="text-sm font-bold leading-none"
                          style={{ color: 'var(--text-nav)' }}
                        >
                          {user.username}
                        </p>
                        <p
                          className="text-[10px] uppercase tracking-wide mt-1"
                          style={{
                            color: String(user.id) === '1' ? '#ef4444' : 'var(--text-nav)',
                            opacity: String(user.id) === '1' ? 1 : 0.7,
                          }}
                        >
                          {getUserDisplayRole(user)}
                        </p>
                      </div>
                      <UserAvatar
                        url={user.avatar}
                        name={user.username}
                        email={user.email}
                        className="border border-neutral-200 dark:border-neutral-700"
                      />
                      <svg
                        className={`w-4 h-4 transition-transform ${showUserDropdown ? 'rotate-180' : ''}`}
                        style={{ color: 'var(--text-nav)', opacity: 0.7 }}
                        fill="none"
                        stroke="currentColor"
                        viewBox="0 0 24 24"
                      >
                        <path
                          strokeLinecap="round"
                          strokeLinejoin="round"
                          strokeWidth={2}
                          d="M19 9l-7 7-7-7"
                        />
                      </svg>
                    </button>

                    {/* Dropdown Menu */}
                    {showUserDropdown && (
                      <div className="absolute right-0 mt-2 w-56 rounded-lg shadow-2xl border border-neutral-200 dark:border-neutral-700 overflow-hidden z-50 bg-white dark:bg-neutral-800 backdrop-blur-xl animate-fade-in">
                        {/* User Info Header */}
                        <div className="p-4 border-b border-neutral-200 dark:border-neutral-700 bg-neutral-50 dark:bg-neutral-900/50">
                          <div className="flex items-center gap-3">
                            <UserAvatar url={user.avatar} name={user.username} email={user.email} />
                            <div className="flex-1 min-w-0">
                              <p className="font-bold text-sm truncate text-neutral-900 dark:text-white">
                                {user.username}
                              </p>
                              <p
                                className={`text-xs truncate ${String(user.id) === '1' ? 'font-semibold text-red-600 dark:text-red-400' : 'text-primary-600 dark:text-primary-400'}`}
                              >
                                {getUserDisplayRole(user)}
                              </p>
                            </div>
                          </div>
                        </div>

                        {/* Menu Items */}
                        <div className="py-2">
                          {/* View Profile */}
                          <a
                            href={getPublicProfileHref(user.username)}
                            onClick={(event) =>
                              handleCrawlableLinkClick(event, () => {
                                viewProfile(user.username);
                                setShowUserDropdown(false);
                              })
                            }
                            className="w-full px-4 py-2.5 text-left text-sm font-medium transition-colors flex items-center gap-3 text-neutral-600 dark:text-neutral-300 hover:bg-neutral-100 dark:hover:bg-neutral-700 hover:text-neutral-900 dark:hover:text-white"
                          >
                            <svg
                              className="w-4 h-4"
                              fill="none"
                              stroke="currentColor"
                              viewBox="0 0 24 24"
                            >
                              <path
                                strokeLinecap="round"
                                strokeLinejoin="round"
                                strokeWidth={2}
                                d="M16 7a4 4 0 11-8 0 4 4 0 018 0zM12 14a7 7 0 00-7 7h14a7 7 0 00-7-7z"
                              />
                            </svg>
                            View Profile
                          </a>

                          {/* Dashboard (Admin/Moderator/Writer only) */}
                          {['Admin', 'Moderator', 'Writer'].includes(user.role) && (
                            <button
                              onClick={() => {
                                onNavigateAdmin();
                                setShowUserDropdown(false);
                              }}
                              className="w-full px-4 py-2.5 text-left text-sm font-medium transition-colors flex items-center gap-3 text-neutral-600 dark:text-neutral-300 hover:bg-neutral-100 dark:hover:bg-neutral-700 hover:text-primary-600 dark:hover:text-primary-400"
                            >
                              <svg
                                className="w-4 h-4"
                                fill="none"
                                stroke="currentColor"
                                viewBox="0 0 24 24"
                              >
                                <path
                                  strokeLinecap="round"
                                  strokeLinejoin="round"
                                  strokeWidth={2}
                                  d="M9 19v-6a2 2 0 00-2-2H5a2 2 0 00-2 2v6a2 2 0 002 2h2a2 2 0 002-2zm0 0V9a2 2 0 012-2h2a2 2 0 012 2v10m-6 0a2 2 0 002 2h2a2 2 0 002-2m0 0V5a2 2 0 012-2h2a2 2 0 012 2v14a2 2 0 01-2 2h-2a2 2 0 01-2-2z"
                                />
                              </svg>
                              Dashboard
                            </button>
                          )}

                          {/* Divider */}
                          <div className="my-2 border-t border-neutral-200 dark:border-neutral-700"></div>

                          {/* Logout */}
                          <button
                            onClick={() => {
                              onLogout();
                              setShowUserDropdown(false);
                            }}
                            className="w-full px-4 py-2.5 text-left text-sm font-medium transition-colors flex items-center gap-3 text-red-500 hover:bg-red-50 dark:hover:bg-red-900/20"
                          >
                            <svg
                              className="w-4 h-4"
                              fill="none"
                              stroke="currentColor"
                              viewBox="0 0 24 24"
                            >
                              <path
                                strokeLinecap="round"
                                strokeLinejoin="round"
                                strokeWidth={2}
                                d="M17 16l4-4m0 0l-4-4m4 4H7m6 4v1a3 3 0 01-3 3H6a3 3 0 01-3-3V7a3 3 0 013-3h4a3 3 0 013 3v1"
                              />
                            </svg>
                            Logout
                          </button>
                        </div>
                      </div>
                    )}
                  </div>
                ) : (
                  <button
                    onClick={onLogin}
                    className="px-6 py-2.5 text-white text-sm font-bold hover:shadow-lg transition-all transform hover:-translate-y-0.5"
                    style={{
                      backgroundColor: 'var(--color-primary)',
                      borderRadius: 'var(--border-radius)',
                    }}
                  >
                    Log In
                  </button>
                )}
              </div>
              <div className={`${compactNavigationClassName} flex shrink-0 items-center gap-4`}>
                <button
                  onClick={toggleDarkMode}
                  className="p-2 transition-colors"
                  style={{ color: 'var(--text-nav)', opacity: 0.7 }}
                  aria-label="Toggle Dark Mode"
                >
                  {isDarkMode ? (
                    <Sun size={20} className="text-amber-500" />
                  ) : (
                    <Moon size={20} className="text-blue-400" />
                  )}
                </button>
                <button
                  onClick={() => setIsMobileMenuOpen(!isMobileMenuOpen)}
                  style={{ color: 'var(--text-nav)' }}
                  aria-label={isMobileMenuOpen ? 'Close Mobile Menu' : 'Open Mobile Menu'}
                >
                  {isMobileMenuOpen ? <X size={28} /> : <Menu size={28} />}
                </button>
              </div>
            </div>
          </div>
          {isMobileMenuOpen && (
            <div
              className={`${compactNavigationClassName} absolute top-full left-0 w-full shadow-2xl animate-slide-down`}
              style={{
                backgroundColor: 'var(--bg-nav)',
                borderTop: '1px solid rgba(128,128,128,0.2)',
              }}
            >
              <div className="px-6 py-8 space-y-6">
                {navigationItems.map((nav: NavItem) => (
                  <PublicNavigationLink
                    key={nav.id}
                    nav={nav}
                    settings={settings}
                    posts={posts}
                    pages={pages}
                    onNavigate={() => handleNavigationItem(nav, true)}
                    className="block w-full text-left text-lg font-bold"
                  >
                    {resolveNavigationLabel(nav)}
                  </PublicNavigationLink>
                ))}
                <hr style={{ borderColor: 'rgba(128,128,128,0.3)' }} />
                {isAuthLoading ? (
                  <span
                    className="block h-14 w-full rounded-xl border pointer-events-none"
                    style={{
                      backgroundColor: `${navTextColor}14`,
                      borderColor: `${navTextColor}29`,
                    }}
                    data-auth-placeholder="true"
                    aria-hidden="true"
                  />
                ) : user ? (
                  <>
                    <a
                      href={getPublicProfileHref(user.username)}
                      className="flex items-center gap-4"
                      onClick={(event) =>
                        handleCrawlableLinkClick(event, () => {
                          viewProfile(user.username);
                          setIsMobileMenuOpen(false);
                        })
                      }
                    >
                      <UserAvatar url={user.avatar} name={user.username} email={user.email} />
                      <div>
                        <p className="font-bold" style={{ color: 'var(--text-nav)' }}>
                          {user.username}
                        </p>
                        <p
                          className="text-xs uppercase"
                          style={{
                            color: String(user.id) === '1' ? '#ef4444' : 'var(--text-nav)',
                            opacity: String(user.id) === '1' ? 1 : 0.6,
                          }}
                        >
                          {getUserDisplayRole(user)}
                        </p>
                      </div>
                    </a>
                    {user.role !== 'Member' && (
                      <button
                        onClick={onNavigateAdmin}
                        className="block w-full text-center py-4 mt-4 font-bold rounded-xl"
                        style={{ backgroundColor: 'var(--text-nav)', color: 'var(--bg-nav)' }}
                      >
                        To Dashboard
                      </button>
                    )}
                    <button
                      onClick={onLogout}
                      className="block w-full text-center py-4 bg-red-900/20 border border-red-900/50 text-red-500 rounded-xl mt-2 font-bold"
                    >
                      Log Out
                    </button>
                  </>
                ) : (
                  <button
                    onClick={onLogin}
                    className="block w-full text-center py-4 text-white mt-4 font-bold rounded-xl shadow-lg"
                    style={{ backgroundColor: 'var(--color-primary)' }}
                  >
                    Login / Register
                  </button>
                )}
              </div>
            </div>
          )}
        </nav>

        {/* Trending Ticker - Feature Parity */}
        {currentView === 'home' &&
          !activeSearchQuery &&
          settings.theme.default?.showTrending !== false && (
            <ThemeSkeleton active={isTickerLoading} label="Loading latest stories">
              <TrendingTicker
                posts={tickerPosts}
                settings={settings}
                onPostClick={onPostClick || viewPost}
                isDarkMode={isDarkMode}
                accentColor={settings.theme?.primaryColor || '#0ea5ff'}
                enableMarquee={settings.theme.default?.enableMarquee !== false}
              />
            </ThemeSkeleton>
          )}

        {/* Header Ad Slot */}
        {settings.ads.adsEnabled && settings.ads.headerAd && (
          <div className="py-8 bg-neutral-50 dark:bg-black/50 border-b border-neutral-100 dark:border-neutral-800">
            <div className="max-w-7xl mx-auto px-5 ad-slot-flex">
              <AdBlock content={settings.ads.headerAd} slotId="header" />
            </div>
          </div>
        )}

        <main className="grow w-full px-6 lg:px-12 py-8 bg-white dark:bg-neutral-950">
          {(currentView === 'single-post' && selectedPost) || isPostRoutePending ? (
            <div className="w-full max-w-7xl mx-auto py-12">
              <ArticleLead pending={isRoutePending || !selectedPost}>
                <SinglePostLead
                  presentation={articlePresentation}
                  post={leadPost}
                  onBack={onBackToHome || goHome}
                  settings={settings}
                  onViewProfile={viewProfile}
                  allUsers={allUsers}
                  onCategoryClick={onCategoryClick}
                />
              </ArticleLead>
              <div className={`flex flex-col gap-12 ${hasSinglePostSidebar ? 'lg:flex-row' : ''}`}>
                <div
                  className={`grow min-w-0 ${hasSinglePostSidebar ? 'lg:max-w-[calc(100%-420px)]' : 'w-full max-w-4xl mx-auto'}`}
                >
                  {!isRoutePending && selectedPost ? (
                    <SinglePostView
                      presentation={articlePresentation}
                      post={selectedPost}
                      user={user}
                      comments={comments.filter((c) => c.postId === selectedPost.id)}
                      onAddComment={onAddComment}
                      onLikeComment={onLikeComment}
                      onReplyComment={onReplyComment}
                      onLoadMoreComments={onLoadMoreComments}
                      hasMoreComments={hasMoreComments}
                      commentsLoading={commentsLoading}
                      commentsError={commentsError}
                      onLogin={onLogin}
                      settings={settings}
                      onViewProfile={viewProfile}
                      posts={posts}
                      onPostClick={onPostClick || viewPost}
                      isDarkMode={isDarkMode}
                    />
                  ) : (
                    <ThemeSkeleton active variant="article-body" className="min-h-dvh">
                      <SinglePostBody presentation={articlePresentation} settings={settings} />
                    </ThemeSkeleton>
                  )}
                </div>
                {hasSinglePostSidebar && (
                  <StickySidebar className="lg:w-100 shrink-0 space-y-8">
                    {/* Newsletter Widget (Sidebar) */}
                    {settings.newsletter?.enabled &&
                      (settings.newsletter?.position === 'sidebar' ||
                        settings.newsletter?.position === 'both') && (
                        <VonNewsletter
                          settings={settings.newsletter}
                          variant="sidebar"
                          accentColor={settings.theme.primaryColor || '#0ea5ff'}
                          themeColors={{
                            surface: isDarkMode ? '#171717' : '#ffffff',
                            surfaceAlt: isDarkMode ? '#0a0a0a' : '#f8fafc',
                            border: isDarkMode ? '#262626' : '#e2e8f0',
                            text: isDarkMode ? '#fafafa' : '#0f172a',
                            textSecondary: isDarkMode ? '#a3a3a3' : '#64748b',
                          }}
                        />
                      )}

                    {settings.sidebarLayout
                      .filter((widget) => widget.isVisible !== false)
                      .map((widget) => (
                        <VpSidebarWidget
                          key={widget.id}
                          widget={widget}
                          settings={settings}
                          posts={posts}
                          onPostClick={onPostClick || viewPost}
                          onCategoryClick={onCategoryClick}
                          currentPostId={selectedPost?.id}
                          themeColors={{
                            surface: isDarkMode ? '#121212' : '#ffffff',
                            border: isDarkMode ? '#1a1a1a' : '#f1f5f9',
                          }}
                        />
                      ))}
                  </StickySidebar>
                )}
              </div>
            </div>
          ) : isRoutePending ? (
            <PublicRouteLoader />
          ) : currentView === 'home' || currentView === 'category' ? (
            <HomeView
              posts={publishedPosts}
              onViewPost={onPostClick || viewPost}
              settings={settings}
              activeSearchQuery={activeSearchQuery}
              onSearch={handleSearch}
              onClearSearch={() => handleSearch('')}
              onViewProfile={viewProfile}
              allUsers={allUsers}
              selectedCategory={currentView === 'category' ? selectedCategory : null}
              onCategoryClick={onCategoryClick}
              onPublicPostsChange={setPublicTickerPosts}
              resetKey={resetKey}
            />
          ) : currentView === 'page' && selectedPage ? (
            <div className="w-full max-w-5xl mx-auto py-12 animate-fade-in">
              <a
                href={getPublicHomeHref()}
                onClick={(event) => handleCrawlableLinkClick(event, onBackToHome)}
                className="flex items-center gap-3 text-neutral-400 hover:text-neutral-900 dark:hover:text-white mb-8 transition-colors group font-medium"
              >
                <ArrowLeft size={18} className="group-hover:-translate-x-1 transition-transform" />
                Back Home
              </a>
              <h1 className="text-2xl sm:text-3xl md:text-4xl lg:text-5xl font-extrabold text-neutral-900 dark:text-white mb-8">
                {selectedPage.title}
              </h1>
              <ContentRenderer
                html={sanitizeHtml(selectedPage.content)}
                className="prose prose-lg md:prose-xl dark:prose-invert max-w-none"
              />
            </div>
          ) : isProfileRoute ? (
            targetProfile ? (
              <UserProfile
                key={targetProfile.id}
                targetUser={targetProfile}
                currentUser={user}
                posts={posts}
                comments={comments}
                onBack={onBackToHome || goHome}
                onViewPost={onPostClick || viewPost}
                postsPerPage={settings.postsPerPage || 6}
                settings={settings}
                onNavigateAdmin={onNavigateAdmin}
                onUpdateUser={onUpdateUser}
              />
            ) : (
              <div className="text-center py-32">
                <UserIcon size={64} className="text-neutral-400 mx-auto mb-4" />
                <h2 className="text-2xl font-bold text-neutral-800 dark:text-white">
                  User not found.
                </h2>
                <a
                  href={getPublicHomeHref()}
                  onClick={(event) => handleCrawlableLinkClick(event, onBackToHome || goHome)}
                  className="mt-6 text-primary-600 hover:underline font-bold"
                >
                  Return Home
                </a>
              </div>
            )
          ) : (
            <div className="text-center py-32">
              <FileQuestion size={64} className="text-neutral-400 mx-auto mb-4" />
              <h2 className="text-2xl font-bold text-neutral-800 dark:text-white">
                Article not found.
              </h2>
              <a
                href={getPublicHomeHref()}
                onClick={(event) => handleCrawlableLinkClick(event, onBackToHome || goHome)}
                className="mt-6 text-primary-600 hover:underline font-bold"
              >
                Return Home
              </a>
            </div>
          )}
        </main>

        <VonPopupAd show={showPopup} onClose={closePopup} content={settings.ads.popupAd} />

        <footer
          className="py-16 mt-auto"
          style={{
            backgroundColor: 'var(--bg-nav)',
            color: 'var(--text-nav)',
            borderTop: '1px solid rgba(128,128,128,0.2)',
          }}
        >
          <div className="max-w-7xl mx-auto px-6 lg:px-12 space-y-12">
            {/* Newsletter Widget */}
            {settings.newsletter?.enabled &&
              (settings.newsletter?.position === 'footer' ||
                settings.newsletter?.position === 'both') && (
                <VonNewsletter
                  settings={settings.newsletter}
                  variant="footer"
                  accentColor={settings.theme?.primaryColor || '#0ea5ff'}
                  themeColors={{
                    surface: isDarkMode ? 'rgba(255,255,255,0.05)' : 'rgba(0,0,0,0.05)',
                    surfaceAlt: isDarkMode ? 'rgba(255,255,255,0.1)' : 'rgba(0,0,0,0.1)',
                    border: isDarkMode ? 'rgba(255,255,255,0.1)' : 'rgba(0,0,0,0.1)',
                    text: navTextColor,
                    textSecondary: navTextColor,
                  }}
                />
              )}

            <div className="grid grid-cols-1 md:grid-cols-3 gap-12 mb-12">
              {/* Column 1: Brand (Spans 2 columns like TechPress) */}
              <div className="col-span-1 md:col-span-2">
                <div className="flex items-center mb-6">
                  <span
                    className="font-bold text-2xl tracking-tight"
                    style={{ color: 'var(--text-nav)' }}
                  >
                    {settings.siteName}
                  </span>
                </div>
                <p
                  className="text-sm leading-relaxed mb-6 font-light max-w-lg"
                  style={{ opacity: 0.7 }}
                >
                  {settings.siteDescription}
                </p>
                {settings.siteTagline && (
                  <p className="text-xs italic" style={{ opacity: 0.5 }}>
                    {settings.siteTagline}
                  </p>
                )}
              </div>

              {/* Column 2: Useful Links */}
              <div className="col-span-1">
                <h4
                  className="font-bold mb-6 text-sm uppercase tracking-widest"
                  style={{ color: 'var(--text-nav)' }}
                >
                  Explore
                </h4>
                <ul className="space-y-3 text-sm">
                  {settings.theme?.default?.footerLinks &&
                  settings.theme.default.footerLinks.length > 0 ? (
                    settings.theme.default.footerLinks.map((link, idx) => (
                      <li key={idx}>
                        <a
                          href={normalizeSiteUrl(link.url)}
                          target="_blank"
                          rel="noopener noreferrer"
                          className="hover:opacity-100 transition-opacity flex items-center gap-2"
                          style={{ opacity: 0.7 }}
                        >
                          <span
                            className="w-1.5 h-1.5 rounded-full"
                            style={{ backgroundColor: 'var(--text-nav)', opacity: 0.4 }}
                          ></span>
                          {link.label}
                        </a>
                      </li>
                    ))
                  ) : (
                    <>
                      <li>
                        <a
                          href={getPublicHomeHref()}
                          onClick={(event) =>
                            handleCrawlableLinkClick(event, onBackToHome || goHome)
                          }
                          className="hover:opacity-100 transition-opacity cursor-pointer"
                          style={{ opacity: 0.7 }}
                        >
                          Home
                        </a>
                      </li>
                      <li>
                        <span
                          className="hover:opacity-100 transition-opacity"
                          style={{ opacity: 0.7 }}
                        >
                          About
                        </span>
                      </li>
                    </>
                  )}
                </ul>
              </div>
            </div>

            <div
              className="pt-8 flex flex-col md:flex-row justify-between items-center text-sm font-light gap-4"
              style={{ borderTop: '1px solid rgba(128,128,128,0.2)', opacity: 0.6 }}
            >
              <p>
                {settings.footerCopyright ||
                  `Powered by VonCMS @ ${new Date().getFullYear()}. All rights reserved.`}
              </p>
              <div
                className="flex flex-wrap items-center justify-center gap-x-6 gap-y-2"
                style={{ opacity: 0.5 }}
              >
                <a
                  href={rssPath}
                  className="hover:opacity-100 transition-opacity flex items-center gap-1.5"
                  title="RSS Feed"
                >
                  <Rss size={14} />
                  <span>RSS</span>
                </a>
                <CookiePreferencesButton className="hover:opacity-100 transition-opacity" />
                <p>Designed for performance.</p>
              </div>
            </div>
          </div>
        </footer>
      </div>
    </div>
  );
};

export default DefaultLayout;
