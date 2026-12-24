import { useState, useEffect } from 'react';
import Gravatar from '../../../components/Gravatar';
import { NavItem } from '../../../types';
import { X, Menu, Moon, Sun } from 'lucide-react';
import { ThemeLayoutProps } from '../../types';
import {
  getHeaderIdentityState,
  getPublicHomeHref,
  isPublicHomeTarget,
  getPublicProfileHref,
  getSameSiteCategoryNavigation,
  normalizeSiteUrl,
} from '../../../utils/siteUtils';
import { handleCrawlableLinkClick } from '../../../utils/linkEvents';
import ThemeLogo from '../../shared/components/ThemeLogo';
import PublicNavigationLink from '../../shared/components/PublicNavigationLink';
import { SafeImage } from '../../../components/SafeImage';
import {
  getOverflowNavigationItems,
  getVisibleNavigationItems,
  shouldUseTabletBurgerMenu,
} from '../../../utils/navigation';
import { PortfolioColors } from '../portfolioTheme';

type PortfolioNavProps = Pick<
  ThemeLayoutProps,
  | 'toggleDarkMode'
  | 'user'
  | 'isAuthLoading'
  | 'onLogin'
  | 'onLogout'
  | 'onNavigateAdmin'
  | 'onViewProfile'
  | 'onBackToHome'
  | 'onPageClick'
  | 'onPostClick'
  | 'onCategoryClick'
  | 'settings'
  | 'posts'
  | 'pages'
> & {
  colors: PortfolioColors;
  siteName: string;
  isDark: boolean;
  transparentTextColor?: string;
};

