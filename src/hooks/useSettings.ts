/**
 * VonCMS Settings Hook
 * Handles site settings and navigation management
 */
import { useState, useCallback, useEffect, useRef } from 'react';
import { SiteSettings } from '../types';
import { API, BASE_PATH } from '../config/site.config';
import { getAuthHeader } from '../config/auth.config';
import { vonFetch } from '../utils/api';
import { normalizeArticleSchemaType } from '../utils/articleSchema';
import { createSettingsPatch } from '../utils/settingsDraft';
import { readStoredAdminPalette } from '../utils/adminPalette';
import toast from 'react-hot-toast';

// Initial Settings
// Initial Settings -- Hydrated from PHP injection to prevent early-load thrashing / default fallback on bots
const _s = typeof window !== 'undefined' ? window.__INITIAL_SETTINGS__ : null;

const DEFAULT_SETTINGS: SiteSettings = {
  siteName: _s?.siteName || 'My Website',
  siteDescription: _s?.siteDescription ?? 'A modern content management system',
  postsPerPage: 6,
  timeZone: _s?.timeZone || 'UTC',
  dateFormat: _s?.dateFormat || 'month_day_year_long',
  adminPalette: readStoredAdminPalette(),
  maintenanceMode: false,
  emailSmtp: '',
  ads: { headerAd: '', inFeedAd: '', inFeedFrequency: 6, popupAd: '', popupEnabled: false },
  theme: {
    primaryColor: '#0ea5ff',
    fontFamily: 'Inter, sans-serif',
    borderRadius: '0.5rem',
    customCss: '',
  },
  api: { mapsApiKey: '' },
  media: {
    optimization: {
      enabled: false,
      compressionLevel: 'medium',
      convertToWebP: false,
      maxWidth: 1920,
      maxHeight: 1080,
    },
    storage: { location: 'local', folderStructure: 'year_month', cdnUrl: '' },
    performance: { lazyLoadImages: true, lazyLoadIframes: true },
  },
  seo: {
    articleSchemaType: normalizeArticleSchemaType(_s?.seo?.articleSchemaType),
  },
  sidebarLayout: [{ id: 'w1', type: 'trending', title: 'Latest Stories', isVisible: true }],
  navigation: [{ id: 'nav1', label: 'Home', url: 'home', type: 'internal' }],
  categories: ['Uncategorized', 'News', 'Updates'],
  publicCategories: [],
  activePlugins: [],
  customPlugins: [],
  pluginConfig: {
    vp_promo_bar: {
      text: '',
      linkUrl: '#',
      linkText: 'Learn More',
    },
    vp_gift_widget: {
      targetUrl: '',
      tooltipText: '',
    },
  },
  discussionEnabled: _s?.discussionEnabled ?? true,
  autoTocEnabled: _s?.autoTocEnabled ?? false,
  logoUrl: _s?.logoUrl || '',
  headerIdentityMode: _s?.headerIdentityMode,
  useLogoAsTitle: _s?.useLogoAsTitle ?? false,
  invertLogoInDarkMode: _s?.invertLogoInDarkMode ?? false,
  faviconUrl: _s?.faviconUrl || '',
  ogImageUrl: _s?.ogImageUrl || '',
  ogImageSquareUrl: _s?.ogImageSquareUrl || '',
  footerLinks: [],
  footerCopyright: '',
};

const INITIAL_SETTINGS: SiteSettings = {
  ...DEFAULT_SETTINGS,
  ...(_s || {}),
  ads: {
    ...DEFAULT_SETTINGS.ads,
    ...(_s?.ads || {}),
  },
  theme: {
    ...DEFAULT_SETTINGS.theme,
    ...(_s?.theme || {}),
  },
  api: {
    ...DEFAULT_SETTINGS.api,
    ...(_s?.api || {}),
  },
  media: {
    ...DEFAULT_SETTINGS.media,
    ...(_s?.media || {}),
    optimization: {
      ...DEFAULT_SETTINGS.media.optimization,
      ...(_s?.media?.optimization || {}),
    },
    storage: {
      ...DEFAULT_SETTINGS.media.storage,
      ...(_s?.media?.storage || {}),
    },
    performance: {
      ...DEFAULT_SETTINGS.media.performance,
      ...(_s?.media?.performance || {}),
    },
  },
  seo: {
    ...DEFAULT_SETTINGS.seo,
    ...(_s?.seo || {}),
    articleSchemaType: normalizeArticleSchemaType(_s?.seo?.articleSchemaType),
  },
  sidebarLayout: Array.isArray(_s?.sidebarLayout)
    ? _s.sidebarLayout
    : DEFAULT_SETTINGS.sidebarLayout,
  navigation: Array.isArray(_s?.navigation) ? _s.navigation : DEFAULT_SETTINGS.navigation,
  categories: Array.isArray(_s?.categories) ? _s.categories : DEFAULT_SETTINGS.categories,
  publicCategories: Array.isArray(_s?.publicCategories) ? _s.publicCategories : [],
  activePlugins: Array.isArray(_s?.activePlugins) ? _s.activePlugins : [],
  customPlugins: Array.isArray(_s?.customPlugins) ? _s.customPlugins : [],
  pluginConfig: _s?.pluginConfig || DEFAULT_SETTINGS.pluginConfig,
  footerLinks: Array.isArray(_s?.footerLinks) ? _s.footerLinks : [],
};

