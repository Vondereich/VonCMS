import React, {
  createContext,
  useCallback,
  useContext,
  useEffect,
  useMemo,
  useRef,
  useState,
} from 'react';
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

// Decline and Accept share one size so that neither choice is harder to pick.
const choiceButton =
  'min-h-10 flex-1 rounded-md border px-4 text-sm font-medium transition-colors md:min-h-8 md:w-24 md:flex-none';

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
          className="fixed inset-x-0 bottom-0 z-100 border-t border-slate-200 bg-white px-4 py-2 shadow-lg animate-fade-in-up dark:border-slate-700 dark:bg-slate-900"
          onKeyDown={(event) => {
            if (reopened && event.key === 'Escape') closePreferences();
          }}
        >
          <div className="mx-auto flex max-w-6xl flex-col gap-2 md:flex-row md:items-center md:justify-between md:gap-6">
            <div className="text-[13px] leading-snug text-slate-600 dark:text-slate-300">
              <p>
                We use optional analytics cookies to understand site traffic. Change your choice any
                time in Cookie preferences.
              </p>
              {error && (
                <p role="alert" className="mt-1 text-red-600 dark:text-red-400">
                  {error}
                </p>
              )}
            </div>

            <div className="flex shrink-0 items-center gap-2">
              <button
                ref={declineButton}
                type="button"
                onClick={() => handleDecision(false)}
                className={`${choiceButton} border-slate-300 text-slate-700 hover:bg-slate-100 dark:border-slate-600 dark:text-slate-200 dark:hover:bg-slate-800`}
              >
                Decline
              </button>
              <button
                type="button"
                onClick={() => handleDecision(true)}
                className={`${choiceButton} border-blue-600 bg-blue-600 text-white hover:bg-blue-700`}
              >
                Accept
              </button>
              {reopened && (
                <button
                  type="button"
                  onClick={closePreferences}
                  className="min-h-10 rounded px-3 text-sm text-slate-600 hover:underline md:min-h-8 dark:text-slate-300"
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
