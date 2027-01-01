import React, { useEffect, useLayoutEffect, useMemo, useState } from 'react';
import { useLocation } from 'react-router';
import { Post, User, Comment, SiteSettings, Page } from '../../../../types';
import { useTheme } from '../themes/ThemeContext';
import { PluginSlot } from '../plugins/registry';
import { API } from '../../../../config/site.config';
import { applyContentImageSizes } from '../../../../utils/contentImageSizes';
import { vonFetch } from '../../../../utils/api';
import { ArticleTocContext } from '../../../../components/articleTocContext';
import { GlobalLightbox } from '../../../../components/GlobalLightbox';
import { CookieBanner } from '../../../../components/CookieBanner';
import PublicRouteLoader from '../../../../components/PublicRouteLoader';
import { isSystemPluginActive } from '../../../../utils/pluginRuntime';
import {
  analyticsTrackingAllowed,
  clearNativeAnalyticsIdentity,
  nativeAnalyticsCookieName,
} from '../../../../utils/analyticsConsent';
import { resolvePublicThemeSettings } from '../../../../themes/shared/themeSettings';
import { PUBLIC_LISTING_MAX_PAGE } from '../../../../hooks/usePublicPostsQuery';
import {
  getLoadedPublicThemeLayout,
  loadPublicThemeLayout,
  resolvePublicThemeId,
  type PublicThemeLayoutComponent,
} from './themeLayoutLoader';

interface PublicSiteProps {
  posts: Post[];
  pages?: Page[];
  user: User | null;
  isAuthLoading?: boolean;
  /** The view was opened with Back or Forward. */
  isReturnVisit?: boolean;
  comments: Comment[];
  allUsers: User[];
  settings: SiteSettings;
  onAddComment: (postId: string, content: string) => void;
  onLikeComment: (commentId: string) => boolean | Promise<boolean>;
  onReplyComment: (commentId: string, content: string) => void;
  onNavigateAdmin: () => void;
  onLogin: () => void;
  onLogout: () => void;
  isDarkMode: boolean;
  toggleDarkMode: () => void;
  // New Props for Controlled Navigation
  isRoutePending?: boolean;
  isPostRoutePending?: boolean;
  pendingPost?: Post | null;
  routeEffectsKey?: string;
  currentView: 'home' | 'single-post' | 'page' | 'profile' | 'category';
  selectedPost: Post | null;
  selectedPage?: Page | null;
  selectedProfile: string | null;
  resolvedProfile?: User | null;
  onPostClick: (postId: string) => void;
  onViewProfile: (username: string) => void;
  onBackToHome: () => void;
  onUpdateUser?: (user: Partial<User>) => void;
  // Category Navigation
  selectedCategory?: string | null;
  onCategoryClick?: (category: string) => void;
  onPageClick?: (slug: string) => void;
  publicSearchQuery?: string;
  onPublicSearchChange?: (query: string) => void;
}

const useSizedContent = <T extends Post | Page>(item: T | null): T | null =>
  useMemo(
    () =>
      item?.contentImageSizes
        ? { ...item, content: applyContentImageSizes(item.content, item.contentImageSizes) }
        : item,
    [item]
  );

