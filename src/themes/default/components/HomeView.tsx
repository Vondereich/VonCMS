import React, { useState, useMemo, useRef, useEffect } from 'react';
import { Post, User, SiteSettings } from '../../../types';
import { Search, X, FileQuestion } from 'lucide-react';
import {
  getPermalink,
  getPublicCategoryHref,
  getPublicHomeHref,
  getPublicProfileHref,
} from '../../../utils/siteUtils';
import { handleCrawlableLinkClick } from '../../../utils/linkEvents';
import ThemeImage from '../../shared/ThemeImage';

// Theme SDK
import {
  getContentAuthorUsername,
  AuthorLink,
  LoadMoreButton,
  PUBLIC_SEARCH_MAX_LENGTH,
  normalizePublicSearchInput,
  usePublicPostsQuery,
  ThemeSkeleton,
  skeletonPosts,
  PublicDiscoveryRefreshStatus,
  formatDate,
  getPostPublishTimestamp,
  decodeEntities,
  AdBlock,
  getResponsiveImageAttributes,
} from '../../shared';
import UserAvatar from './UserAvatar';

const HomeView: React.FC<{
  posts: Post[];
  onViewPost: (id: string) => void;
  settings: SiteSettings;
  activeSearchQuery: string;
  onSearch: (query: string) => void;
  onClearSearch: () => void;
  onViewProfile: (username: string) => void;
  allUsers?: User[];
  selectedCategory?: string | null;
  onCategoryClick?: (category: string) => void;
  onPublicPostsChange?: (posts: Post[]) => void;
  resetKey?: number;
}> = ({
  posts,
  onViewPost,
  settings,
  activeSearchQuery,
  onSearch,
  onClearSearch,
  onViewProfile,
  allUsers = [],
  selectedCategory,
  onCategoryClick,
  onPublicPostsChange,
}) => {
  const postsPerPage = settings.postsPerPage || 6;
  const [localSearchTerm, setLocalSearchTerm] = useState(activeSearchQuery);

  // Filter by Category
  const categoryFilteredPosts = useMemo(
    () => (selectedCategory ? posts.filter((p) => p.category === selectedCategory) : posts),
    [selectedCategory, posts]
  );

  const publicPosts = usePublicPostsQuery({
    initialPosts: categoryFilteredPosts,
    category: selectedCategory,
    search: activeSearchQuery,
    limit: postsPerPage,
  });

  const finalPosts = publicPosts.posts;
  const discoveryScope = `${selectedCategory || ''}\u0000${activeSearchQuery}`;
  const previousDiscoveryScopeRef = useRef(discoveryScope);
  const discoveryScopeChanged = previousDiscoveryScopeRef.current !== discoveryScope;

  useEffect(() => {
    previousDiscoveryScopeRef.current = discoveryScope;
  }, [discoveryScope]);

  useEffect(() => {
    if (
      !discoveryScopeChanged &&
      !selectedCategory &&
      !activeSearchQuery &&
      !publicPosts.isLoading
    ) {
      onPublicPostsChange?.(publicPosts.posts);
    }
  }, [
    activeSearchQuery,
    discoveryScopeChanged,
    onPublicPostsChange,
    publicPosts.isLoading,
    publicPosts.posts,
    selectedCategory,
  ]);

  // Sync from parent
  useEffect(() => {
    setLocalSearchTerm(activeSearchQuery);
  }, [activeSearchQuery]);

  const handleClearSearch = () => {
    setLocalSearchTerm('');
    onClearSearch();
  };
  const searchLimitExceeded = localSearchTerm.length >= PUBLIC_SEARCH_MAX_LENGTH;

  const hasMorePosts = publicPosts.hasMore;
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
  const isInitialDiscoveryLoading = publicPosts.isLoading && finalPosts.length === 0;
  const currentPosts = isInitialDiscoveryLoading ? skeletonPosts(6) : finalPosts;
  const isCategoryRefreshing =
    Boolean(selectedCategory) && publicPosts.isLoading && finalPosts.length > 0;

  const handleLoadMore = publicPosts.loadMore;
  const loadingMore = publicPosts.loadingMore;

  return (
    <div
      className="animate-fade-in w-full max-w-7xl mx-auto"
      style={{ minHeight: finalPosts.length === 0 ? '100svh' : undefined }}
      aria-busy={isCategoryRefreshing || undefined}
    >
      {!selectedCategory && <h1 className="sr-only">{settings.siteName}</h1>}
      <div className="max-w-md mx-auto relative mb-8 mt-8">
        <div className="relative group">
          <input
            aria-label="Search articles"
            id="default-search"
            name="search"
            type="text"
            placeholder="Search articles..."
            value={localSearchTerm}
            maxLength={PUBLIC_SEARCH_MAX_LENGTH}
            onChange={(e) => {
              const nextSearch = normalizePublicSearchInput(e.target.value);
              setLocalSearchTerm(nextSearch);
              onSearch(nextSearch);
            }}
            className="w-full px-6 py-4 rounded-full bg-white dark:bg-neutral-800 border border-neutral-200 dark:border-neutral-700 shadow-xl shadow-neutral-200/40 dark:shadow-none focus:ring-2 focus:ring-primary-500 focus:outline-hidden text-neutral-800 dark:text-white pl-14 transition-all"
          />
          <div className="absolute left-5 top-1/2 -translate-y-1/2 text-neutral-400">
            <Search size={20} />
          </div>
          {localSearchTerm && (
            <button
              onClick={handleClearSearch}
              className="absolute right-5 top-1/2 -translate-y-1/2 text-neutral-400 hover:text-neutral-600 dark:hover:text-white bg-neutral-100 dark:bg-neutral-700 rounded-full p-1"
              title="Clear Search"
              aria-label="Clear Search"
            >
              <X size={14} />
            </button>
          )}
        </div>
        {searchLimitExceeded && (
          <p className="mt-2 text-center text-xs font-medium text-amber-600 dark:text-amber-400">
            Search is limited to {PUBLIC_SEARCH_MAX_LENGTH} characters.
          </p>
        )}
      </div>

      <div className="w-full">
        <div>
          {selectedCategory && (
            <div className="mb-8 text-center animate-fade-in">
              <h1 className="text-2xl font-bold text-neutral-800 dark:text-white">
                Category: <span className="text-primary-600">"{selectedCategory}"</span>
              </h1>
              <PublicDiscoveryRefreshStatus
                active={isCategoryRefreshing}
                className="mx-auto mt-3 text-primary-600 dark:text-primary-400"
              />
              <a
                href={getPublicHomeHref()}
                className="text-sm text-neutral-500 hover:text-primary-600 mt-2 hover:underline"
                onClick={(event) =>
                  handleCrawlableLinkClick(event, () => {
                    if (onCategoryClick) onCategoryClick('');
                    else window.location.href = getPublicHomeHref();
                  })
                }
              >
                View All Categories
              </a>
            </div>
          )}
          {localSearchTerm && searchResultsCount > 0 && !selectedCategory && (
            <div className="mb-8 text-center animate-fade-in">
              <h3 className="text-2xl font-bold text-neutral-800 dark:text-white">
                Results for: <span className="text-primary-600">"{localSearchTerm}"</span>
              </h3>
              <p className="text-neutral-500">{searchResultsCopy}</p>
            </div>
          )}
          {currentPosts.length > 0 ? (
            <ThemeSkeleton active={isInitialDiscoveryLoading}>
              <div className="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-10 opacity-100 transition-opacity duration-300">
                {currentPosts.map((post, index) => (
                  <React.Fragment key={post.id}>
                    <article
                      className="group flex flex-col h-full bg-white dark:bg-neutral-900 border border-neutral-100 dark:border-neutral-800 hover:border-neutral-200 dark:hover:border-neutral-700 hover:shadow-2xl hover:shadow-neutral-200/50 dark:hover:shadow-none transition-all duration-300 cursor-pointer overflow-hidden"
                      style={{ borderRadius: settings.theme.borderRadius }}
                      onClick={() => onViewPost(post.id)}
                    >
                      <a
                        href={getPermalink(post, settings)}
                        onClick={(e) =>
                          handleCrawlableLinkClick(e, () => {
                            onViewPost(post.id);
                          })
                        }
                        className="aspect-video bg-neutral-100 dark:bg-neutral-800 overflow-hidden relative block"
                        aria-label={decodeEntities(post.title)}
                      >
                        {post.image && (
                          <ThemeImage
                            {...getResponsiveImageAttributes(post, 'gridThreeMd')}
                            alt={decodeEntities(post.title)}
                            loading={index === 0 ? 'eager' : 'lazy'}
                            fetchPriority={index === 0 ? 'high' : 'auto'}
                            className="w-full h-full object-cover group-hover:scale-105 transition-transform duration-700"
                          />
                        )}
                        <div className="absolute inset-0 bg-black/10 group-hover:bg-transparent transition-colors"></div>
                      </a>
                      <div className="p-8 flex flex-col grow">
                        <div className="flex items-center justify-between mb-4">
                          <a
                            href={getPublicCategoryHref(post.category)}
                            className="text-xs font-bold uppercase tracking-wider text-primary-600 bg-primary-50 dark:bg-primary-900/20 px-3 py-1 rounded-full hover:bg-primary-100 dark:hover:bg-primary-900/40 cursor-pointer transition-colors"
                            onClick={(e) => {
                              e.stopPropagation();
                              handleCrawlableLinkClick(e, () => onCategoryClick?.(post.category));
                            }}
                          >
                            {post.category}
                          </a>
                          <span className="text-xs font-medium text-neutral-400">
                            {post.readTime || '5 min read'}
                          </span>
                        </div>
                        <h3 className="text-2xl font-bold text-neutral-900 dark:text-white mb-4 leading-tight line-clamp-2 group-hover:text-primary-600 transition-colors">
                          <a
                            href={getPermalink(post, settings)}
                            onClick={(e) =>
                              handleCrawlableLinkClick(e, () => {
                                onViewPost(post.id);
                              })
                            }
                            className="hover:text-primary-600"
                          >
                            {decodeEntities(post.title)}
                          </a>
                        </h3>
                        <p className="text-neutral-500 dark:text-neutral-400 text-base leading-relaxed mb-6 line-clamp-3 font-light">
                          {decodeEntities(post.excerpt)}
                        </p>
                        <div className="mt-auto pt-6 border-t border-neutral-50 dark:border-neutral-800 flex items-center gap-3">
                          <AuthorLink
                            author={post}
                            href={getPublicProfileHref(getContentAuthorUsername(post))}
                            onClick={(event) =>
                              handleCrawlableLinkClick(event, () =>
                                onViewProfile(getContentAuthorUsername(post))
                              )
                            }
                            aria-label={`View ${post.author}'s profile`}
                            className="shrink-0 hover:opacity-80 transition-opacity"
                          >
                            <UserAvatar
                              name={post.author}
                              email={
                                allUsers.find((u) => u.username === getContentAuthorUsername(post))
                                  ?.email
                              }
                              url={
                                post.author_data?.avatar ||
                                allUsers.find((u) => u.username === getContentAuthorUsername(post))
                                  ?.avatar
                              }
                              size="w-8 h-8"
                            />
                          </AuthorLink>
                          <div className="text-xs">
                            <AuthorLink
                              author={post}
                              href={getPublicProfileHref(getContentAuthorUsername(post))}
                              className="font-bold text-neutral-900 dark:text-white block hover:text-primary-600 transition-colors"
                              onClick={(event) =>
                                handleCrawlableLinkClick(event, () =>
                                  onViewProfile(getContentAuthorUsername(post))
                                )
                              }
                            >
                              {post.author}
                            </AuthorLink>
                            <span className="text-neutral-400">
                              {formatDate(
                                getPostPublishTimestamp(post),
                                settings.timeZone,
                                settings.dateFormat
                              )}
                            </span>
                          </div>
                        </div>
                      </div>
                    </article>
                    {!isInitialDiscoveryLoading &&
                      (index + 1) % (settings.ads.inFeedFrequency || 6) === 0 &&
                      settings.ads.adsEnabled &&
                      settings.ads.inFeedAd && (
                        <div className="col-span-1 md:col-span-2 lg:col-span-3 py-8 ad-slot-flex">
                          <AdBlock content={settings.ads.inFeedAd} slotId="infeed" />
                        </div>
                      )}
                  </React.Fragment>
                ))}
              </div>
            </ThemeSkeleton>
          ) : publicPosts.error ? (
            <p
              role="alert"
              className="py-12 text-center text-sm text-neutral-500 dark:text-neutral-400"
            >
              {publicPosts.error}
            </p>
          ) : (
            <div className="flex flex-col items-center justify-center py-20 bg-neutral-50 dark:bg-neutral-900/50 rounded-2xl border border-dashed border-neutral-300 dark:border-neutral-700 animate-fade-in text-center px-4">
              <div className="bg-white dark:bg-neutral-800 p-4 rounded-full shadow-xs mb-6">
                <FileQuestion size={48} className="text-neutral-300 dark:text-neutral-600" />
              </div>
              <h3 className="text-2xl font-bold text-neutral-800 dark:text-white mb-2">
                {activeSearchQuery
                  ? `No results found for "${activeSearchQuery}"`
                  : selectedCategory
                    ? 'No articles in this category yet.'
                    : 'No articles published yet.'}
              </h3>
              {(activeSearchQuery || selectedCategory) && (
                <div className="flex flex-wrap justify-center gap-3">
                  <button
                    onClick={onClearSearch}
                    className="px-6 py-3 bg-primary-600 text-white font-bold rounded-lg hover:bg-primary-700 transition-colors shadow-lg shadow-primary-500/30"
                  >
                    {activeSearchQuery ? 'Clear Search & Show All' : 'Show All Articles'}
                  </button>
                </div>
              )}
            </div>
          )}
          {/* Load More Button */}
          <LoadMoreButton
            loading={loadingMore}
            hasMore={hasMorePosts}
            onLoadMore={handleLoadMore}
            href={publicPosts.nextPageHref}
            label="Load More Articles"
          />
        </div>
      </div>
    </div>
  );
};

export default HomeView;