// ===== NAVIGATION =====
const PortfolioNav = ({
  colors,
  siteName,
  isDark,
  toggleDarkMode,
  user,
  isAuthLoading,
  onLogin,
  onLogout,
  onNavigateAdmin,
  onViewProfile,
  onBackToHome,
  onPageClick,
  onPostClick,
  onCategoryClick,
  settings,
  posts,
  pages,
  transparentTextColor,
}: PortfolioNavProps) => {
  const [isScrolled, setIsScrolled] = useState(false);
  const [showUserMenu, setShowUserMenu] = useState(false);
  const [isMobileMenuOpen, setIsMobileMenuOpen] = useState(false);
  const navigationItems = settings?.navigation || [];
  const headerIdentity = getHeaderIdentityState(settings);
  const visibleNavigationItems = getVisibleNavigationItems(navigationItems);
  const overflowNavigationItems = getOverflowNavigationItems(navigationItems);
  const useTabletBurgerMenu = shouldUseTabletBurgerMenu(navigationItems);
  const desktopNavigationItemClassName = `${
    useTabletBurgerMenu ? 'hidden lg:block' : 'hidden md:block'
  } text-sm font-medium transition-colors hover:opacity-80 bg-transparent border-none cursor-pointer`;
  const compactNavigationClassName = useTabletBurgerMenu ? 'lg:hidden' : 'md:hidden';

  useEffect(() => {
    const handleScroll = () => setIsScrolled(window.scrollY > 50);
    window.addEventListener('scroll', handleScroll);
    return () => window.removeEventListener('scroll', handleScroll);
  }, []);

  const handleNavigationItem = (nav: NavItem, closeMobileMenu = false) => {
    if (closeMobileMenu) setIsMobileMenuOpen(false);
    if (isPublicHomeTarget(nav.url)) return onBackToHome();
    if (nav.url.startsWith('page:') && onPageClick) {
      const pageId = nav.url.split(':')[1];
      const page = pages?.find(
        (item: import('../../../types').Page) => item.id === pageId || item.slug === pageId
      );
      return onPageClick(page?.slug || pageId);
    }
    if (nav.url.startsWith('post:') && onPostClick) {
      return onPostClick(nav.url.split(':')[1]);
    }
    const categoryTarget = getSameSiteCategoryNavigation(nav.url);
    if (categoryTarget !== null && onCategoryClick) {
      return onCategoryClick(categoryTarget);
    }
    window.location.href = normalizeSiteUrl(nav.url);
  };

  return (
    <nav
      className={`fixed left-0 right-0 z-50 transition-all duration-300 ${isScrolled ? 'py-4' : 'py-6'}`}
      style={{
        top: 'var(--top-bar-height, 0px)',
        background: isScrolled ? `${colors.bg}E6` : 'transparent',
        backdropFilter: isScrolled ? 'blur(20px)' : 'none',
        borderBottom: isScrolled ? `1px solid ${colors.cardBorder}` : 'none',
      }}
    >
      <div className="max-w-7xl mx-auto px-6 flex items-center justify-between gap-3">
        <a
          href={getPublicHomeHref()}
          onClick={(event) => handleCrawlableLinkClick(event, onBackToHome)}
          className="min-w-0 flex items-center gap-3 bg-transparent border-none cursor-pointer"
          title={siteName || 'Portfolio'}
        >
          {headerIdentity.showUploadedLogo && (
            <ThemeLogo
              src={settings.logoUrl || ''}
              alt={siteName}
              useLogoAsTitle={headerIdentity.logoUsesTitleSlot}
              invertLogoInDarkMode={settings?.invertLogoInDarkMode}
              className="min-w-0 shrink!"
            />
          )}
          {headerIdentity.showTitle && (
            <span
              className="min-w-0 text-xl font-bold max-w-50 truncate"
              style={{
                color: !isScrolled && transparentTextColor ? transparentTextColor : colors.text,
              }}
            >
              {siteName || 'Portfolio'}
            </span>
          )}
        </a>

        <div className="flex shrink-0 items-center gap-4">
          {/* Standard Navigation */}
          {visibleNavigationItems.map((nav: import('../../../types').NavItem) => (
            <PublicNavigationLink
              key={nav.id}
              nav={nav}
              settings={settings}
              posts={posts}
              pages={pages}
              onNavigate={() => handleNavigationItem(nav)}
              className={desktopNavigationItemClassName}
              style={{
                color:
                  !isScrolled && transparentTextColor ? transparentTextColor : colors.textSecondary,
              }}
            >
              {nav.label || nav.url}
            </PublicNavigationLink>
          ))}

          {/* More Dropdown */}
          {overflowNavigationItems.length > 0 && (
            <div
              className={`relative group ${
                useTabletBurgerMenu ? 'hidden lg:block' : 'hidden md:block'
              }`}
            >
              <button
                className="text-sm font-medium transition-colors hover:opacity-80 flex items-center gap-1 bg-transparent border-none cursor-pointer"
                style={{
                  color:
                    !isScrolled && transparentTextColor
                      ? transparentTextColor
                      : colors.textSecondary,
                }}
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
                className="absolute top-full right-0 mt-2 w-48 py-2 rounded-xl shadow-xl border overflow-hidden z-50 opacity-0 invisible group-hover:opacity-100 group-hover:visible group-focus-within:opacity-100 group-focus-within:visible transition-all before:absolute before:-top-2 before:left-0 before:right-0 before:h-2 before:content-['']"
                style={{ background: colors.bgSecondary, borderColor: colors.cardBorder }}
              >
                {overflowNavigationItems.map((nav: import('../../../types').NavItem) => (
                  <PublicNavigationLink
                    key={nav.id}
                    nav={nav}
                    settings={settings}
                    posts={posts}
                    pages={pages}
                    onNavigate={() => handleNavigationItem(nav)}
                    className="block w-full px-4 py-3 text-left text-sm hover:opacity-80 transition-opacity bg-transparent border-none cursor-pointer"
                    style={{ color: colors.text }}
                  >
                    {nav.label || nav.url}
                  </PublicNavigationLink>
                ))}
              </div>
            </div>
          )}

          {/* User section */}
          {isAuthLoading ? (
            <span
              className="block h-10 w-20 shrink-0 rounded-full border pointer-events-none"
              style={{ backgroundColor: colors.bgTertiary, borderColor: colors.cardBorder }}
              data-auth-placeholder="true"
              aria-hidden="true"
            />
          ) : user ? (
            <div className="relative">
              <button
                onClick={() => setShowUserMenu(!showUserMenu)}
                className="flex items-center gap-2 px-3 py-2 rounded-full transition-all"
                style={{ background: colors.bgTertiary }}
                aria-label="User Menu"
              >
                <SafeImage
                  src={user.avatar}
                  alt={user.username}
                  className="w-7 h-7 rounded-full object-cover"
                  fallback={
                    <Gravatar
                      email={user.email}
                      alt={user.display_name || user.username}
                      size={28}
                      className="rounded-full"
                    />
                  }
                />
                <span
                  className="text-sm font-medium hidden sm:block"
                  style={{ color: colors.text }}
                >
                  {user.username}
                </span>
              </button>

              {showUserMenu && (
                <div
                  className="absolute right-0 mt-2 w-48 rounded-xl shadow-xl border overflow-hidden z-50"
                  style={{ background: colors.bgSecondary, borderColor: colors.cardBorder }}
                >
                  <a
                    href={getPublicProfileHref(user.username)}
                    onClick={(event) =>
                      handleCrawlableLinkClick(event, () => {
                        onViewProfile(user.username);
                        setShowUserMenu(false);
                      })
                    }
                    className="block w-full px-4 py-3 text-left text-sm hover:opacity-80 transition-opacity"
                    style={{ color: colors.text }}
                  >
                    👤 View Profile
                  </a>
                  {['Admin', 'Moderator', 'Writer'].includes(user.role) && (
                    <button
                      onClick={() => {
                        onNavigateAdmin();
                        setShowUserMenu(false);
                      }}
                      className="w-full px-4 py-3 text-left text-sm hover:opacity-80 transition-opacity"
                      style={{ color: colors.text }}
                    >
                      ⚙️ Dashboard
                    </button>
                  )}
                  <div style={{ borderTop: `1px solid ${colors.cardBorder}` }} />
                  <button
                    onClick={() => {
                      onLogout();
                      setShowUserMenu(false);
                    }}
                    className="w-full px-4 py-3 text-left text-sm text-red-500 hover:opacity-80 transition-opacity"
                  >
                    🚪 Logout
                  </button>
                </div>
              )}
            </div>
          ) : (
            <button
              onClick={onLogin}
              className="px-4 py-2 rounded-full text-sm font-semibold text-white transition-all hover:scale-105"
              style={{ background: colors.accent }}
            >
              Login
            </button>
          )}

          {/* Dark mode toggle */}
          <button
            onClick={toggleDarkMode}
            aria-label={isDark ? 'Switch to light mode' : 'Switch to dark mode'}
            className="p-2 rounded-full transition-colors"
            style={{ background: colors.bgTertiary }}
          >
            {isDark ? (
              <Moon size={20} className="text-blue-400" />
            ) : (
              <Sun size={20} className="text-amber-500" />
            )}
          </button>

          {/* Mobile Menu Toggle */}
          <button
            onClick={() => setIsMobileMenuOpen(!isMobileMenuOpen)}
            className={`${compactNavigationClassName} p-2 rounded-full transition-colors bg-transparent border-none cursor-pointer`}
            style={{
              color: !isScrolled && transparentTextColor ? transparentTextColor : colors.text,
            }}
            aria-label={isMobileMenuOpen ? 'Close Mobile Menu' : 'Open Mobile Menu'}
          >
            {isMobileMenuOpen ? <X size={24} /> : <Menu size={24} />}
          </button>
        </div>
      </div>

      {/* Mobile Menu Overlay */}
      {isMobileMenuOpen && (
        <div
          className={`${compactNavigationClassName} absolute top-full left-0 right-0 py-6 px-6 shadow-xl border-t animate-slide-in-top`}
          style={{ background: colors.bgSecondary, borderColor: colors.cardBorder }}
        >
          <div className="flex flex-col gap-4">
            {navigationItems.map((nav: import('../../../types').NavItem) => (
              <PublicNavigationLink
                key={nav.id}
                nav={nav}
                settings={settings}
                posts={posts}
                pages={pages}
                onNavigate={() => handleNavigationItem(nav, true)}
                className="text-left py-2 text-lg font-medium border-b bg-transparent cursor-pointer"
                style={{ color: colors.text, borderColor: colors.cardBorder }}
              >
                {nav.label || nav.url}
              </PublicNavigationLink>
            ))}
          </div>
        </div>
      )}
    </nav>
  );
};

export default PortfolioNav;
