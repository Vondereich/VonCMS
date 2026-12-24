import PublicRouteLoader from '../../components/PublicRouteLoader';
import { useState, useMemo } from 'react';
import { ThemeLayoutProps } from '../types';

// Theme SDK
import {
  VonSEO,
  AdBlock,
  useAdsPopup,
  usePublicProfile,
  VonPopupAd,
  ThemeSkeleton,
  getArticleLeadPost,
} from '../shared';
import { isSystemPluginActive } from '../../utils/pluginRuntime';
import { PortfolioSettings, defaultSettings, getColors } from './portfolioTheme';
import { HeroFullscreen, HeroSplit, HeroMinimal } from './components/PortfolioHero';
import ProjectsSection from './components/ProjectsSection';
import PortfolioFooter from './components/PortfolioFooter';
import PortfolioNav from './components/PortfolioNav';
import SingleProject, { ProjectBody, ProjectLead } from './components/SingleProject';
import SinglePage from './components/SinglePage';
import PortfolioProfile from './components/PortfolioProfile';

// ==========================================
// PORTFOLIO THEME v1.0
// A stunning single-page portfolio showcase
// ==========================================

// ===== MAIN LAYOUT COMPONENT =====
const PortfolioLayout = ({
  posts,
  pages,
  settings: siteSettings,
  isDarkMode,
  toggleDarkMode,
  onPostClick,
  onPageClick,
  currentView,
  selectedPost,
  selectedPage,
  onBackToHome,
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
  selectedProfile,
  onLoadMoreComments,
  hasMoreComments,
  commentsLoading,
  commentsError,
  selectedCategory,
  onCategoryClick,
  allUsers,
  onUpdateUser,
}: ThemeLayoutProps) => {
  // Portfolio settings (merge from saved config)
  const portfolioSettings: PortfolioSettings = useMemo(
    () =>
      ({
        ...defaultSettings,
        ...(siteSettings.theme.portfolio || {}),
      }) as PortfolioSettings,
    [siteSettings.theme.portfolio]
  );

  // Get colors
  const colors = useMemo(
    () => getColors(isDarkMode, portfolioSettings.accentColor),
    [isDarkMode, portfolioSettings.accentColor]
  );
  const shouldRenderVonSEO = !isRoutePending && isSystemPluginActive(siteSettings, 'vp_von_seo');

  // Filter published posts as projects
  const projects = useMemo(() => posts.filter((p) => p.status === 'published'), [posts]);

  // Shared Hooks
  const { showPopup, closePopup } = useAdsPopup(siteSettings.ads);
  const { targetProfile, isLoading: isLoadingProfile } = usePublicProfile(
    selectedProfile,
    allUsers,
    siteSettings.adminProfile
  );

  // Get featured image from first project
  const featuredImage = projects[0]?.image;
  const featuredImageSrcSet = projects[0]?.imageSrcSet;

  // Site info
  const siteName = siteSettings.siteName || 'Portfolio';
  const tagline = siteSettings.siteDescription || '';

  // Handle Home Reset
  const [resetKey, setResetKey] = useState(0);
  const handleGoHome = () => {
    onBackToHome();
    setResetKey((prev) => prev + 1);
  };

  // Main Render with persistence
  return (
    <div
      style={{ background: colors.bg }}
      className={`min-h-screen flex flex-col ${isDarkMode ? 'dark' : ''}`}
    >
      <VonPopupAd show={showPopup} onClose={closePopup} content={siteSettings.ads.popupAd} />

      {siteSettings.ads?.adsEnabled && siteSettings.ads?.headerAd && (
        <div className="pt-24 pb-6">
          <div className="max-w-7xl mx-auto px-6 ad-slot-flex">
            <AdBlock content={siteSettings.ads.headerAd} slotId="header" />
          </div>
        </div>
      )}

      <PortfolioNav
        colors={colors}
        siteName={siteName}
        isDark={isDarkMode}
        toggleDarkMode={toggleDarkMode}
        user={user}
        isAuthLoading={isAuthLoading}
        onLogin={onLogin}
        onLogout={onLogout}
        onNavigateAdmin={onNavigateAdmin}
        onViewProfile={onViewProfile}
        onBackToHome={handleGoHome}
        posts={posts}
        pages={pages}
        onPageClick={onPageClick}
        onPostClick={onPostClick}
        onCategoryClick={onCategoryClick}
        settings={siteSettings}
      />

      {(() => {
        if (isPostRoutePending) {
          return (
            <ThemeSkeleton active variant="article" className="min-h-dvh flex-1">
              <ProjectLead
                project={getArticleLeadPost(selectedPost, pendingPost)}
                colors={colors}
                settings={siteSettings}
                onBack={onBackToHome}
              />
              <div className="max-w-4xl mx-auto px-6 py-16">
                <ProjectBody
                  project={getArticleLeadPost(selectedPost, pendingPost)}
                  colors={colors}
                  settings={siteSettings}
                />
              </div>
            </ThemeSkeleton>
          );
        }

        if (isRoutePending) {
          return (
            <main className="flex-1 pt-24">
              <PublicRouteLoader />
            </main>
          );
        }

        // Render based on current view
        if (currentView === 'single-post' && selectedPost) {
          return (
            <>
              {shouldRenderVonSEO && (
                <VonSEO
                  settings={siteSettings}
                  currentView={currentView}
                  selectedPost={selectedPost}
                  selectedPage={selectedPage}
                  selectedProfile={
                    selectedProfile
                      ? allUsers?.find((u) => u.username === selectedProfile) || null
                      : null
                  }
                  selectedCategory={selectedCategory}
                />
              )}
              <div className="flex-1">
                <SingleProject
                  project={selectedPost}
                  colors={colors}
                  settings={siteSettings}
                  onBack={onBackToHome}
                  comments={(comments || []).filter((c) => c.postId === selectedPost.id)}
                  user={user}
                  onAddComment={onAddComment}
                  onLikeComment={onLikeComment}
                  onReplyComment={onReplyComment}
                  onLoadMoreComments={onLoadMoreComments}
                  hasMoreComments={hasMoreComments}
                  commentsLoading={commentsLoading}
                  commentsError={commentsError}
                  onLogin={onLogin}
                  onViewProfile={onViewProfile}
                  posts={posts}
                  onPostClick={onPostClick}
                />
              </div>
            </>
          );
        }

        if (currentView === 'page' && selectedPage) {
          return (
            <>
              {shouldRenderVonSEO && (
                <VonSEO
                  settings={siteSettings}
                  currentView={currentView}
                  selectedPost={selectedPost}
                  selectedPage={selectedPage}
                  selectedProfile={
                    selectedProfile
                      ? allUsers?.find((u) => u.username === selectedProfile) || null
                      : null
                  }
                  selectedCategory={selectedCategory}
                />
              )}
              <div className="flex-1">
                <SinglePage page={selectedPage} colors={colors} onBack={onBackToHome} />
              </div>
            </>
          );
        }

        if (currentView === 'profile' && selectedProfile) {
          if (isLoadingProfile) {
            return (
              <main className="flex-1 pt-24">
                <PublicRouteLoader />
              </main>
            );
          }
          if (!targetProfile) return <main className="flex-1 min-h-dvh" />;

          return (
            <>
              {shouldRenderVonSEO && (
                <VonSEO
                  settings={siteSettings}
                  currentView={currentView}
                  selectedPost={selectedPost}
                  selectedPage={selectedPage}
                  selectedProfile={targetProfile}
                  selectedCategory={selectedCategory}
                />
              )}

              <PortfolioProfile
                key={targetProfile.id}
                profileUser={targetProfile}
                currentUser={user}
                projects={projects}
                comments={comments}
                colors={colors}
                settings={siteSettings}
                onPostClick={onPostClick}
                onBack={handleGoHome}
                onUpdateUser={onUpdateUser}
              />
            </>
          );
        }

        // Home View (Hero + Projects)
        const HeroComponent = {
          fullscreen: HeroFullscreen,
          split: HeroSplit,
          minimal: HeroMinimal,
        }[portfolioSettings.heroStyle];

        return (
          <>
            {shouldRenderVonSEO && (
              <VonSEO
                settings={siteSettings}
                currentView={currentView}
                selectedPost={selectedPost}
                selectedPage={selectedPage}
                selectedProfile={
                  selectedProfile
                    ? allUsers?.find((u) => u.username === selectedProfile) || null
                    : null
                }
                selectedCategory={selectedCategory}
              />
            )}

            <div className="flex-1">
              <HeroComponent
                settings={portfolioSettings}
                name={siteName}
                tagline={tagline}
                colors={colors}
                isDark={isDarkMode}
                featuredImage={featuredImage}
                featuredImageSrcSet={featuredImageSrcSet}
              />

              <ProjectsSection
                key={resetKey}
                projects={projects}
                settings={portfolioSettings}
                siteSettings={siteSettings}
                colors={colors}
                onProjectClick={onPostClick}
                selectedCategory={selectedCategory}
                onCategoryClick={onCategoryClick}
              />
            </div>
          </>
        );
      })()}

      <PortfolioFooter colors={colors} settings={siteSettings} />

      {/* Custom CSS animations */}
      <style>{`
                @keyframes fadeIn {
                    from { opacity: 0; }
                    to { opacity: 1; }
                }
                @keyframes slideUp {
                    from { opacity: 0; transform: translateY(2rem); }
                    to { opacity: 1; transform: translateY(0); }
                }
            `}</style>
    </div>
  );
};

export default PortfolioLayout;
