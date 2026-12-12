import React, {
  useCallback,
  useEffect,
  useLayoutEffect,
  useMemo,
  useRef,
  useState,
  Suspense,
  lazy,
} from 'react';
import {
  BrowserRouter,
  Routes,
  Route,
  useNavigate,
  useLocation,
  useParams,
  Navigate,
  useSearchParams,
} from 'react-router';
import toast, { Toaster } from 'react-hot-toast';
import { Post, Page, User, type PostSaveOptions } from './types';
import { VonProviders } from './plugins/von-core/providers/VonProviders';
import {
  getBasePathPrefix,
  getPermalink,
  getPagePermalink,
  isExplicitPageIdRequest,
  isPublicContentPath,
} from './utils/siteUtils';
import { vonFetch } from './utils/api';
import { BASE_PATH, API } from './config/site.config';
import { getCachedPublicPost } from './hooks/usePublicPostsQuery';
import { usePublicSearchUrlState } from './hooks/usePublicSearchUrlState';
import { normalizeDiscoveryQueryValue } from './utils/seoQuery';
import { toAbsolutePublicMediaUrl } from './utils/socialMetadata';
import { isPostWriter } from './utils/contentCapabilities';
import { isSystemPluginActive } from './utils/pluginRuntime';

const SESSION_VISIBILITY_CHECK_COOLDOWN = 60 * 1000;
const INITIAL_DOCUMENT_URL =
  typeof window !== 'undefined' ? window.location.pathname + window.location.search : '';

const canUseInjectedPublicSettings = (): boolean => {
  if (typeof window === 'undefined' || window.__INITIAL_SETTINGS_READY__ !== true) {
    return false;
  }

  const normalizedBasePath = BASE_PATH === '/' ? '/' : `/${BASE_PATH.replace(/^\/+|\/+$/g, '')}/`;
  let relativePath = window.location.pathname;
  if (normalizedBasePath !== '/' && relativePath.startsWith(normalizedBasePath)) {
    relativePath = relativePath.slice(normalizedBasePath.length - 1);
  }
  relativePath = relativePath.replace(/^\/+|\/+$/g, '').toLowerCase();

  return !/^(admin|login|register|install)(\/|$)/.test(relativePath);
};

// Hooks
import {
  useAuth,
  useComments,
  useContent,
  createEmptyEditorItem,
  normalizePage,
  useSettings,
  useUsers,
  useSinglePage,
  useSinglePost,
  usePublicProfile,
} from './hooks';

// Import Features
import Login from './plugins/von-core/features/auth/Login';
import AuthModal from './components/AuthModal';
import PublicSite from './plugins/von-core/features/public/PublicSite';
import InstallWizard from './plugins/von-core/features/setup/InstallWizard';
import ProtectedRoute from './components/ProtectedRoute';

// Lazy Load Admin Features
const Dashboard = lazy(() => import('./plugins/von-core/features/dashboard/Dashboard'));
const SettingsManager = lazy(() => import('./plugins/von-core/features/settings/SettingsManager'));
const CalendarManager = lazy(() => import('./plugins/von-core/features/calendar/CalendarManager'));
const ActivityLog = lazy(() => import('./plugins/von-core/features/activity/ActivityLog'));
const DatabaseManager = lazy(() => import('./plugins/von-core/features/database/DatabaseManager'));
const UserManager = lazy(() => import('./plugins/von-core/features/users/UserManager'));
const ContentManager = lazy(() => import('./plugins/von-core/features/content/ContentManager'));
const ExtensionsManager = lazy(
  () => import('./plugins/von-core/features/extensions/ExtensionsManager')
);
const DiscussionManager = lazy(
  () => import('./plugins/von-core/features/discussion/DiscussionManager')
);
const ContactManager = lazy(() => import('./pages/admin/ContactManager'));
const NewsletterManager = lazy(
  () => import('./plugins/von-core/features/newsletter/NewsletterManager')
);
const WidgetsManager = lazy(() => import('./plugins/von-core/features/widgets/WidgetsManager'));
const PostEditor = lazy(() => import('./components/PostEditor'));
const AdminLayout = lazy(() => import('./components/layouts/AdminLayout'));
const MediaManager = lazy(() =>
  import('./plugins/von-core/features/media/MediaManager').then((module) => ({
    default: module.MediaManager,
  }))
);

// Lazy Load Security Dashboard (Preserved)
const SecurityDashboard = lazy(
  () => import('./plugins/von-core/features/security/SecurityDashboard')
);

import NotFoundPage from './components/NotFoundPage';
import MaintenancePage from './components/MaintenancePage';
import PrivateEntryLoader from './components/PrivateEntryLoader';
import AdminModal from './components/admin/AdminModal';
import AdminNotFoundPage from './components/admin/AdminNotFoundPage';

// Icons
import { X, Pencil, LayoutDashboard } from 'lucide-react';

import ScrollToTop from './components/ScrollToTop';

interface AdminContentRouteLoaderProps {
  user: User | null;
  loadPosts: (limit?: number) => Promise<boolean>;
  loadPages: (limit?: number) => Promise<boolean>;
  resetContentLoadCoverage: () => void;
}

const AdminContentRouteLoader: React.FC<AdminContentRouteLoaderProps> = ({
  user,
  loadPosts,
  loadPages,
  resetContentLoadCoverage,
}) => {
  const location = useLocation();
  const userKey = user ? `${String(user.id)}:${String(user.role || '').toLowerCase()}` : '';
  const previousUserKeyRef = useRef(userKey);

  useLayoutEffect(() => {
    if (previousUserKeyRef.current === userKey) return;
    previousUserKeyRef.current = userKey;
    resetContentLoadCoverage();
  }, [resetContentLoadCoverage, userKey]);

  useEffect(() => {
    if (!userKey) return;

    const routePath = (location.pathname.replace(/\/+$/, '') || '/').toLowerCase();
    const normalizedRole = String(user?.role || '').toLowerCase();
    const canAccessAdmin = ['admin', 'root', 'moderator', 'writer'].includes(normalizedRole);
    const canManageEditorialContent = ['admin', 'root', 'moderator'].includes(normalizedRole);
    if (!canAccessAdmin) return;

    let retryTimeout: number | null = null;
    let cancelled = false;

    const loadWithOneRetry = async (
      loader: (limit?: number) => Promise<boolean>,
      limit: number
    ) => {
      const loaded = await loader(limit);
      if (!loaded && !cancelled) {
        retryTimeout = window.setTimeout(() => {
          if (!cancelled) void loader(limit);
        }, 2000);
      }
    };

    if (routePath === '/admin' || routePath === '/admin/dashboard') {
      void loadWithOneRetry(loadPosts, 5);
    } else if (routePath === '/admin/posts') {
      void loadWithOneRetry(loadPosts, 200);
    } else if (routePath === '/admin/pages' && canManageEditorialContent) {
      void loadWithOneRetry(loadPages, 200);
    }

    return () => {
      cancelled = true;
      if (retryTimeout !== null) window.clearTimeout(retryTimeout);
    };
  }, [loadPages, loadPosts, location.pathname, user?.role, userKey]);

  return null;
};

// Public Site Wrapper to handle Params
type ContentActions = ReturnType<typeof useContent>;
type UpdateSettings = ReturnType<typeof useSettings>['handleUpdateSettings'];
type PublicSiteWrapperProps = Omit<
  React.ComponentProps<typeof PublicSite>,
  | 'pages'
  | 'currentView'
  | 'isPostRoutePending'
  | 'selectedPost'
  | 'selectedPage'
  | 'selectedProfile'
  | 'onPostClick'
  | 'onPageClick'
  | 'onViewProfile'
  | 'onBackToHome'
  | 'onNavigateAdmin'