const PublicSite: React.FC<PublicSiteProps> = (props) => {
  const { activeTheme } = useTheme();
  const location = useLocation();
  const analyticsPluginActive = isSystemPluginActive(props.settings, 'vp_analytics');
  const currentView = props.currentView;
  const selectedPostId = props.selectedPost?.id;
  const selectedPageId = props.selectedPage?.id;
  const consentRequired = Boolean(props.settings.analytics?.cookieConsent);
  const measurementMode = props.settings.analytics?.measurementMode;
  const requestedThemeId = resolvePublicThemeId(activeTheme.id);
  const startup = activeTheme.startup;
  useLayoutEffect(() => {
    // Match the pre-React canvas without overwriting the saved switchable-theme/admin mode.
    const root = document.documentElement;
    const clear = () => {
      root.removeAttribute('data-public-theme-scheme');
      root.style.removeProperty('--von-public-boot-bg');
      root.style.removeProperty('--von-public-boot-text');
    };
    if (startup) {
      root.style.setProperty('--von-public-boot-bg', startup.background);
      root.style.setProperty('--von-public-boot-text', startup.text);
      root.setAttribute('data-public-theme-scheme', startup.colorScheme);
    } else clear();
    return clear;
  }, [startup]);
  const themeSettings = useMemo(
    () => resolvePublicThemeSettings(props.settings, requestedThemeId),
    [props.settings, requestedThemeId]
  );
  const [loadedThemeLayout, setLoadedThemeLayout] = useState<{
    themeId: string;
    Component: PublicThemeLayoutComponent;
  } | null>(() => {
    const Component = getLoadedPublicThemeLayout(requestedThemeId);
    return Component ? { themeId: requestedThemeId, Component } : null;
  });
  const [themeLoadError, setThemeLoadError] = useState<Error | null>(null);

  useEffect(() => {
    const cachedLayout = getLoadedPublicThemeLayout(requestedThemeId);
    if (cachedLayout) {
      setLoadedThemeLayout({ themeId: requestedThemeId, Component: cachedLayout });
      setThemeLoadError(null);
      return;
    }

    let cancelled = false;
    setThemeLoadError(null);

    void loadPublicThemeLayout(requestedThemeId).then(
      (Component) => {
        if (!cancelled) setLoadedThemeLayout({ themeId: requestedThemeId, Component });
      },
      (error: unknown) => {
        if (!cancelled) {
          setThemeLoadError(
            error instanceof Error ? error : new Error('Failed to load the active public theme.')
          );
        }
      }
    );

    return () => {
      cancelled = true;
    };
  }, [requestedThemeId]);

  if (themeLoadError) throw themeLoadError;

  // Fallback Title Sync: Fixes "stuck" tab titles when VonSEO is disabled
  useEffect(() => {
    if (props.isRoutePending || isSystemPluginActive(props.settings, 'vp_von_seo')) return;
    const profileTitle =
      props.currentView === 'profile'
        ? props.resolvedProfile?.display_name || props.resolvedProfile?.username
        : null;
    const sub =
      props.selectedPost?.title ||
      props.selectedPage?.title ||
      props.selectedCategory ||
      profileTitle;
    const siteTitle = props.settings.siteName || 'VonCMS';
    const rawPage = new URLSearchParams(location.search).get('page')?.trim() || '';
    const publicPage = /^\d+$/.test(rawPage)
      ? Math.max(1, Math.min(PUBLIC_LISTING_MAX_PAGE, Number(rawPage)))
      : 1;
    const discoveryTitle =
      publicPage > 1 && (props.currentView === 'home' || props.currentView === 'category')
        ? props.currentView === 'category' && props.selectedCategory
          ? `${props.selectedCategory} - Page ${publicPage} - ${siteTitle}`
          : `${siteTitle} - Page ${publicPage}`
        : '';
    document.title = discoveryTitle || (sub ? `${sub} | ${siteTitle}` : siteTitle);
  }, [
    props.isRoutePending,
    props.routeEffectsKey,
    props.currentView,
    props.selectedPost?.title,
    props.selectedPage?.title,
    props.selectedCategory,
    props.resolvedProfile?.display_name,
    props.resolvedProfile?.username,
    props.settings,
    location.search,
  ]);

  const cachedLayout = getLoadedPublicThemeLayout(requestedThemeId);
  const LayoutComponent =
    cachedLayout ||
    (loadedThemeLayout?.themeId === requestedThemeId ? loadedThemeLayout.Component : null);

  // Track page views (Monolithic Tracking)
  useEffect(() => {
    // The session check can replace the session, and with it the token this request needs.
    if (props.isRoutePending || props.isAuthLoading) return;
    // The PHP document remembers a declared crawler even if its renderer uses a browser UA.
    // This is measurement hygiene, not an authentication or anti-fraud signal.
    if (
      document.querySelector('meta[name="voncms-tracking"]')?.getAttribute('content') === 'excluded'
    )
      return;
    const analyticsAllowed = analyticsPluginActive && analyticsTrackingAllowed(consentRequired);
    const usesBrowserIdentity = measurementMode === 'balanced' || measurementMode === 'hybrid';
    if (!analyticsAllowed || !usesBrowserIdentity) {
      clearNativeAnalyticsIdentity();
    }
    const payload: {
      url?: string;
      referrer?: string;
      postId?: string;
      pageId?: string;
    } = {};

    if (analyticsAllowed) {
      payload.url = window.location.pathname;
      payload.referrer = document.referrer;
    }

    if (currentView === 'single-post' && selectedPostId) {
      payload.postId = selectedPostId;
    } else if (currentView === 'page' && selectedPageId) {
      payload.pageId = selectedPageId;
    }

    // Keep aggregate content views available without enabling visitor analytics.
    if (!analyticsPluginActive && !payload.postId && !payload.pageId) return;

    const request = () =>
      vonFetch(API.trackMonolithic, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify(payload),
      });
    let cancelled = false;
    request()
      .then(async (response) => {
        if (!analyticsAllowed || !usesBrowserIdentity) return;
        const result = await response.json();
        if (!analyticsTrackingAllowed(consentRequired)) {
          clearNativeAnalyticsIdentity();
          return;
        }
        if (
          !cancelled &&
          result.retry === true &&
          document.cookie
            .split(';')
            .some((part) => part.trim().startsWith(nativeAnalyticsCookieName() + '='))
        ) {
          await request();
        }
      })
      .catch(() => {});
    return () => {
      cancelled = true;
    };
  }, [
    props.isRoutePending,
    props.isAuthLoading,
    props.routeEffectsKey,
    currentView,
    selectedPostId,
    selectedPageId,
    analyticsPluginActive,
    consentRequired,
    measurementMode,
    location.pathname,
  ]);

  // Note: Shortcode support (e.g., [von-contact]) is now handled directly by
  // ContentRenderer in each theme. This is more reliable than DOM scanning.

  // The consent provider supplies the in-footer trigger to the active bundled theme.
  // The layout receives sized article images; Quick Edit outside it keeps the saved markup.
  const selectedPost = useSizedContent(props.selectedPost);
  const selectedPage = useSizedContent(props.selectedPage ?? null);

  return (
    <CookieBanner
      cookieConsentRequired={Boolean(LayoutComponent) && analyticsPluginActive && consentRequired}
    >
      {/* Global Plugin Slot: Header Top (Automatic for all themes) */}
      <PluginSlot
        location="header_top"
        activePlugins={props.settings.activePlugins}
        customPlugins={props.settings.customPlugins}
        pluginConfig={props.settings.pluginConfig}
      />

      {LayoutComponent ? (
        <ArticleTocContext
          value={
            props.settings.autoTocEnabled === true &&
            currentView === 'single-post' &&
            (props.isReturnVisit ? 'return' : 'visit')
          }
        >
          <LayoutComponent
            {...props}
            selectedPost={selectedPost}
            selectedPage={selectedPage}
            settings={themeSettings}
            selectedProfile={props.isRoutePending ? null : props.selectedProfile}
            onPageClick={props.onPageClick || (() => {})}
          />
        </ArticleTocContext>
      ) : (
        <PublicRouteLoader />
      )}

      {/* Global Plugin Slot: Footer Bottom (Automatic for all themes) */}
      <PluginSlot
        location="footer_bottom"
        activePlugins={props.settings.activePlugins}
        customPlugins={props.settings.customPlugins}
        pluginConfig={props.settings.pluginConfig}
      />
      {/* Image Lightbox - Auto-detects images in content */}
      <GlobalLightbox />
    </CookieBanner>
  );
};

export default PublicSite;