export function useSettings() {
  const [settings, setSettings] = useState<SiteSettings>(INITIAL_SETTINGS);
  const settingsRef = useRef<SiteSettings>(INITIAL_SETTINGS);
  const loadSettingsInFlightRef = useRef<Promise<boolean> | null>(null);
  const encryptionRotationInFlightRef = useRef(false);
  const [isSettingsLoading, setIsSettingsLoading] = useState(false);
  const [settingsLoadFailed, setSettingsLoadFailed] = useState(false);

  useEffect(() => {
    settingsRef.current = settings;
  }, [settings]);

  const executeSettingsRequest = useCallback(
    async (requireAdminScope: boolean): Promise<boolean> => {
      let loaded = false;
      setIsSettingsLoading(true);
      setSettingsLoadFailed(false);
      try {
        const res = await vonFetch(API.settings);
        if (res.ok) {
          const text = await res.text();
          try {
            const data = JSON.parse(text);

            // Check installation status
            if (data && data.installed === false) {
              console.warn('System not installed. Redirecting to installer...');
              const currentPath = window.location.pathname;
              if (!currentPath.endsWith('/install')) {
                window.location.href = `${BASE_PATH}install`;
                loaded = true;
                return true;
              }
            }

            if (data) {
              setSettings((prev) => {
                // A public read is a complete reduced snapshot, not an admin/group patch.
                // Do not retain omitted theme namespaces, disabled content or private fields.
                // Explicitly returned Admin groups also replace old values, including []/{}.
                const baseline = data._settingsScope === 'admin' ? prev : DEFAULT_SETTINGS;
                return {
                  ...baseline,
                  ...data,
                  _settingsScope: data._settingsScope === 'admin' ? 'admin' : 'public',
                  ads: {
                    ...(Object.hasOwn(data, 'ads') ? DEFAULT_SETTINGS.ads : baseline.ads),
                    ...(data.ads || {}),
                  },
                  theme: {
                    ...(Object.hasOwn(data, 'theme') ? DEFAULT_SETTINGS.theme : baseline.theme),
                    ...(data.theme || {}),
                  },
                  api: { ...baseline.api, ...(data.api || {}) },
                  media: {
                    ...baseline.media,
                    ...(data.media || {}),
                    optimization: {
                      ...baseline.media.optimization,
                      ...(data.media?.optimization || {}),
                    },
                    storage: {
                      ...baseline.media.storage,
                      ...(data.media?.storage || {}),
                    },
                    performance: {
                      ...baseline.media.performance,
                      ...(data.media?.performance || {}),
                    },
                  },
                  seo: {
                    ...(baseline.seo || {}),
                    ...(data.seo || {}),
                    articleSchemaType: normalizeArticleSchemaType(
                      data.seo?.articleSchemaType ?? baseline.seo?.articleSchemaType
                    ),
                  },
                };
              });
              loaded = !requireAdminScope || data._settingsScope === 'admin';
              return loaded;
            }
          } catch (e) {
            console.error('Failed to parse settings JSON:', e);
            return false;
          }
        } else {
          console.warn('Failed to load settings from database, status:', res.status);
        }
      } catch (e) {
        console.error('Failed to load settings from database:', e);
      } finally {
        setIsSettingsLoading(false);
        setSettingsLoadFailed(!loaded);
      }
      return false;
    },
    []
  );

  // Load settings from database. Same-scope callers share one request, while login can queue a
  // protected refresh after a guest request that was already in flight.
  const loadSettings = useCallback(
    async (
      forceRefresh = false,
      requireAdminScope = settingsRef.current._settingsScope === 'admin'
    ): Promise<boolean> => {
      const activeRequest = loadSettingsInFlightRef.current;
      if (activeRequest) {
        const activeRequestSucceeded = await activeRequest;
        if (!forceRefresh) {
          return activeRequestSucceeded;
        }
      }

      const request = executeSettingsRequest(requireAdminScope);
      loadSettingsInFlightRef.current = request;
      try {
        return await request;
      } finally {
        if (loadSettingsInFlightRef.current === request) {
          loadSettingsInFlightRef.current = null;
        }
      }
    },
    [executeSettingsRequest]
  );

  useEffect(() => {
    if (typeof window === 'undefined') {
      return;
    }

    const handleCategoriesUpdated = (event: Event) => {
      const detail = (event as CustomEvent<string[]>).detail;
      if (!Array.isArray(detail)) {
        return;
      }

      setSettings((prev) => ({ ...prev, categories: detail }));
    };

    const handlePublicCategoriesInvalidated = () => {
      // Public categories remain server-derived because the admin list can include draft-only
      // labels. Refresh only after a successful category or post mutation signals invalidation.
      void loadSettings(true);
    };

    window.addEventListener('voncms:categories-updated', handleCategoriesUpdated as EventListener);
    window.addEventListener(
      'voncms:public-categories-invalidated',
      handlePublicCategoriesInvalidated
    );
    return () => {
      window.removeEventListener(
        'voncms:categories-updated',
        handleCategoriesUpdated as EventListener
      );
      window.removeEventListener(
        'voncms:public-categories-invalidated',
        handlePublicCategoriesInvalidated
      );
    };
  }, [loadSettings]);

  // Update settings
  const handleUpdateSettings = useCallback(
    async (newSettings: SiteSettings, options: { optimistic?: boolean } = {}): Promise<boolean> => {
      const optimistic = options.optimistic !== false;
      const previousSettings: SiteSettings = settingsRef.current;
      // Both the current state and the form draft must originate from a complete admin read.
      if (previousSettings._settingsScope !== 'admin' || newSettings._settingsScope !== 'admin') {
        toast.error('Admin settings are not ready. Reload settings before saving.');
        return false;
      }
      const settingsPatch = createSettingsPatch(previousSettings, newSettings);
      let canonicalSettings = newSettings;
      let hasCredentialProjection = false;
      if (Object.keys(settingsPatch).length === 0) {
        return true;
      }
      const restorePreviousSettings = () => {
        if (optimistic) {
          settingsRef.current = previousSettings;
          setSettings(previousSettings);
        }
      };

      if (optimistic) {
        settingsRef.current = newSettings;
        setSettings(newSettings);
      }

      try {
        const res = await vonFetch(API.saveSettings, {
          method: 'POST',
          headers: {
            'Content-Type': 'application/json',
            ...(getAuthHeader() ? { Authorization: getAuthHeader() } : {}),
          },
          body: JSON.stringify(settingsPatch),
        });

        if (!res.ok) {
          // Check for Session/CSRF issues
          const data = await res.json().catch(() => ({}));

          if (res.status === 401 || (res.status === 403 && data.error === 'Invalid CSRF token')) {
            // Soft Error Handling: Dispatch event to open Login Modal
            window.dispatchEvent(new Event('von:session-expired'));
            console.warn('Session expired or invalid CSRF token during settings save.');
            restorePreviousSettings();
            return false; // Stop here, don't show scary error
          }

          console.error('Failed to save settings:', res.status, data);
          toast.error(
            'Failed to save settings: ' + (data.error || data.message || 'Database error')
          );
          restorePreviousSettings();
          return false;
        } else {
          const data = await res.json();
          if (!data.success) {
            console.error('Settings save failed:', data.message);
            toast.error('Settings save failed: ' + (data.message || 'Unknown error'));
            restorePreviousSettings();
            return false;
          }

          const ignoredSettingsKeys = Array.isArray(data.ignored)
            ? data.ignored.filter((key: unknown): key is string => typeof key === 'string')
            : [];
          if (ignoredSettingsKeys.length > 0) {
            toast.error(
              `Some settings require Primary Admin permission: ${ignoredSettingsKeys.join(', ')}`
            );
            restorePreviousSettings();
            const resynced = await loadSettings(true);
            if (!resynced) {
              toast.error(
                'Could not reload canonical settings. Refresh this page before editing again.'
              );
            }
            return false;
          }
          if (
            settingsPatch.api &&
            data.apiCredential &&
            typeof data.apiCredential === 'object' &&
            !Array.isArray(data.apiCredential)
          ) {
            canonicalSettings = {
              ...newSettings,
              api: { ...newSettings.api, ...data.apiCredential },
            };
            if (
              typeof data.aiAssistant?.sharedAvailable === 'boolean' &&
              typeof data.aiAssistant?.model === 'string'
            ) {
              canonicalSettings.aiAssistant = {
                sharedAvailable: data.aiAssistant.sharedAvailable,
                model: data.aiAssistant.model,
              };
            }
            delete canonicalSettings.api!.encryptStoredAiKey;
            delete canonicalSettings.api!.replaceAiKey;
            hasCredentialProjection = true;
          }
          if (settingsPatch.smtpPass !== undefined) {
            canonicalSettings = {
              ...canonicalSettings,
              _smtpPassSaved: settingsPatch.smtpPass !== '',
            };
            delete canonicalSettings.smtpPass;
            hasCredentialProjection = true;
          }
        }

        if (!optimistic || hasCredentialProjection) {
          settingsRef.current = canonicalSettings;
          setSettings(canonicalSettings);
        }

        return true;
      } catch (e) {
        console.error('Settings save error:', e);
        toast.error('Failed to save settings. Changes may be lost on refresh.');
        restorePreviousSettings();
        return false;
      }
    },
    [loadSettings]
  );

  const handleRotateAiEncryptionKey = useCallback(
    async (revision: string): Promise<boolean> => {
      const current = settingsRef.current;
      if (
        encryptionRotationInFlightRef.current ||
        current._settingsScope !== 'admin' ||
        !current._canManageSecrets ||
        !revision ||
        current.api?.aiKeyRevision !== revision
      ) {
        return false;
      }
      encryptionRotationInFlightRef.current = true;
      try {
        const response = await vonFetch(API.saveSettings, {
          method: 'POST',
          headers: {
            'Content-Type': 'application/json',
            ...(getAuthHeader() ? { Authorization: getAuthHeader() } : {}),
          },
          body: JSON.stringify({ _credentialAction: 'rotate', _credentialRevision: revision }),
        });
        const data = await response.json().catch(() => ({}));
        if (
          !response.ok ||
          !data.success ||
          !data.apiCredential ||
          typeof data.apiCredential !== 'object' ||
          Array.isArray(data.apiCredential)
        ) {
          if (
            response.status === 401 ||
            (response.status === 403 && data.error === 'Invalid CSRF token')
          ) {
            window.dispatchEvent(new Event('von:session-expired'));
          } else {
            toast.error(
              data.error || 'Encryption key rotation could not be confirmed. Reload Settings.'
            );
            await loadSettings(true);
          }
          return false;
        }
        const latest = settingsRef.current;
        if (latest._settingsScope !== 'admin' || !latest._canManageSecrets) return false;
        if (latest.api?.aiKeyRevision !== revision) {
          await loadSettings(true);
          return true;
        }
        const next = { ...latest, api: { ...latest.api, ...data.apiCredential } };
        settingsRef.current = next;
        setSettings(next);
        return true;
      } catch {
        toast.error(
          'Encryption key rotation could not be confirmed. Reload Settings before retrying.'
        );
        await loadSettings(true);
        return false;
      } finally {
        encryptionRotationInFlightRef.current = false;
      }
    },
    [loadSettings]
  );

  // Toggle navigation item
  const onToggleNav = useCallback(async (pageId: string, title: string) => {
    // Compute new navigation state once — shared between UI and server save
    const computeNavigation = (currentNav: SiteSettings['navigation']) => {
      const exists = currentNav.find((n) => n.url === `page:${pageId}`);
      if (exists) {
        return currentNav.filter((n) => n.url !== `page:${pageId}`);
      }
      const label = title || `Page ${pageId}`;
      return [
        ...currentNav,
        {
          id: `nav-${Date.now()}`,
          label,
          url: `page:${pageId}`,
          type: 'internal' as const,
        },
      ];
    };

    // Capture the computed settings from the latest state via setSettings callback,
    // then reuse the exact same object for the server save — no double computation.
    const currentSettings = settingsRef.current;
    const newNav = computeNavigation(currentSettings.navigation || []);
    const nextSettings = { ...currentSettings, navigation: newNav };
    settingsRef.current = nextSettings;
    setSettings(nextSettings);

    let saved: boolean;
    try {
      const res = await vonFetch(API.saveSettings, {
        method: 'POST',
        headers: {
          'Content-Type': 'application/json',
          ...(getAuthHeader() ? { Authorization: getAuthHeader() } : {}),
        },
        body: JSON.stringify({ navigation: newNav }),
      });
      const data = await res.json().catch(() => ({}));
      saved = res.ok && data.success !== false;
    } catch {
      saved = false;
    }

    if (!saved) {
      toast.error('Failed to persist navigation change. It will be lost on refresh.');
    }
  }, []);

  return {
    settings,
    setSettings,
    loadSettings,
    isSettingsLoading,
    settingsLoadFailed,
    handleUpdateSettings,
    handleRotateAiEncryptionKey,
    onToggleNav,
    INITIAL_SETTINGS,
  };
}