> & {
  pages: Page[];
  handleEditContent?: ContentActions['handleEdit'];
  handleSaveContent: ContentActions['handleSaveContent'];
  handleUpdateSettings: UpdateSettings;
  loadPublicComments?: ReturnType<typeof useComments>['loadPublicComments'];
  loadMorePublicComments?: ReturnType<typeof useComments>['loadMorePublicComments'];
  hasMoreComments?: boolean;
  commentsLoading?: boolean;
  commentsError?: string | null;
};
const PublicSiteWrapper: React.FC<PublicSiteWrapperProps> = ({ posts, pages, ...props }) => {
  const { id, pageId, username, slug: routeSlug, category: routeCategory } = useParams();
  const location = useLocation();
  const isPageIdRoute = !!pageId && isExplicitPageIdRequest(location.pathname, location.search);
  const slug = pageId && !isPageIdRoute ? pageId : routeSlug;
  const category = pageId && !isPageIdRoute ? 'page' : routeCategory;
  const [searchParams, setSearchParams] = useSearchParams();
  const navigate = useNavigate();
  const [isQuickEditOpen, setIsQuickEditOpen] = useState(false);
  const [isQuickEditDirty, setIsQuickEditDirty] = useState(false);
  const [editedPostOverride, setEditedPostOverride] = useState<Post | null>(null);
  const [editedPageOverride, setEditedPageOverride] = useState<Page | null>(null);

  const categoryParam = normalizeDiscoveryQueryValue(searchParams.get('category'), 100) || null;
  const writePublicSearchParams = React.useCallback(
    (nextSearchParams: URLSearchParams, options: { replace: true; state?: unknown }) => {
      setSearchParams(nextSearchParams, options);
    },
    [setSearchParams]
  );
  const { query: publicSearchQuery, updateQuery: handlePublicSearchChange } =
    usePublicSearchUrlState({
      searchParams,
      navigationKey: location.key,
      navigationState: location.state,
      writeSearchParams: writePublicSearchParams,
    });

  let currentView: 'home' | 'single-post' | 'page' | 'profile' | 'category' = 'home';
  let selectedPost = null;
  let selectedPage: Page | null = null;
  let selectedProfile = null;
  let selectedCategory = null;
  let isNotFound = false;
  let isAmbiguousRoutePending = false;
  let postIdToFetch: string | null = null;
  let postSlugToFetch: string | null = null;
  let pageSlugToFetch: string | null = null;
  let pageIdToFetch: string | null = null;
  let isAmbiguousSlugRoute = false;
  const injectedState = window.__INITIAL_STATE__;
  const isInitialNotFound =
    injectedState?.status === 'not_found' &&
    `${getBasePathPrefix()}${location.pathname}${location.search}` === INITIAL_DOCUMENT_URL;
  const adminProfile = props.settings?.adminProfile;
  const isAdminProfileAlias =
    username && adminProfile && (username === 'Admin' || username === adminProfile.name);
  const injectedPage = useMemo(
    () =>
      injectedState?.status === 'loaded' &&
      injectedState?.contentType === 'page' &&
      injectedState.page
        ? normalizePage(injectedState.page)
        : null,
    [injectedState]
  );
  const hintedPageSlug =
    location.state?.publicContentType === 'page' &&
    typeof location.state?.publicContentSlug === 'string'
      ? location.state.publicContentSlug
      : null;

  if (isInitialNotFound && !isAdminProfileAlias) {
    isNotFound = true;
  } else if (isPageIdRoute) {
    currentView = 'page';
    pageIdToFetch = pageId || null;
    selectedPage =
      pages?.find((p: Page) => p.id === pageId) ||
      (injectedPage?.id === pageId ? injectedPage : null);
  } else if (id) {
    currentView = 'single-post';
    // Match PHP's legacy routes: only positive canonical integers are IDs.
    if (/^[1-9][0-9]*$/.test(id)) postIdToFetch = id;
    else postSlugToFetch = id;
  } else if (slug) {
    const postFromList = posts.find((p: Post) => p.slug === slug);
    if (postFromList) {
      currentView = 'single-post';
      postSlugToFetch = slug;
    } else if (category) {
      // If category is present in URL, assume it's a post permalink
      // and try to fetch it even if not in local list
      currentView = 'single-post';
      postSlugToFetch = slug;
    } else {
      selectedPage = pages?.find((p: Page) => p.slug === slug) || null;
      if (selectedPage) {
        currentView = 'page';
      } else if (injectedPage?.slug === slug) {
        selectedPage = injectedPage;
        currentView = 'page';
      } else if (hintedPageSlug === slug) {
        currentView = 'page';
        pageSlugToFetch = slug;
      } else {
        // Try both page and post lookups before deciding this slug is missing.
        currentView = 'single-post';
        isAmbiguousSlugRoute = true;
        postSlugToFetch = slug;
        pageSlugToFetch = slug;
      }
    }
  } else if (username) {
    currentView = 'profile';
    selectedProfile = username;
  } else if (categoryParam) {
    currentView = 'category';
    selectedCategory = categoryParam;
  }

  // Fetch full post content via hook (Slim Query fix)
  const { fullPost, isLoading: isLoadingPost } = useSinglePost(
    postIdToFetch,
    postSlugToFetch,
    currentView === 'single-post' || isAmbiguousSlugRoute
  );
  const { fullPage, isLoading: isLoadingPage } = useSinglePage(
    pageIdToFetch,
    pageSlugToFetch,
    Boolean((pageIdToFetch || pageSlugToFetch) && !selectedPage)
  );
  const { targetProfile: resolvedPublicProfile, isLoading: isLoadingProfile } = usePublicProfile(
    selectedProfile,
    props.allUsers || [],
    props.settings?.adminProfile
  );
  const fullPostMatchesCurrentRoute = Boolean(
    fullPost &&
    ((postIdToFetch && fullPost.id === postIdToFetch) ||
      (postSlugToFetch && fullPost.slug === postSlugToFetch))
  );
  const fullPageMatchesCurrentRoute = Boolean(
    fullPage &&
    ((pageIdToFetch && fullPage.id === pageIdToFetch) || (slug && fullPage.slug === slug))
  );

  useEffect(() => {
    if (!isPageIdRoute) return;
    const page = selectedPage || (fullPageMatchesCurrentRoute ? fullPage : null);
    if (!page) return;
    const canonical = getPagePermalink(page, true);
    if (location.pathname !== canonical.split('?')[0]) navigate(canonical, { replace: true });
  }, [
    isPageIdRoute,
    selectedPage,
    fullPageMatchesCurrentRoute,
    fullPage,
    location.pathname,
    navigate,
  ]);

  useEffect(() => {
    setIsQuickEditOpen(false);
    setEditedPostOverride(null);
    setEditedPageOverride(null);
  }, [id, pageId, slug, username, category, categoryParam]);

  useEffect(() => {
    if (!id || !fullPost || !props.settings || !fullPostMatchesCurrentRoute) return;

    const canonicalPostPath = getPermalink(fullPost, props.settings, false, true);
    if (canonicalPostPath && canonicalPostPath !== `/post/${encodeURIComponent(id)}`) {
      navigate(canonicalPostPath, { replace: true });
    }
  }, [fullPost, fullPostMatchesCurrentRoute, id, navigate, props.settings]);

  const publicCommentPost =
    currentView === 'single-post'
      ? editedPostOverride ||
        (fullPostMatchesCurrentRoute ? fullPost : null) ||
        (!isLoadingPost
          ? posts.find(
              (post: Post) =>
                (postIdToFetch && post.id === postIdToFetch) ||
                (postSlugToFetch && post.slug === postSlugToFetch)
            ) || null
          : null)
      : null;
  const publicCommentPostId = publicCommentPost?.id ? String(publicCommentPost.id) : '';
  const { loadPublicComments } = props;

  useEffect(() => {
    if (!publicCommentPostId || typeof loadPublicComments !== 'function') return;

    void loadPublicComments(publicCommentPostId);
  }, [loadPublicComments, publicCommentPostId]);

  if (isAmbiguousSlugRoute) {
    if (fullPageMatchesCurrentRoute) {
      currentView = 'page';
      selectedPage = fullPage;
    } else if (fullPostMatchesCurrentRoute) {
      currentView = 'single-post';
    } else if (isLoadingPage || isLoadingPost) {
      isAmbiguousRoutePending = true;
    } else {
      isNotFound = true;
    }
  }

  if (currentView === 'single-post') {
    const fallbackPost =
      posts.find(
        (p: Post) =>
          (postIdToFetch && p.id === postIdToFetch) ||
          (postSlugToFetch && p.slug === postSlugToFetch)
      ) || null;
    selectedPost =
      editedPostOverride ||
      (fullPostMatchesCurrentRoute ? fullPost : null) ||
      (!isLoadingPost ? fallbackPost : null);
    if (!selectedPost && !isLoadingPost) isNotFound = true;
  }

  if (currentView === 'page') {
    const fallbackPage =
      selectedPage ||
      pages?.find((p: Page) => (pageIdToFetch ? p.id === pageIdToFetch : p.slug === slug)) ||
      null;
    selectedPage =
      editedPageOverride || (fullPageMatchesCurrentRoute ? fullPage : null) || fallbackPage;
    if (!selectedPage && !isLoadingPage) isNotFound = true;
  }

  const isProfileView = currentView === 'profile' && Boolean(selectedProfile);
  const isRoutePending =
    isAmbiguousRoutePending ||
    (isProfileView && isLoadingProfile) ||
    (currentView === 'single-post' && !selectedPost && isLoadingPost) ||
    (currentView === 'page' && !selectedPage && isLoadingPage);
  // A root slug can be a page or a post. Only preserve the post shell for an identified post.
  const isPostRoutePending =
    isRoutePending &&
    currentView === 'single-post' &&
    (!isAmbiguousRoutePending || location.state?.publicContentType === 'post');

  if (!isRoutePending && (isNotFound || (isProfileView && !resolvedPublicProfile))) {
    return <NotFoundPage isDarkMode={props.isDarkMode} />;
  }

  const currentUserRole = String(props.user?.role || '').toLowerCase();
  const normalizedFrontendRole = currentUserRole === 'root' ? 'admin' : currentUserRole;
  const isFrontendAdmin = normalizedFrontendRole === 'admin';
  const canFrontendEditCurrentView =
    currentView === 'page'
      ? isFrontendAdmin || normalizedFrontendRole === 'moderator'
      : isFrontendAdmin ||
        normalizedFrontendRole === 'moderator' ||
        (isPostWriter(props.user?.role) && selectedPost?.status === 'draft');
  const canFrontendEdit =
    !isRoutePending &&
    !!props.user &&
    ((currentView === 'single-post' && !!selectedPost?.id) ||
      (currentView === 'page' && !!selectedPage?.id)) &&
    canFrontendEditCurrentView;

  const quickEditItem = currentView === 'page' ? selectedPage : selectedPost;
  const quickEditIsPage = currentView === 'page';

  const closeQuickEditor = () => {
    setIsQuickEditOpen(false);
    setIsQuickEditDirty(false);
  };

  const requestQuickEditorClose = () => {
    if (
      isQuickEditDirty &&
      !window.confirm('Discard the unsaved changes in Quick Editor? This cannot be undone.')
    ) {
      return;
    }
    closeQuickEditor();
  };

  const openDashboardEditor = () => {
    if (!props.handleEditContent || !props.user) return;

    if (currentView === 'page' && selectedPage?.id) {
      props.handleEditContent(selectedPage.id, true, navigate, props.user);
      return;
    }

    if (currentView === 'single-post' && selectedPost?.id) {
      props.handleEditContent(selectedPost.id, false, navigate, props.user);
    }
  };

  const openDashboardEditorFromQuickEdit = () => {
    if (
      isQuickEditDirty &&
      !window.confirm('Open Dashboard Editor and discard the unsaved Quick Editor changes?')
    ) {
      return;
    }
    closeQuickEditor();
    openDashboardEditor();
  };

  const handleQuickEditSave = async (
    item: Post | Page,
    addToMenu: boolean,
    isAutoSave?: boolean,
    saveOptions?: PostSaveOptions
  ) => {
    const saved = await props.handleSaveContent(
      item,
      addToMenu,
      navigate,
      props.settings,
      props.handleUpdateSettings,
      true,
      quickEditIsPage,
      saveOptions
    );
    setIsQuickEditDirty(false);

    if (quickEditIsPage) {
      const savedPage = {
        ...(item as Page),
        ...(saved || {}),
        id: String(saved?.id || item.id || ''),
        slug: saved?.slug || item.slug,
      } as Page;

      setEditedPageOverride(savedPage);

      if (!isAutoSave) {
        setIsQuickEditOpen(false);
        navigate(getPagePermalink(savedPage, true), { replace: true });
      }
    } else {
      const savedPost = {
        ...(item as Post),
        ...(saved || {}),
        id: String(saved?.id || item.id || ''),
        slug: saved?.slug || item.slug,
        image: saved?.image || (item as Post).image || '',
      } as Post;

      setEditedPostOverride(savedPost);

      if (!isAutoSave) {
        setIsQuickEditOpen(false);
        navigate(getPermalink(savedPost, props.settings, false, true), { replace: true });
      }
    }

    return saved;
  };

  const isCurrentHomePath = () =>
    window.location.pathname === '/' || window.location.pathname === BASE_PATH;

  const handleCategoryNavigation = (cat: string) => {
    window.scrollTo({ top: 0, left: 0 });
    if (isCurrentHomePath()) {
      setSearchParams(cat ? { category: cat } : {}, { state: location.state });
      return;
    }

    navigate(cat ? `/?category=${encodeURIComponent(cat)}` : '/', {
      state: cat
        ? {
            publicDiscoveryResetKey: `category-from-${location.key}`,
          }
        : null,
    });
  };

  const handleBackToHome = () => {
    window.scrollTo(0, 0);
    if (isCurrentHomePath()) {
      setSearchParams({});
      return;
    }

    navigate('/');
  };

  return (
    <>
      <PublicSite
        routeEffectsKey={
          currentView === 'category' && location.state?.publicDiscoveryResetKey
            ? location.state.publicDiscoveryResetKey
            : 'public-site'
        }
        {...props}
        isRoutePending={isRoutePending}
        isPostRoutePending={isPostRoutePending}
        posts={posts}
        pages={pages}
        currentView={currentView}
        selectedPost={selectedPost}
        selectedPage={selectedPage}
        selectedProfile={selectedProfile}
        resolvedProfile={resolvedPublicProfile}
        selectedCategory={selectedCategory}
        publicSearchQuery={publicSearchQuery}
        onPublicSearchChange={handlePublicSearchChange}
        onPostClick={(pid) => {
          const targetPost = posts.find((x: Post) => x.id === pid) || getCachedPublicPost(pid);
          if (targetPost && props.settings) {
            // Internal navigation: pass noBase=true because navigate() prepends basename
            navigate(getPermalink(targetPost, props.settings, false, true), {
              state: { publicContentType: 'post' },
            });
            return;
          }

          navigate(`/post/${encodeURIComponent(pid)}`);
        }}
        onPageClick={(pageRef: string) => {
          const resolveAndNavigatePage = async () => {
            const normalizedRef = String(pageRef || '').replace(/^\/+|\/+$/g, '');
            let targetPage =
              pages.find(
                (page: Page) => page.slug === normalizedRef || page.id === normalizedRef
              ) || null;

            if (!targetPage) {
              try {
                const queryKey = /^\d+$/.test(normalizedRef) ? 'id' : 'slug';
                const res = await vonFetch(
                  `${API.getPages}?${queryKey}=${encodeURIComponent(normalizedRef)}&limit=1`
                );
                const data = await res.json();
                const rawPage = Array.isArray(data) ? data[0] : data?.pages?.[0];

                if (res.ok && rawPage?.slug) {
                  targetPage = {
                    id: String(rawPage.id || normalizedRef),
                    slug: rawPage.slug,
                  } as Page;
                }
              } catch {
                // Fall through to the user-facing error below.
              }
            }

            if (targetPage?.slug) {
              navigate(getPagePermalink(targetPage, true), {
                state: {
                  publicContentType: 'page',
                  publicContentSlug: targetPage.slug,
                },
              });
              return;
            }

            toast.error('Unable to resolve this page link.');
          };

          void resolveAndNavigatePage();
        }}
        onViewProfile={(u) => navigate(`/profile/${u}`)}
        onCategoryClick={handleCategoryNavigation}
        onBackToHome={handleBackToHome}
        onNavigateAdmin={() => navigate('/admin/dashboard')}
        onUpdateUser={props.onUpdateUser}
      />

      {canFrontendEdit && quickEditItem && (
        <div className="fixed bottom-5 right-5 z-40 flex flex-col gap-2">
          <button
            type="button"
            onClick={() => {
              setIsQuickEditDirty(false);
              setIsQuickEditOpen(true);
            }}
            className="inline-flex items-center gap-2 rounded-full bg-blue-600 px-4 py-3 text-sm font-bold text-white shadow-xl shadow-blue-500/30 transition-colors hover:bg-blue-700"
          >
            <Pencil size={16} />
            Quick Edit
          </button>
          <button
            type="button"
            onClick={openDashboardEditor}
            className="inline-flex items-center gap-2 rounded-full border border-slate-200 bg-white px-4 py-3 text-sm font-bold text-slate-700 shadow-lg transition-colors hover:bg-slate-50 dark:border-slate-700 dark:bg-slate-900 dark:text-slate-100 dark:hover:bg-slate-800"
          >
            <LayoutDashboard size={16} />
            Dashboard Editor
          </button>
        </div>
      )}

      {quickEditItem && (
        <AdminModal
          isOpen={isQuickEditOpen}
          onClose={requestQuickEditorClose}
          ariaLabelledBy="quick-editor-title"
          closeOnBackdrop={false}
          className="flex h-[95vh] w-full max-w-7xl flex-col overflow-hidden rounded-3xl border border-slate-200 bg-slate-50 shadow-2xl dark:border-admin-border dark:bg-admin-canvas"
        >
          <div className="flex items-center justify-between border-b border-slate-200 bg-white/95 px-5 py-4 backdrop-blur-sm dark:border-admin-border dark:bg-admin-panel/95">
            <div>
              <h3
                id="quick-editor-title"
                className="text-lg font-bold text-slate-900 dark:text-white"
              >
                Quick Edit {quickEditIsPage ? 'Page' : 'Post'}
              </h3>
              <p className="text-sm text-slate-500 dark:text-slate-400">
                Save quick fixes without leaving the current page.
              </p>
            </div>
            <div className="flex items-center gap-2">
              <button
                type="button"
                onClick={openDashboardEditorFromQuickEdit}
                className="hidden rounded-lg border border-slate-200 px-3 py-2 text-sm font-medium text-slate-700 transition-colors hover:bg-slate-50 dark:border-admin-border dark:text-slate-200 dark:hover:bg-admin-hover sm:inline-flex sm:items-center sm:gap-2"
              >
                <LayoutDashboard size={16} />
                Open Dashboard Editor
              </button>
              <button
                type="button"
                onClick={requestQuickEditorClose}
                className="rounded-full p-2 text-slate-500 transition-colors hover:bg-slate-100 dark:hover:bg-admin-hover"
                aria-label="Close quick editor"
              >
                <X size={18} />
              </button>
            </div>
          </div>

          <div className="flex-1 overflow-y-auto p-4 md:p-6">
            <Suspense fallback={<PrivateEntryLoader label="Loading editor" fullScreen={false} />}>
              <PostEditor
                initialItem={quickEditItem}
                isPage={quickEditIsPage}
                navigation={props.settings.navigation}
                posts={posts}
                settings={props.settings}
                userRole={props.user?.role}
                onSave={handleQuickEditSave}
                onBack={requestQuickEditorClose}
                onDirtyChange={setIsQuickEditDirty}
              />
            </Suspense>
          </div>
        </AdminModal>
      )}
    </>
  );
};

