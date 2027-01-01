import React, { useState, useMemo } from 'react';
import { Post, SiteSettings } from '../../../types';
import { getPublicCategoryHref, getPublicHomeHref } from '../../../utils/siteUtils';
import { handleCrawlableLinkClick } from '../../../utils/linkEvents';

// Theme SDK
import {
  LoadMoreButton,
  AdBlock,
  usePublicPostsQuery,
  ThemeSkeleton,
  skeletonPosts,
  PublicDiscoveryRefreshStatus,
} from '../../shared';
import { PortfolioSettings, PortfolioColors } from '../portfolioTheme';
import ProjectCard from './ProjectCard';

// ===== PROJECTS SECTION =====
const ProjectsSection = ({
  projects,
  settings,
  siteSettings,
  colors,
  onProjectClick,
  selectedCategory,
  onCategoryClick,
}: {
  projects: Post[];
  settings: PortfolioSettings;
  siteSettings: SiteSettings;
  colors: PortfolioColors;
  onProjectClick: (id: string) => void;
  selectedCategory?: string | null;
  onCategoryClick?: (category: string) => void;
}) => {
  const gridCols = {
    2: 'grid-cols-1 md:grid-cols-2',
    3: 'grid-cols-1 md:grid-cols-2 lg:grid-cols-3',
    4: 'grid-cols-1 md:grid-cols-2 lg:grid-cols-4',
  };

  // Category Filter State
  const [activeCategory, setActiveCategory] = useState<string>(selectedCategory || 'all');
  const [previousSelectedCategory, setPreviousSelectedCategory] = useState(selectedCategory);

  // Follow the address in the same render, so the old projects do not outlive it.
  if (previousSelectedCategory !== selectedCategory) {
    setPreviousSelectedCategory(selectedCategory);
    setActiveCategory(selectedCategory || 'all');
  }

  // Get unique categories from projects
  const categories = useMemo(() => {
    const cats = new Set<string>();
    projects.forEach((p: Post) => {
      if (p.category) cats.add(p.category);
    });
    return ['all', ...Array.from(cats)];
  }, [projects]);

  // Pagination State (Respects Global 'Posts Per Page' setting)
  const perPage = siteSettings.postsPerPage || 6;
  const publicPosts = usePublicPostsQuery({
    initialPosts: projects,
    category: activeCategory === 'all' ? null : activeCategory,
    limit: perPage,
  });

  const filteredProjects = publicPosts.posts;
  const hasMore = publicPosts.hasMore;
  const loadingMore = publicPosts.loadingMore;
  const onLoadMore = publicPosts.loadMore;
  const isInitialDiscoveryLoading = publicPosts.isLoading && filteredProjects.length === 0;
  const isCategoryRefreshing =
    activeCategory !== 'all' && publicPosts.isLoading && filteredProjects.length > 0;

  return (
    <section
      id="projects"
      className="py-20 px-6"
      style={{ background: colors.bgSecondary }}
      aria-busy={isCategoryRefreshing || undefined}
    >
      <div className="max-w-7xl mx-auto">
        {/* Section header */}
        <div className="text-center mb-16">
          <span
            className="inline-block px-4 py-2 rounded-full text-sm font-medium mb-4"
            style={{
              background: colors.accentLight,
              color: colors.accent,
            }}
          >
            Portfolio
          </span>
          <h2
            className="text-2xl sm:text-3xl md:text-4xl font-bold mb-4"
            style={{ color: colors.text }}
          >
            {settings.projectsTitle}
          </h2>
          <p className="text-lg max-w-2xl mx-auto" style={{ color: colors.textSecondary }}>
            {settings.projectsSubtitle}
          </p>
        </div>

        {/* Category Filter Buttons */}
        {categories.length > 2 && (
          <div className="flex flex-wrap justify-center gap-3 mb-12">
            {categories.map((cat) => (
              <a
                key={cat}
                href={cat === 'all' ? getPublicHomeHref() : getPublicCategoryHref(cat)}
                onClick={(event) =>
                  handleCrawlableLinkClick(event, () => {
                    // The address drives the list, so it changes together with the scroll.
                    if (!onCategoryClick) setActiveCategory(cat);
                    onCategoryClick?.(cat === 'all' ? '' : cat);
                  })
                }
                className={`px-5 py-2 rounded-full text-sm font-medium transition-all duration-300 ${
                  activeCategory === cat ? 'scale-105 shadow-lg' : 'hover:scale-105'
                }`}
                style={{
                  background: activeCategory === cat ? colors.accent : colors.bgTertiary,
                  color: activeCategory === cat ? '#fff' : colors.textSecondary,
                  border: `1px solid ${activeCategory === cat ? colors.accent : colors.cardBorder}`,
                }}
              >
                {cat === 'all' ? 'All Projects' : cat}
              </a>
            ))}
          </div>
        )}

        <PublicDiscoveryRefreshStatus
          active={isCategoryRefreshing}
          className="mx-auto mb-8"
          style={{ color: colors.accent }}
        />

        {!isInitialDiscoveryLoading && publicPosts.error && filteredProjects.length === 0 ? (
          <p
            role="alert"
            className="py-12 text-center text-sm"
            style={{ color: colors.textSecondary }}
          >
            {publicPosts.error}
          </p>
        ) : (
          <>
            {/* Projects grid */}
            <ThemeSkeleton active={isInitialDiscoveryLoading}>
              <div className={`grid ${gridCols[settings.projectColumns as 2 | 3 | 4]} gap-8`}>
                {(isInitialDiscoveryLoading
                  ? skeletonPosts(settings.projectColumns * 2)
                  : filteredProjects
                ).map((project: Post, index: number) => (
                  <React.Fragment key={project.id}>
                    <ProjectCard
                      key={project.id}
                      project={project}
                      colors={colors}
                      settings={settings}
                      siteSettings={siteSettings}
                      index={index}
                      onClick={onProjectClick}
                      imageMode={
                        settings.projectColumns === 4
                          ? 'gridFourMd'
                          : settings.projectColumns === 3
                            ? 'gridThreeMd'
                            : 'gridTwoMd'
                      }
                    />
                    {!isInitialDiscoveryLoading &&
                      siteSettings.ads?.adsEnabled &&
                      siteSettings.ads?.inFeedAd &&
                      (index + 1) % (siteSettings.ads.inFeedFrequency || 6) === 0 && (
                        <div className="col-span-full min-w-0 py-4 ad-slot-flex">
                          <AdBlock content={siteSettings.ads.inFeedAd} slotId={`infeed-${index}`} />
                        </div>
                      )}
                  </React.Fragment>
                ))}
              </div>
            </ThemeSkeleton>
            {/* Load More Button */}
            <div className="mt-16">
              <LoadMoreButton
                loading={loadingMore}
                hasMore={hasMore}
                onLoadMore={onLoadMore}
                href={publicPosts.nextPageHref}
                label="Show More Projects"
                style={{
                  background: colors.bgSecondary,
                  color: colors.text,
                  border: `1px solid ${colors.cardBorder}`,
                  borderRadius: '9999px', // Maintain rounded-full look
                }}
              />
            </div>

            {!isInitialDiscoveryLoading && filteredProjects.length === 0 && (
              <div
                className="text-center py-20 rounded-2xl"
                style={{ background: colors.bgTertiary }}
              >
                <span className="text-6xl mb-4 block">📁</span>
                <p style={{ color: colors.textSecondary }}>No projects yet</p>
              </div>
            )}
          </>
        )}
      </div>
    </section>
  );
};

export default ProjectsSection;
