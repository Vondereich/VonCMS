import React, { useCallback, useEffect, useRef, useState, Suspense, lazy } from 'react';
import { BrowserRouter, Routes, Route, Navigate } from 'react-router';
import toast, { Toaster } from 'react-hot-toast';
import { VonProviders } from './plugins/von-core/providers/VonProviders';
import { vonFetch } from './utils/api';
import { BASE_PATH, API } from './config/site.config';
import { toAbsolutePublicMediaUrl } from './utils/socialMetadata';
import { isSystemPluginActive } from './utils/pluginRuntime';

const SESSION_VISIBILITY_CHECK_COOLDOWN = 60 * 1000;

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
import { useAuth, useComments, useContent, useSettings, useUsers } from './hooks';

// Import Features
import Login from './plugins/von-core/features/auth/Login';
import AuthModal from './components/AuthModal';
import InstallWizard from './plugins/von-core/features/setup/InstallWizard';
import ProtectedRoute from './components/ProtectedRoute';

// Lazy Load Admin Features
const Dashboard = lazy(() => import('./plugins/von-core/features/dashboard/Dashboard'));
const SettingsManager = lazy(() => import('./plugins/von-core/features/settings/SettingsManager'));
const CalendarManager = lazy(() => import('./plugins/von-core/features/calendar/CalendarManager'));
const ActivityLog = lazy(() => import('./plugins/von-core/features/activity/ActivityLog'));
const DatabaseManager = lazy(() => import('./plugins/von-core/features/database/DatabaseManager'));
const UserManager = lazy(() => import('./plugins/von-core/features/users/UserManager'));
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

import MaintenancePage from './components/MaintenancePage';
import PrivateEntryLoader from './components/PrivateEntryLoader';
import AdminNotFoundPage from './components/admin/AdminNotFoundPage';

import ErrorBoundary from './components/ErrorBoundary';
import RouteProgressBar from './components/RouteProgressBar';
import ScrollToTop from './components/ScrollToTop';
import AdminContentRouteLoader from './routes/AdminContentRouteLoader';
import ContentManagerWrapper from './routes/ContentManagerWrapper';
import PostEditorWrapper from './routes/PostEditorWrapper';
import PublicContentRoutes from './routes/PublicContentRoutes';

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
                                  onToggleNav={onToggleNav}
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

export default App;