import ErrorBoundary from './components/ErrorBoundary';
import RouteProgressBar from './components/RouteProgressBar';

const PublicContentRoutes: React.FC<PublicSiteWrapperProps & { paths: string[] }> = ({
  paths,
  ...props
}) => {
  const location = useLocation();
  useLayoutEffect(() => {
    const discardInitialNotFound = (url: string) => {
      if (url !== INITIAL_DOCUMENT_URL && window.__INITIAL_STATE__?.status === 'not_found') {
        // A new visit to the original URL should resolve current data, including Back/Forward.
        delete window.__INITIAL_STATE__;
      }
    };

    discardInitialNotFound(`${getBasePathPrefix()}${location.pathname}${location.search}`);
    return () => discardInitialNotFound(window.location.pathname + window.location.search);
  }, [location.pathname, location.search]);

  if (!isPublicContentPath(location.pathname)) {
    return <NotFoundPage isDarkMode={props.isDarkMode} />;
  }
  return (
    <Routes>
      {paths.map((path) => (
        <Route key={path} path={path} element={<PublicSiteWrapper {...props} />} />
      ))}
      <Route path="*" element={<NotFoundPage isDarkMode={props.isDarkMode} />} />
    </Routes>
  );
};

const App: React.FC = () => {
  const routerBasename = import.meta.env['PROD'] && BASE_PATH !== '/' ? BASE_PATH : undefined;

  // Use custom hooks - Refactored from Inline Logic
  const { user, isAuthLoading, handleLogin, handleLogout, handleUpdateUser } = useAuth();
  const {
    settings,
    loadSettings,
    handleUpdateSettings,
    handleRotateAiEncryptionKey,
    onToggleNav,
    isSettingsLoading,
    settingsLoadFailed,
  } = useSettings();
  const requiresAdminSettings = ['admin', 'root'].includes(String(user?.role || '').toLowerCase());
  const {
    posts,
    setPosts,
    pages,
    setPages,
    editingItem,
    isEditingPage,
    loadPosts,
    loadPages,
    resetContentLoadCoverage,
    invalidateContentLoadCoverage,
    contentRefreshKeys,
    handleEdit,
    handleSaveContent,
  } = useContent();
  const {
    comments,
    handleAddComment,
    handleReplyComment,
    handleLikeComment,
    handleUpdateCommentStatus,
    handleDeleteComment,
    loadPublicComments,
    loadMorePublicComments,
    publicCommentPagination,
  } = useComments();
  const { users, loadUsers, handleAddUser, handleDeleteUser, handleUpdateUserInList } = useUsers(
    user,
    handleUpdateUser
  );
  const isPrimaryAdmin =
    String(user?.role || '').toLowerCase() === 'root' || String(user?.id || '') === '1';

  // UI State
  const [isDarkMode, setIsDarkMode] = useState(() => {
    if (typeof window !== 'undefined') {
      return localStorage.getItem('von_dark_mode') === 'true';
    }
    return false;
  });

  // Persist Dark Mode
  useEffect(() => {
    localStorage.setItem('von_dark_mode', isDarkMode.toString());
    if (isDarkMode) {
      document.documentElement.classList.add('dark');
    } else {
      document.documentElement.classList.remove('dark');
    }
  }, [isDarkMode]);
  const [showAuthModal, setShowAuthModal] = useState(false);
  const closeAuthModal = useCallback(() => setShowAuthModal(false), []);
  const [isInitialLoading, setIsInitialLoading] = useState(() => !canUseInjectedPublicSettings());
  const lastSessionVisibilityCheckRef = useRef(0);
  const sessionVisibilityCheckInFlightRef = useRef(false);

  // Update Favicon (only if changed to prevent redundant requests)
  useEffect(() => {
    const basePrefix =
      BASE_PATH === '/' || !BASE_PATH ? '' : `/${BASE_PATH.replace(/^\/+|\/+$/g, '')}`;
    const faviconBase =
      settings.domainUrl?.trim().replace(/\/+$/, '') || `${window.location.origin}${basePrefix}`;
    const faviconUrl = toAbsolutePublicMediaUrl(settings.faviconUrl, faviconBase);
    if (faviconUrl) {
      const link = document.querySelector("link[rel~='icon']") as HTMLLinkElement;
      if (link) {
        // Robust comparison: check base URL without query parameters (?v=...)
        const currentBase = link.href.split('?')[0];
        const newBase = faviconUrl.split('?')[0];

        if (currentBase !== newBase) {
          link.href = faviconUrl;
        }
      } else {
        const newLink = document.createElement('link');
        newLink.rel = 'icon';
        newLink.href = faviconUrl;
        document.head.appendChild(newLink);
      }
    }
  }, [settings.domainUrl, settings.faviconUrl]);

  // Global Session Expiry Listener
  useEffect(() => {
    const handleSessionExpiry = () => {
      if (!showAuthModal) {
        setShowAuthModal(true);
        toast('Session paused due to inactivity. Please sign in to resume.', {
          icon: '\uD83D\uDD12',
          duration: 5000,
        });
      }
    };

    window.addEventListener('von:session-expired', handleSessionExpiry);
    return () => window.removeEventListener('von:session-expired', handleSessionExpiry);
  }, [showAuthModal]);

  // Public PHP routes already carry a complete safe settings snapshot, so they can render
  // immediately while this request refreshes state in the background. Private/dev shells still
  // wait for the API because they may need installation and protected settings decisions.
  useEffect(() => {
    const initData = async () => {
      const canRenderImmediately = canUseInjectedPublicSettings();
      if (canRenderImmediately) {
        void loadSettings();
        return;
      }

      try {
        await loadSettings();
      } catch (e) {
        console.error('Initial data load failed', e);
      } finally {
        setIsInitialLoading(false);
      }
    };

    initData();
  }, [loadSettings]);

  // Smart Session Check (Visibility API) - Option Auto-Kick + Message
  useEffect(() => {
    const handleVisibilityChange = async () => {
      // Only check when user COMES BACK to the tab (Visible) AND is theoretically logged in
      if (!document.hidden && user) {
        const now = Date.now();
        if (
          sessionVisibilityCheckInFlightRef.current ||
          now - lastSessionVisibilityCheckRef.current < SESSION_VISIBILITY_CHECK_COOLDOWN
        ) {
          return;
        }

        sessionVisibilityCheckInFlightRef.current = true;
        lastSessionVisibilityCheckRef.current = now;
        try {
          // 1. Lightweight Ping
          const res = await vonFetch(API.checkAuth);
          const data = await res.json();

          if (data?.authenticated && data.csrf_token) {
            const { setCsrfToken } = await import('./utils/security');
            setCsrfToken(data.csrf_token);
          }

          // 2. If Session Invalid -> KICK TO HOME
          if (data && data.authenticated === false) {
            // FIX: If already on login page, do nothing (prevent loop)
            if (window.location.pathname.includes('/login')) return;
            // Just redirect to Home, no scary messages
            window.location.href = BASE_PATH;
          }
        } catch {
          // Ignore network errors (offline, etc)
        } finally {
          sessionVisibilityCheckInFlightRef.current = false;
        }
      }
    };

    document.addEventListener('visibilitychange', handleVisibilityChange);
    return () => {
      document.removeEventListener('visibilitychange', handleVisibilityChange);
    };
  }, [user]);

  // Re-fetch protected data when user logs in
  useEffect(() => {
    if (user) {
      // Only the primary admin needs the full user list (dashboard admin stats and UserManager).
      if (isPrimaryAdmin) {
        loadUsers();
      }
      // A guest settings request may have started before session restoration or interactive login.
      loadSettings(true, requiresAdminSettings);
    }
  }, [user, isPrimaryAdmin, loadUsers, loadSettings, requiresAdminSettings]);

  // Notification helper
  const notify = (msg: string, type: 'success' | 'error' | 'info' = 'info') => {
    if (type === 'success') {
      toast.success(msg);
    } else if (type === 'error') {
      toast.error(msg);
    } else {
      toast(msg);
    }
  };

  // Shared props for PublicSiteWrapper
  const publicSiteProps = {
    settings,
    posts,
    pages,
    user,
    isAuthLoading,
    comments,
    loadPublicComments,
    loadMorePublicComments,
    hasMoreComments: publicCommentPagination.hasMore,
    commentsLoading: publicCommentPagination.loading,
    commentsError: publicCommentPagination.error,
    allUsers: users,
    onLogin: () => setShowAuthModal(true),
    onLogout: handleLogout,
    onAddComment: (postId: string, content: string) =>
      handleAddComment(postId, content, user, () => setShowAuthModal(true)),
    onLikeComment: handleLikeComment,
    onReplyComment: (commentId: string, content: string) =>
      handleReplyComment(commentId, content, user, () => setShowAuthModal(true)),
    isDarkMode,
    toggleDarkMode: () => setIsDarkMode(!isDarkMode),
    onUpdateUser: handleUpdateUser,
    handleEditContent: handleEdit,
    handleSaveContent,
    handleUpdateSettings,
  };

  // Public routes configuration
  const publicRoutes = [
    '/',
    '/post/:id',
    '/page/:pageId',
    '/profile/:username',
    '/:year/:month/:day/:slug',
    '/:year/:month/:slug',
    '/:category/:slug',
    '/:slug',
  ];

  if (isInitialLoading || (settings.maintenanceMode && isAuthLoading)) {
    return <PrivateEntryLoader />;
  }

  return (
    <ErrorBoundary>
      <BrowserRouter basename={routerBasename}>
        <RouteProgressBar />
        <ScrollToTop />
        <AdminContentRouteLoader
          user={user}
          loadPosts={loadPosts}
          loadPages={loadPages}
          resetContentLoadCoverage={resetContentLoadCoverage}
        />
        <Toaster
          position="top-right"
          toastOptions={{
            duration: 3000,
            style: {
              background: '#333',
              color: '#fff',
              maxWidth: 'min(350px, calc(100vw - 2rem))',
              overflowWrap: 'anywhere',
            },
            success: { duration: 3000, iconTheme: { primary: '#10b981', secondary: '#fff' } },
            error: { duration: 4000, iconTheme: { primary: '#ef4444', secondary: '#fff' } },
          }}
        />
        <VonProviders settings={settings}>
          {/* Maintenance Mode Check */}
          {settings.maintenanceMode &&
          (!user || !['admin', 'root'].includes(user.role?.toLowerCase() || '')) &&
          !window.location.pathname.includes('/login') &&
          !window.location.pathname.includes('/install') &&
          !window.location.pathname.includes('/admin') ? (
            <MaintenancePage
              siteName={settings.siteName}
              onAdminLogin={() => (window.location.href = BASE_PATH + 'login')}
            />
          ) : (
            <Routes>
              {/* Auth Routes */}
              <Route
                path="/login"
                element={
                  user ? (
                    <Navigate to="/" replace />
                  ) : (
                    <Login
                      settings={settings}
                      onLogin={(u) => {
                        handleLogin(u);
                        setShowAuthModal(false);
                        window.location.href = BASE_PATH;
                      }}
                    />
                  )
                }
              />
              <Route path="/install" element={<InstallWizard />} />

              {/* Admin Routes - Protected */}
              <Route
                path="/admin/*"
                element={
                  <Suspense fallback={<PrivateEntryLoader label="Loading admin" />}>
                    <ProtectedRoute
                      user={user}
                      isAuthLoading={isAuthLoading}
                      allowedRoles={['Admin', 'Moderator', 'Writer']}
                      areSettingsReady={
                        !requiresAdminSettings || settings._settingsScope === 'admin'
                      }
                      settingsLoadFailed={settingsLoadFailed && !isSettingsLoading}
                      onRetrySettings={() => {
                        void loadSettings(true, requiresAdminSettings);
                      }}
                    >
                      <AdminLayout
                        settings={settings}
                        onLogout={handleLogout}
                        isDarkMode={isDarkMode}
                        toggleDarkMode={() => setIsDarkMode(!isDarkMode)}
                        user={user}
                      >
                        <Routes>
                          <Route index element={<Navigate to="dashboard" replace />} />
                          <Route
                            path="dashboard"
                            element={
                              <Dashboard
                                posts={posts}
                                users={users}
                                comments={comments}
                                pages={pages}
                                currentUser={user}
                                serverInfo={settings._serverInfo}
                                timeZone={settings.timeZone}
                                analyticsMode={settings.analytics?.measurementMode}
                                analyticsEnabled={isSystemPluginActive(settings, 'vp_analytics')}
                                canManageAnalytics={settings._canManageSecrets === true}
                              />
                            }
                          />
                          {/* Security Dashboard Route - PRESERVED */}
                          <Route
                            path="activity"
                            element={
                              <ProtectedRoute user={user} allowedRoles={['Admin']}>
                                {isPrimaryAdmin ? (
                                  <ActivityLog key={user?.id} timeZone={settings.timeZone} />
                                ) : (
                                  <Navigate to="/admin/dashboard" replace />
                                )}
                              </ProtectedRoute>
                            }
                          />
                          <Route
                            path="security"
                            element={
                              <ProtectedRoute user={user} allowedRoles={['Admin']}>
                                <SecurityDashboard isPrimaryAdmin={isPrimaryAdmin} />
                              </ProtectedRoute>
                            }
                          />
                          <Route
                            path="posts"
                            element={
                              <ContentManagerWrapper
                                type="post"
                                refreshKey={contentRefreshKeys.post}
                                posts={posts}
                                setPosts={setPosts}
                                settings={settings}
                                handleEdit={handleEdit}
                                invalidateContentLoadCoverage={invalidateContentLoadCoverage}
                                user={user}
                              />
                            }
                          />
                          <Route
                            path="pages"
                            element={
                              <ProtectedRoute user={user} allowedRoles={['Admin', 'Moderator']}>
                                <ContentManagerWrapper
                                  type="page"
                                  refreshKey={contentRefreshKeys.page}
                                  pages={pages}
                                  setPages={setPages}
                                  settings={settings}
                                  navigation={settings.navigation}
                                  onToggleNav={(pageId: string) => onToggleNav(pageId, pages)}
                                  handleEdit={handleEdit}
                                  invalidateContentLoadCoverage={invalidateContentLoadCoverage}
                                  user={user}
                                />
                              </ProtectedRoute>
                            }
                          />
                          <Route
                            path="calendar"
                            element={
                              <ProtectedRoute user={user} allowedRoles={['Admin', 'Moderator']}>
                                <CalendarManager settings={settings} />
                              </ProtectedRoute>
                            }
                          />
                          <Route
                            path="editor"
                            element={
                              <PostEditorWrapper
                                key={`post-editor-${String(user?.id || '')}:${String(user?.role || '').toLowerCase()}`}
                                editingItem={editingItem}
                                isPage={isEditingPage}
                                navigation={settings.navigation}
                                posts={posts}
                                pages={pages}
                                handleSaveContent={handleSaveContent}
                                settings={settings}
                                handleUpdateSettings={handleUpdateSettings}
                                user={user}
                              />
                            }
                          />
                          <Route
                            path="gallery"
                            element={
                              isPrimaryAdmin ? (
                                <MediaManager settings={settings} />
                              ) : (
                                <Navigate to="/admin" replace />
                              )
                            }
                          />
                          <Route
                            path="contact"
                            element={
                              <ProtectedRoute user={user} allowedRoles={['Admin']}>
                                <ContactManager />
                              </ProtectedRoute>
                            }
                          />
                          <Route
                            path="newsletter"
                            element={
                              <ProtectedRoute user={user} allowedRoles={['Admin']}>
                                <NewsletterManager
                                  settings={settings}
                                  onUpdateSettings={handleUpdateSettings}
                                />
                              </ProtectedRoute>
                            }
                          />
                          <Route
                            path="discussion"
                            element={
                              <ProtectedRoute user={user} allowedRoles={['Admin', 'Moderator']}>
                                <DiscussionManager
                                  comments={comments}
                                  posts={posts}
                                  settings={settings}
                                  onUpdateCommentStatus={handleUpdateCommentStatus}
                                  onDeleteComment={handleDeleteComment}
                                />
                              </ProtectedRoute>
                            }
                          />
                          <Route
                            path="users"
                            element={
                              <ProtectedRoute
                                user={user}
                                allowedRoles={['Admin', 'Moderator', 'Writer']}
                              >
                                <UserManager
                                  users={users}
                                  onAddUser={handleAddUser}
                                  onDeleteUser={handleDeleteUser}
                                  onUpdateUser={handleUpdateUserInList}
                                  currentUser={user}
                                  onUpdateOwnAccount={handleUpdateUser}
                                />
                              </ProtectedRoute>
                            }
                          />
                          <Route
                            path="widgets"
                            element={
                              <ProtectedRoute user={user} allowedRoles={['Admin']}>
                                {isPrimaryAdmin ? (
                                  <WidgetsManager
                                    settings={settings}
                                    onUpdateSettings={handleUpdateSettings}
                                  />
                                ) : (
                                  <Navigate to="/admin" replace />
                                )}
                              </ProtectedRoute>
                            }
                          />
                          <Route
                            path="extensions"
                            element={
                              <ProtectedRoute user={user} allowedRoles={['Admin']}>
                                <ExtensionsManager
                                  settings={settings}
                                  onUpdateSettings={handleUpdateSettings}
                                />
                              </ProtectedRoute>
                            }
                          />
                          <Route
                            path="settings"
                            element={
                              <ProtectedRoute user={user} allowedRoles={['Admin']}>
                                <SettingsManager
                                  settings={settings}
                                  onUpdate={handleUpdateSettings}
                                  onRotateEncryptionKey={handleRotateAiEncryptionKey}
                                  notify={notify}
                                />
                              </ProtectedRoute>
                            }
                          />
                          <Route
                            path="database"
                            element={
                              <ProtectedRoute user={user} allowedRoles={['Admin']}>
                                {isPrimaryAdmin ? (
                                  <DatabaseManager />
                                ) : (
                                  <Navigate to="/admin" replace />
                                )}
                              </ProtectedRoute>
                            }
                          />
                          <Route path="*" element={<AdminNotFoundPage />} />
                        </Routes>
                      </AdminLayout>
                    </ProtectedRoute>
                  </Suspense>
                }
              />

              {/* Public permalinks cannot outrank the protected system routes above. */}
              <Route
                path="*"
                element={<PublicContentRoutes {...publicSiteProps} paths={publicRoutes} />}
              />
            </Routes>
          )}
          {/* Auth Modal */}
          {showAuthModal && (
            <AuthModal settings={settings} onLogin={handleLogin} onClose={closeAuthModal} />
          )}{' '}
        </VonProviders>
      </BrowserRouter>
    </ErrorBoundary>
  );
};

