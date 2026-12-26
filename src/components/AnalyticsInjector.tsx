import React, { useEffect, useRef } from 'react';
import { useLocation } from 'react-router';
import { resolveAnalyticsPageLocation } from '../utils/analyticsPrivacy';
import { analyticsTrackingAllowed, observeAnalyticsConsent } from '../utils/analyticsConsent';
import { googleAnalyticsId } from '../utils/googleCodes';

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

const TITLE_WAIT_MS = 10000;

/** In-site navigation sets the new title once the article is ready. */
const onNextTitle = (listener: () => void): (() => void) => {
  const stop = () => {
    observer.disconnect();
    window.clearTimeout(timer);
  };
  const finish = () => {
    stop();
    listener();
  };
  const observer = new MutationObserver(finish);
  const title = document.querySelector('head > title');
  if (title) observer.observe(title, { childList: true, characterData: true, subtree: true });
  const timer = window.setTimeout(finish, TITLE_WAIT_MS);
  return stop;
};

export const AnalyticsInjector: React.FC<AnalyticsInjectorProps> = ({ analytics }) => {
  const location = useLocation();
  const firstLocation = useRef(location);
  const lastView = useRef('');

  // Settings refresh as a new object with the same values, so the effect depends on the values.
  const storedId = analytics?.googleAnalyticsId;
  // Only a well-formed ID reaches the script address (Prevent XSS).
  const gaId =
    analytics?.enableTracking !== false && typeof storedId === 'string'
      ? googleAnalyticsId(storedId)
      : '';
  const cookieConsent = Boolean(analytics?.cookieConsent);
  const trackPageViews = analytics?.trackPageViews !== false;

  useEffect(() => {
    if (!gaId) return;

    // Stop an already loaded Google tag immediately when consent is withdrawn.
    const syncConsent = () => {
      const allowed = analyticsTrackingAllowed(cookieConsent);
      Object.assign(window, { [`ga-disable-${gaId}`]: !allowed });
      return allowed;
    };
    const stopObservingConsent = observeAnalyticsConsent(syncConsent);
    const allowed = syncConsent();

    // Authentication routes and credential-like query parameters must never reach telemetry.
    const safePageLocation = resolveAnalyticsPageLocation(window.location.href, location.pathname);
    if (!allowed || !safePageLocation) {
      lastView.current = '';
      return stopObservingConsent;
    }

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

    // 4. Track each page once, with its own title (SPA)
    if (!trackPageViews || lastView.current === safePageLocation) return stopObservingConsent;
    const pagePath = window.location.pathname;
    const sendPageView = () => {
      lastView.current = safePageLocation;
      window.gtag?.('event', 'page_view', {
        page_location: safePageLocation,
        page_path: pagePath,
        page_title: document.title,
      });
    };
    let stopWaiting = () => {};
    if (location === firstLocation.current) sendPageView();
    else stopWaiting = onNextTitle(sendPageView);
    return () => {
      stopWaiting();
      stopObservingConsent();
    };
  }, [gaId, cookieConsent, trackPageViews, location]);

  return null;
};
