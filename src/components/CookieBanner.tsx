import React, {
  createContext,
  useCallback,
  useContext,
  useEffect,
  useMemo,
  useRef,
  useState,
} from 'react';
import { Cookie } from 'lucide-react';
import {
  notifyAnalyticsConsentChange,
  readAnalyticsConsent,
  writeAnalyticsConsent,
} from '../utils/analyticsConsent';

interface CookiePreferencesContextValue {
  showBanner: boolean;
  openPreferences: (button: HTMLButtonElement) => void;
}
const CookiePreferencesContext = createContext<CookiePreferencesContextValue | null>(null);

export function CookiePreferencesButton({
  className = '',
  style,
}: {
  className?: string;
  style?: React.CSSProperties;
}) {
  const preferences = useContext(CookiePreferencesContext);
  if (!preferences) return null;
  return (
    <button
      type="button"
      aria-expanded={preferences.showBanner}
      aria-controls={preferences.showBanner ? 'von-cookie-preferences' : undefined}
      onClick={(event) => preferences.openPreferences(event.currentTarget)}
      className={'cursor-pointer hover:underline focus-visible:outline ' + className}
      style={style}
    >
      Cookie preferences
    </button>
  );
}

interface CookieBannerProps {
  cookieConsentRequired: boolean;
  children: React.ReactNode;
}

export const CookieBanner: React.FC<CookieBannerProps> = ({ cookieConsentRequired, children }) => {
  const [showBanner, setShowBanner] = useState(false);
  const [reopened, setReopened] = useState(false);
  const [error, setError] = useState('');
  const preferencesButton = useRef<HTMLButtonElement>(null);
  const declineButton = useRef<HTMLButtonElement>(null);

  useEffect(() => {
    setShowBanner(cookieConsentRequired && readAnalyticsConsent() === 'unset');
    setReopened(false);
    setError('');
  }, [cookieConsentRequired]);

  useEffect(() => {
    if (showBanner && reopened) declineButton.current?.focus();
  }, [showBanner, reopened]);

  const openPreferences = useCallback((button: HTMLButtonElement) => {
    preferencesButton.current = button;
    setError('');
    setReopened(true);
    setShowBanner(true);
  }, []);

  const preferences = useMemo(
    () => (cookieConsentRequired ? { showBanner, openPreferences } : null),
    [cookieConsentRequired, showBanner, openPreferences]
  );

  const closePreferences = () => {
    setShowBanner(false);
    setReopened(false);
    setError('');
    if (reopened) preferencesButton.current?.focus();
  };

  const handleDecision = (accepted: boolean) => {
    const previous = readAnalyticsConsent();
    const next = accepted ? 'accepted' : 'declined';
    try {
      writeAnalyticsConsent(accepted);
      if (readAnalyticsConsent() !== next) {
        throw new Error('Preference cookie was not saved');
      }
    } catch {
      setError('Your cookie preference could not be saved. Please check your browser settings.');
      return;
    }
    notifyAnalyticsConsentChange();
    closePreferences();
    // Reload when enabling analytics or withdrawing previous consent to unload the old tag.
    if (previous !== next && (accepted || previous === 'accepted')) window.location.reload();
  };

  return (
    <CookiePreferencesContext.Provider value={preferences}>
      {children}
      {cookieConsentRequired && showBanner && (
        <div
          id="von-cookie-preferences"
          role="region"
          aria-label="Cookies & Privacy"
          className="fixed bottom-0 left-0 right-0 z-100 p-4 animate-fade-in-up"
          onKeyDown={(event) => {
            if (reopened && event.key === 'Escape') closePreferences();
          }}
        >
          <div className="max-w-6xl mx-auto bg-white dark:bg-slate-900 rounded-xl shadow-2xl border border-slate-200 dark:border-slate-800 p-6 flex flex-col md:flex-row items-start md:items-center justify-between gap-6">
            <div className="flex items-start gap-4">
              <div className="p-3 bg-blue-100 dark:bg-blue-900/30 rounded-lg text-blue-600 dark:text-blue-400">
                <Cookie size={28} />
              </div>
              <div>
                <h3 className="text-lg font-bold text-slate-900 dark:text-white mb-1">
                  Cookies & Privacy
                </h3>
                <p className="text-slate-600 dark:text-slate-400 text-sm max-w-2xl leading-relaxed">
                  We use optional analytics cookies to understand site traffic. Choose Accept to
                  allow visitor analytics, or Decline to continue without visitor analytics. Change
                  your choice at any time using Cookie preferences.
                </p>
                {error && (
                  <p role="alert" className="mt-2 text-sm text-red-600 dark:text-red-400">
                    {error}
                  </p>
                )}
              </div>
            </div>

            <div className="flex flex-wrap items-center gap-3 w-full md:w-auto">
              <button
                ref={declineButton}
                type="button"
                onClick={() => handleDecision(false)}
                className="flex-1 md:flex-none px-6 py-2.5 text-slate-600 dark:text-slate-300 font-medium hover:bg-slate-100 dark:hover:bg-slate-800 rounded-lg transition-colors border border-slate-200 dark:border-slate-700"
              >
                Decline
              </button>
              <button
                type="button"
                onClick={() => handleDecision(true)}
                className="flex-1 md:flex-none px-8 py-2.5 bg-blue-600 hover:bg-blue-700 text-white font-bold rounded-lg transition-all shadow-lg shadow-blue-600/30"
              >
                Accept
              </button>
              {reopened && (
                <button
                  type="button"
                  onClick={closePreferences}
                  className="rounded px-3 py-2.5 text-sm text-slate-600 dark:text-slate-300 hover:underline"
                >
                  Cancel
                </button>
              )}
            </div>
          </div>
        </div>
      )}
    </CookiePreferencesContext.Provider>
  );
};