// Helper Wrappers to use Hooks
interface ContentManagerWrapperProps {
  type: 'post' | 'page';
  refreshKey: number;
  posts?: Post[];
  pages?: Page[];
  setPosts?: ContentActions['setPosts'];
  setPages?: ContentActions['setPages'];
  settings: import('./types').SiteSettings;
  handleEdit: ContentActions['handleEdit'];
  navigation?: import('./types').NavItem[];
  onToggleNav?: (id: string) => void;
  user: User | null;
  invalidateContentLoadCoverage: ContentActions['invalidateContentLoadCoverage'];
}
const ContentManagerWrapper: React.FC<ContentManagerWrapperProps> = ({
  type,
  refreshKey,
  posts,
  pages,
  setPosts,
  setPages,
  settings,
  handleEdit,
  navigation,
  onToggleNav,
  user,
  invalidateContentLoadCoverage,
}) => {
  const navigate = useNavigate();

  return (
    <ContentManager
      key={type}
      type={type}
      posts={posts}
      pages={pages}
      settings={settings}
      navigation={navigation}
      onToggleNav={onToggleNav}
      refreshKey={refreshKey}
      userRole={user?.role}
      onEdit={(id, isPage) => handleEdit(id, isPage, navigate, user)}
      onDelete={async (id, isPage) => {
        try {
          const endpoint = isPage ? API.deletePage : API.deletePost;
          const res = await vonFetch(endpoint, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ id }),
          });
          const data = await res.json();

          if (res.ok && data.success === true) {
            invalidateContentLoadCoverage(isPage ? 'page' : 'post');
            if (isPage) {
              setPages!((prev) => prev.filter((p) => p.id !== id));
            } else {
              setPosts!((prev) => prev.filter((p) => p.id !== id));
              window.dispatchEvent(new Event('voncms:public-categories-invalidated'));
              window.dispatchEvent(new Event('voncms:pending-review-invalidated'));
            }
            return true;
          } else {
            toast.error('Failed to delete: ' + (data.message || data.error));
            return false;
          }
        } catch (e) {
          console.error('Delete error:', e);
          toast.error('Failed to delete. Check console for details.');
          return false;
        }
      }}
    />
  );
};

