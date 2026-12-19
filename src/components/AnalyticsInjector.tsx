import React, { useEffect } from 'react';
import { useLocation } from 'react-router';
import { resolveAnalyticsPageLocation } from '../utils/analyticsPrivacy';
import { analyticsTrackingAllowed, observeAnalyticsConsent } from '../utils/analyticsConsent';

interface AnalyticsSettings {
  googleAnalyticsId?: string;
  enableTracking?: boolean;
  trackPageViews?: boolean;
  trackEvents?: boolean;
  cookieConsent?: boolean;
}

interface AnalyticsInjectorProps {
  analytics?: AnalyticsSettings;
}

export const AnalyticsInjector: React.FC<AnalyticsInjectorProps> = ({ analytics }) => {
  const location = useLocation();

  useEffect(() => {
    // 1. Validation: ID must exist, tracking enabled, and ID must be valid format (Prevent XSS)
    // Allows G-XXXXXX, UA-XXXXXX, and alphanumeric characters only.
    const validIdRegex = /^[a-zA-Z0-9-_]+$/;

    if (
      !analytics?.googleAnalyticsId ||
      analytics.enableTracking === false ||
      typeof analytics.googleAnalyticsId !== 'string' ||
      !validIdRegex.test(analytics.googleAnalyticsId.trim())
    ) {
      return;
    }

    const gaId = analytics.googleAnalyticsId.trim();

    // Stop an already loaded Google tag immediately when consent is withdrawn.
    const syncConsent = () => {
      const allowed = analyticsTrackingAllowed(Boolean(analytics.cookieConsent));
      Object.assign(window, { [`ga-disable-${gaId}`]: !allowed });
      return allowed;
    };
    const stopObservingConsent = observeAnalyticsConsent(syncConsent);
    const allowed = syncConsent();

    // Authentication routes and credential-like query parameters must never reach telemetry.
    const safePageLocation = resolveAnalyticsPageLocation(window.location.href, location.pathname);
    if (!allowed || !safePageLocation) return stopObservingConsent;

    // 3. Inject Script (Idempotent)
    const scriptId = `von-ga-script-${gaId}`;
    if (!document.getElementById(scriptId)) {
      const script = document.createElement('script');
      script.id = scriptId;
      script.async = true;
      script.src = `https://www.googletagmanager.com/gtag/js?id=${gaId}`;
      document.head.appendChild(script);

      // Initialize DataLayer
      window.dataLayer = window.dataLayer || [];
      window.gtag = function () {
        // eslint-disable-next-line
        window.dataLayer?.push(arguments);
      };
      window.gtag('js', new Date());

      const config: Record<string, boolean> = {
        send_page_view: false,
      };

      window.gtag('config', gaId, config);
    }

    // 4. Track Page View (SPA)
    if (analytics.trackPageViews !== false && window.gtag) {
      window.gtag('event', 'page_view', {
        page_location: safePageLocation,
        page_path: window.location.pathname,
        page_title: document.title,
      });
    }
    return stopObservingConsent;
  }, [analytics, location]);

  return null;
};
