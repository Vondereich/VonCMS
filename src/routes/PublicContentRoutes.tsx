import React, {
  Suspense,
  useEffect,
  useLayoutEffect,
  useMemo,
  useRef,
  useState,
  lazy,
} from 'react';
import {
  Route,
  Routes,
  useLocation,
  useNavigate,
  useNavigationType,
  useParams,
  useSearchParams,
} from 'react-router';
import toast from 'react-hot-toast';
import { LayoutDashboard, Pencil, X } from 'lucide-react';
import type { Page, Post, PostSaveOptions } from '../types';
import { API } from '../config/site.config';
import {
  normalizePage,
  useComments,
  usePublicProfile,
  useSinglePage,
  useSinglePost,
} from '../hooks';
import { getCachedPublicPost } from '../hooks/usePublicPostsQuery';
import { usePublicSearchUrlState } from '../hooks/usePublicSearchUrlState';
import { vonFetch } from '../utils/api';
import { isPostWriter } from '../utils/contentCapabilities';
import { normalizeDiscoveryQueryValue } from '../utils/seoQuery';
import {
  getBasePathPrefix,
  getPagePermalink,
  getPermalink,
  isExplicitPageIdRequest,
  isPublicContentPath,
} from '../utils/siteUtils';
import type { ContentActions, UpdateSettings } from './types';
import AdminModal from '../components/admin/AdminModal';
import NotFoundPage from '../components/NotFoundPage';
import PrivateEntryLoader from '../components/PrivateEntryLoader';
import PublicSite from '../plugins/von-core/features/public/PublicSite';
import { openAdminFromSite } from '../utils/openAdmin';

const PostEditor = lazy(() => import('../components/PostEditor'));

const INITIAL_DOCUMENT_URL =
  typeof window !== 'undefined' ? window.location.pathname + window.location.search : '';

// Back and Forward look like the first load of a document until another address was shown.
let hasLeftInitialDocument = false;

type PublicSiteWrapperProps = Omit<
  React.ComponentProps<typeof PublicSite>,
  | 'isReturnVisit'
  | 'pages'
  | 'currentView'
  | 'isPostRoutePending'
  | 'pendingPost'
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
  const {
    query: publicSearchQuery,
    updateQuery: handlePublicSearchChange,
    cancelPendingUpdate: cancelPendingSearch,
  } = usePublicSearchUrlState({
    searchParams,
    navigationKey: location.key,
    navigationState: location.state,
    writeSearchParams: writePublicSearchParams,
  });

  // Reach the top together with the new view; scrolling on click shows the old one there first.
  // ScrollToTop covers path changes, this covers links that only change the query.
  const navigationType = useNavigationType();
  const isInitialAddress =
    `${getBasePathPrefix()}${location.pathname}${location.search}` === INITIAL_DOCUMENT_URL;
  useEffect(() => {
    if (!isInitialAddress) hasLeftInitialDocument = true;
  }, [isInitialAddress]);
  const scrollTopOnNavigationRef = useRef(false);
  // The search text follows the address one render later, so search results stay until then.
  const isSearchSettled =
    normalizeDiscoveryQueryValue(publicSearchQuery, 120) ===
    normalizeDiscoveryQueryValue(searchParams.get('search'), 120);
  useLayoutEffect(() => {
    // Search text written to the address replaces the entry; the click itself is still to come.
    if (!scrollTopOnNavigationRef.current || !isSearchSettled || navigationType === 'REPLACE')
      return;
    scrollTopOnNavigationRef.current = false;
    // Back pressed before the new view appeared keeps its own scroll position.
    if (navigationType === 'PUSH') window.scrollTo({ top: 0, left: 0 });
  }, [isSearchSettled, location.key, navigationType]);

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

  if (isInitialNotFound) {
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
    props.allUsers || []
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
  const publicDiscussionEnabled = props.settings.discussionEnabled !== false;
  const { loadPublicComments } = props;

  useEffect(() => {
    if (
      !publicDiscussionEnabled ||
      !publicCommentPostId ||
      typeof loadPublicComments !== 'function'
    ) {
      return;
    }

    void loadPublicComments(publicCommentPostId);
  }, [loadPublicComments, publicCommentPostId, publicDiscussionEnabled]);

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

  const pendingPost = isPostRoutePending
    ? posts.find((p: Post) => p.id === postIdToFetch || p.slug === postSlugToFetch) ||
      getCachedPublicPost(postIdToFetch, postSlugToFetch)
    : null;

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

  const openAdmin = (path: string) => openAdminFromSite(navigate, path);

  const openDashboardEditor = () => {
    if (!props.handleEditContent || !props.user) return;

    if (currentView === 'page' && selectedPage?.id) {
      props.handleEditContent(selectedPage.id, true, openAdmin, props.user);
      return;
    }

    if (currentView === 'single-post' && selectedPost?.id) {
      props.handleEditContent(selectedPost.id, false, openAdmin, props.user);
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

  // The browser address changes before the new view renders, so ask the router instead.
  const isCurrentHomePath = () => location.pathname === '/';

  const handleCategoryNavigation = (cat: string) => {
    cancelPendingSearch();
    scrollTopOnNavigationRef.current = true;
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
    cancelPendingSearch();
    scrollTopOnNavigationRef.current = true;
    if (isCurrentHomePath()) {
      setSearchParams({});
      return;
    }

    navigate('/');
  };

  return (
    <>
      <PublicSite
        isReturnVisit={navigationType === 'POP' && (hasLeftInitialDocument || !isInitialAddress)}
        routeEffectsKey={
          currentView === 'category' && location.state?.publicDiscoveryResetKey
            ? location.state.publicDiscoveryResetKey
            : 'public-site'
        }
        {...props}
        isRoutePending={isRoutePending}
        isPostRoutePending={isPostRoutePending}
        pendingPost={pendingPost}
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
        onViewProfile={(u) => navigate(`/profile/${encodeURIComponent(u)}`)}
        onCategoryClick={handleCategoryNavigation}
        onBackToHome={handleBackToHome}
        onNavigateAdmin={() => openAdmin('/admin/dashboard')}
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

export default PublicContentRoutes;