interface PostEditorWrapperProps {
  editingItem: Post | Page | null;
  isPage: boolean;
  navigation: import('./types').NavItem[];
  posts?: Post[];
  pages?: Page[];
  handleSaveContent: ContentActions['handleSaveContent'];
  settings: import('./types').SiteSettings;
  handleUpdateSettings: UpdateSettings;
  user: User | null;
}
const PostEditorWrapper: React.FC<PostEditorWrapperProps> = ({
  editingItem,
  isPage,
  navigation,
  posts = [],
  pages = [],
  handleSaveContent,
  settings,
  handleUpdateSettings,
  user,
}) => {
  const navigate = useNavigate();
  const [searchParams] = useSearchParams();

  // Read from URL query param - this persists across hard refresh
  const editorType = searchParams.get('type');
  const editorItemId = searchParams.get('id') || '';
  const editorLocation = useLocation();
  // The sidebar counter can restart after reload; the committed route key cannot collide with it.
  const createDraftKey =
    !editorItemId && editorLocation.state?.createDraftKey != null ? editorLocation.key : null;
  const hasEditorType = editorType === 'post' || editorType === 'page';
  const effectiveIsPage = hasEditorType ? editorType === 'page' : isPage;
  const [recoveredEditorItem, setRecoveredEditorItem] = useState<Post | Page | null>(null);
  const [recoveredEditorItemIsComplete, setRecoveredEditorItemIsComplete] = useState(false);
  const [isRecoveringEditorItem, setIsRecoveringEditorItem] = useState(false);
  const [hasTriedEditorRecovery, setHasTriedEditorRecovery] = useState(false);
  const recoveredEditorIdentityRef = useRef('');
  const draftUsername = user?.username;
  const draftAvatar = user?.avatar;
  const newEditorSeed = useMemo(
    () => ({
      key: createDraftKey,
      item:
        hasEditorType && !editorItemId
          ? createEmptyEditorItem(
              effectiveIsPage,
              draftUsername === undefined ? null : { username: draftUsername, avatar: draftAvatar }
            )
          : null,
    }),
    [editorItemId, effectiveIsPage, hasEditorType, createDraftKey, draftAvatar, draftUsername]
  );
  const newEditorItem = newEditorSeed.item;
  // URL identity owns the editor; a Create link must never reuse the previous article.
  const routedEditingItem =
    !hasEditorType ||
    (editorItemId && effectiveIsPage === isPage && String(editingItem?.id || '') === editorItemId)
      ? editingItem
      : null;
  const recoveryIdentity = `${effectiveIsPage ? 'page' : 'post'}:${editorItemId}`;
  const matchingRecoveredItem =
    recoveredEditorIdentityRef.current === recoveryIdentity ? recoveredEditorItem : null;
  const effectiveEditingItem = routedEditingItem || newEditorItem || matchingRecoveredItem;
  // A completed save may update its own record, but cannot control a later editor entry.
  const editorEntry = useMemo(
    () => ({
      active: false,
      type: editorType,
      id: editorItemId,
      draftKey: newEditorSeed.key,
      routeKey: editorLocation.key,
    }),
    [editorType, editorItemId, newEditorSeed.key, editorLocation.key]
  );
  useLayoutEffect(() => {
    editorEntry.active = true;
    return () => {
      editorEntry.active = false;
    };
  }, [editorEntry]);
  const editorDirtyRef = useRef(false);
  const trackEditorDirty = React.useCallback(
    (dirty: boolean) => {
      if (editorEntry.active) editorDirtyRef.current = dirty;
    },
    [editorEntry]
  );
  const navigateAfterSave = (destination: string) => {
    if (editorEntry.active) navigate(destination);
  };
  const confirmEditorLeave = () =>
    !editorDirtyRef.current || window.confirm('Discard the unsaved changes in this editor?');

  useEffect(() => {
    editorDirtyRef.current = false;
    const guardLinkNavigation = (event: MouseEvent) => {
      if (
        !editorDirtyRef.current ||
        event.defaultPrevented ||
        event.button !== 0 ||
        event.metaKey ||
        event.ctrlKey ||
        event.shiftKey ||
        event.altKey
      )
        return;
      const link = event.target instanceof Element ? event.target.closest('a[href]') : null;
      if (!(link instanceof HTMLAnchorElement) || link.hasAttribute('download')) return;
      if (link.target && link.target.toLowerCase() !== '_self') return;
      const destination = new URL(link.href);
      const sameDocument =
        destination.origin === window.location.origin &&
        destination.pathname === window.location.pathname &&
        destination.search === window.location.search;
      // Create is a fresh draft even at the same URL: it MUST reach confirmation.
      const requestsFreshDraft = link.dataset['adminCreate'] === 'true';
      if (sameDocument) {
        if (!requestsFreshDraft) return;
      }
      if (!window.confirm('Discard the unsaved changes in this editor?')) {
        // Cancel before the router/Create onClick can change the draft-entry state.
        event.preventDefault();
        event.stopPropagation();
      }
    };
    const guardUnload = (event: BeforeUnloadEvent) => {
      if (!editorDirtyRef.current) return;
      event.preventDefault();
      event.returnValue = '';
    };
    document.addEventListener('click', guardLinkNavigation, true);
    window.addEventListener('beforeunload', guardUnload);
    return () => {
      document.removeEventListener('click', guardLinkNavigation, true);
      window.removeEventListener('beforeunload', guardUnload);
    };
  }, [editorType, editorItemId, createDraftKey]);
  const normalizedUserRole = String(user?.role || '').toLowerCase();
  const canManagePages = ['admin', 'root', 'moderator'].includes(normalizedUserRole);

  useEffect(() => {
    window.scrollTo({ top: 0, left: 0 });
  }, [editorType, editorItemId]);

  useEffect(() => {
    let cancelled = false;

    if (routedEditingItem) {
      recoveredEditorIdentityRef.current = '';
      setRecoveredEditorItem(null);
      setRecoveredEditorItemIsComplete(false);
      setIsRecoveringEditorItem(false);
      setHasTriedEditorRecovery(false);
      return;
    }

    if (!editorItemId) {
      recoveredEditorIdentityRef.current = '';
      setRecoveredEditorItem(null);
      setRecoveredEditorItemIsComplete(false);
      setIsRecoveringEditorItem(false);
      setHasTriedEditorRecovery(false);
      return;
    }

    // Collection refreshes after save must not reseed the active editor's draft.
    if (recoveredEditorIdentityRef.current === recoveryIdentity) return;

    const localEditorSource = effectiveIsPage ? pages : posts;
    const localMatch = localEditorSource.find(
      (item: Post | Page) => String(item.id) === editorItemId
    );
    if (localMatch) {
      recoveredEditorIdentityRef.current = recoveryIdentity;
      setRecoveredEditorItem(localMatch as Post | Page);
      setRecoveredEditorItemIsComplete(false);
      setIsRecoveringEditorItem(false);
      setHasTriedEditorRecovery(true);
      return;
    }

    const recoverEditorItem = async () => {
      recoveredEditorIdentityRef.current = '';
      setRecoveredEditorItem(null);
      setRecoveredEditorItemIsComplete(false);
      setIsRecoveringEditorItem(true);
      setHasTriedEditorRecovery(false);

      try {
        if (effectiveIsPage) {
          const res = await vonFetch(`${API.getPages}?id=${encodeURIComponent(editorItemId)}`);
          const data = await res.json();
          const page = data?.pages?.[0];

          if (!cancelled && data?.success && page) {
            recoveredEditorIdentityRef.current = recoveryIdentity;
            setRecoveredEditorItemIsComplete(true);
            setRecoveredEditorItem({
              id: String(page.id || ''),
              title: page.title || '',
              content: page.content || '',
              status: page.status || 'draft',
              updatedAt: page.updatedAt || page.updated_at || '',
              updated_at: page.updated_at,
              contentRevision: page.contentRevision,
              slug: page.slug || '',
              excerpt: page.excerpt || '',
              category: 'Page',
              author: page.author || '',
              author_id: page.author_id || null,
              createdAt: page.createdAt || page.created_at || '',
              created_at: page.created_at,
              publishedAt: page.publishedAt || page.published_at || '',
              published_at: page.published_at,
              metaDescription: page.metaDescription || page.meta_description || '',
              keywords: page.keywords || '',
            } as Page);
          }
          return;
        }

        const res = await vonFetch(`${API.getPost}?id=${encodeURIComponent(editorItemId)}`, {
          headers: { 'Content-Type': 'application/json' },
        });
        const data = await res.json();
        const post = data?.post;

        if (!cancelled && data?.success && post) {
          recoveredEditorIdentityRef.current = recoveryIdentity;
          setRecoveredEditorItemIsComplete(true);
          setRecoveredEditorItem({
            id: String(post.id || ''),
            title: post.title || '',
            excerpt: post.excerpt || '',
            content: post.content || '',
            image: post.image || '',
            imageSrcSet: post.imageSrcSet || post.image_srcset || '',
            status: post.status || 'draft',
            category: post.category || 'Uncategorized',
            updatedAt: post.updatedAt || post.updated_at || '',
            updated_at: post.updated_at,
            contentRevision: post.contentRevision,
            author: post.author || '',
            author_data: post.author_data,
            author_id: post.author_id || null,
            readTime: post.readTime || post.read_time || '',
            metaDescription: post.metaDescription || post.meta_description || '',
            keywords: post.keywords || '',
            slug: post.slug || '',
            scheduledAt: post.scheduledAt || post.scheduled_at || '',
            scheduled_at: post.scheduled_at,
            publishedAt: post.publishedAt || post.published_at || '',
            published_at: post.published_at,
            createdAt: post.createdAt || post.created_at || '',
            created_at: post.created_at,
          } as Post);
        }
      } catch (error) {
        console.error('Failed to recover editor item:', error);
      } finally {
        if (!cancelled) {
          setIsRecoveringEditorItem(false);
          setHasTriedEditorRecovery(true);
        }
      }
    };

    void recoverEditorItem();

    return () => {
      cancelled = true;
    };
  }, [routedEditingItem, editorItemId, effectiveIsPage, recoveryIdentity, pages, posts]);

  useEffect(() => {
    if (
      !effectiveEditingItem &&
      !isRecoveringEditorItem &&
      (!editorItemId || hasTriedEditorRecovery)
    ) {
      navigate(effectiveIsPage ? '/admin/pages' : '/admin/posts', { replace: true });
    }
  }, [
    effectiveEditingItem,
    editorItemId,
    effectiveIsPage,
    hasTriedEditorRecovery,
    isRecoveringEditorItem,
    navigate,
  ]);

  if (effectiveIsPage && !canManagePages) {
    return <Navigate to="/admin/posts" replace />;
  }

  if (!effectiveEditingItem || isRecoveringEditorItem) {
    return null;
  }

  return (
    <PostEditor
      key={`${effectiveIsPage ? 'page' : 'post'}:${editorItemId || 'new'}${createDraftKey === null ? '' : `:${createDraftKey}`}`}
      initialItem={effectiveEditingItem}
      initialItemIsComplete={Boolean(
        recoveredEditorItem &&
        recoveredEditorItemIsComplete &&
        effectiveEditingItem === recoveredEditorItem
      )}
      isPage={effectiveIsPage}
      navigation={navigation}
      posts={posts}
      settings={settings}
      userRole={user?.role}
      onDirtyChange={trackEditorDirty}
      onSave={(item, addToMenu, isAutoSave, saveOptions) =>
        handleSaveContent(
          item,
          addToMenu,
          navigateAfterSave,
          settings,
          handleUpdateSettings,
          isAutoSave,
          effectiveIsPage,
          saveOptions
        )
      }
      onBack={() => {
        if (confirmEditorLeave()) navigate(effectiveIsPage ? '/admin/pages' : '/admin/posts');
      }}
    />
  );
};

export default App;
