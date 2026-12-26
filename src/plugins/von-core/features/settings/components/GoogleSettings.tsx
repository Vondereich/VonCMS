import React from 'react';
import { SiteSettings } from '../../../../../types';
import { BarChart3, DollarSign, Search, CheckCircle, HelpCircle } from 'lucide-react';
import { isSystemPluginActive } from '../../../../../utils/pluginRuntime';
import {
  adsensePublisher,
  googleAnalyticsId,
  isAdsensePublisher,
  isSearchConsoleToken,
  searchConsoleToken,
} from '../../../../../utils/googleCodes';

interface GoogleSettingsProps {
  settings: SiteSettings;
  onChange: import('../../../../../types').SettingsFieldChange<SiteSettings>;
}

const CheckCodeBadge = () => (
  <span className="flex items-center gap-1 text-xs font-bold text-amber-700 bg-amber-100 dark:bg-amber-900/20 dark:text-amber-400 px-2 py-1 rounded-full">
    <HelpCircle size={12} /> CHECK CODE
  </span>
);

/** Explains what the site uses when it differs from the pasted text, or how to correct it. */
const CodeNote: React.FC<{ value: string; used: string; valid: boolean; hint: string }> = ({
  value,
  used,
  valid,
  hint,
}) => {
  if (!value.trim() || (valid && used === value)) return null;
  return (
    <p role="status" className="text-xs text-slate-500 mt-2 dark:text-gray-400">
      {valid ? (
        <>
          Used on the site as <code>{used}</code>
        </>
      ) : (
        hint
      )}
    </p>
  );
};

export const GoogleSettings: React.FC<GoogleSettingsProps> = ({ settings, onChange }) => {
  const canManageAnalytics = settings._canManageSecrets === true;
  // Helpers to update nested state safely
  const updateSeo: import('../../../../../types').SettingsFieldChange<
    NonNullable<SiteSettings['seo']>
  > = (key, value) => {
    onChange('seo', { ...settings.seo, [key]: value });
  };

  const updateAds: import('../../../../../types').SettingsFieldChange<SiteSettings['ads']> = (
    key,
    value
  ) => {
    onChange('ads', { ...settings.ads, [key]: value });
  };

  const updateAnalytics: import('../../../../../types').SettingsFieldChange<
    NonNullable<SiteSettings['analytics']>
  > = (key, value) => {
    if (!canManageAnalytics) return;
    // Analytics might be undefined initially
    const currentAnalytics = settings.analytics || { enableTracking: true };
    onChange('analytics', { ...currentAnalytics, [key]: value });
  };

  const googleVerification = settings.seo?.googleSearchConsole || '';
  const analyticsId = settings.analytics?.googleAnalyticsId || '';
  const analyticsPluginActive = isSystemPluginActive(settings, 'vp_analytics');
  const analyticsInactive = !analyticsPluginActive || settings.analytics?.enableTracking === false;
  const adsenseId = settings.ads?.adsenseVerification || '';
  const verificationToken = searchConsoleToken(googleVerification);
  const verificationValid = isSearchConsoleToken(verificationToken);
  const measurementId = googleAnalyticsId(analyticsId);
  const publisherId = adsensePublisher(adsenseId);
  const publisherValid = isAdsensePublisher(publisherId);

  return (
    <div className="space-y-8 animate-fade-in max-w-4xl mx-auto">
      {/* Header */}
      <div className="flex items-center gap-4 border-b border-slate-200 dark:border-admin-border pb-6">
        <div className="w-16 h-16 bg-white dark:bg-admin-panel rounded-2xl shadow-xs border border-slate-200 dark:border-admin-border flex items-center justify-center">
          <svg viewBox="0 0 24 24" className="w-8 h-8" xmlns="http://www.w3.org/2000/svg">
            <path
              d="M22.56 12.25c0-.78-.07-1.53-.2-2.25H12v4.26h5.92c-.26 1.37-1.04 2.53-2.21 3.31v2.77h3.57c2.08-1.92 3.28-4.74 3.28-8.09z"
              fill="#4285F4"
            />
            <path
              d="M12 23c2.97 0 5.46-.98 7.28-2.66l-3.57-2.77c-.98.66-2.23 1.06-3.71 1.06-2.86 0-5.29-1.93-6.16-4.53H2.18v2.84C3.99 20.53 7.7 23 12 23z"
              fill="#34A853"
            />
            <path
              d="M5.84 14.09c-.22-.66-.35-1.36-.35-2.09s.13-1.43.35-2.09V7.07H2.18C1.43 8.55 1 10.22 1 12s.43 3.45 1.18 4.93l2.85-2.84z"
              fill="#FBBC05"
            />
            <path
              d="M12 5.38c1.62 0 3.06.56 4.21 1.64l3.15-3.15C17.45 2.09 14.97 1 12 1 7.7 1 3.99 3.47 2.18 7.07l3.66 2.84c.87-2.6 3.3-4.53 6.16-4.53z"
              fill="#EA4335"
            />
          </svg>
        </div>
        <div>
          <h2 className="text-2xl font-bold text-slate-900 dark:text-white">
            Google Services Integration
          </h2>
          <p className="text-slate-500 dark:text-gray-400">
            Manage your Search Console, Analytics, and AdSense configuration in one place.
          </p>
        </div>
      </div>

      <aside
        aria-label="Public Google identifiers"
        className="rounded-xl border border-slate-200 bg-slate-50 p-4 text-sm text-slate-700 dark:border-admin-border dark:bg-admin-panel dark:text-slate-200"
      >
        <p className="font-semibold">Public identifiers, not private API keys</p>
        <p className="mt-2">
          Site verification codes, Analytics measurement IDs and AdSense publisher IDs are meant for
          public site integration and can be read in browser developer tools. Do not enter private
          API keys, passwords or access tokens here. Use Settings &gt; API for your Gemini key.
        </p>
      </aside>

      {/* 1. Google Search Console & SEO */}
      <section className="bg-white dark:bg-admin-panel rounded-xl shadow-xs border border-slate-200 dark:border-admin-border overflow-hidden">
        <div className="p-6 border-b border-slate-100 dark:border-admin-border flex justify-between items-center bg-blue-50/50 dark:bg-admin-hover-strong/10">
          <div className="flex items-center gap-3">
            <div className="p-2 bg-blue-100 dark:bg-admin-hover-strong/30 rounded-lg text-blue-600 dark:text-blue-400">
              <Search size={20} />
            </div>
            <div>
              <h3 className="font-bold text-slate-900 dark:text-white">Search Console (SEO)</h3>
              <p className="text-xs text-slate-500 dark:text-gray-400">
                Verify your site ownership with Google.
              </p>
            </div>
          </div>
          {googleVerification.trim() && !verificationValid ? (
            <CheckCodeBadge />
          ) : googleVerification.trim() ? (
            <span className="flex items-center gap-1 text-xs font-bold text-green-600 bg-green-100 dark:bg-green-900/20 px-2 py-1 rounded-full">
              <CheckCircle size={12} /> CONFIGURED
            </span>
          ) : (
            <span className="flex items-center gap-1 text-xs font-bold text-slate-400 bg-slate-100 dark:bg-admin-hover px-2 py-1 rounded-full dark:text-gray-400">
              NOT CONFIGURED
            </span>
          )}
        </div>
        <div className="p-6 space-y-4">
          <div>
            <span className="block text-sm font-bold text-slate-700 dark:text-slate-300 mb-2">
              Google Site Verification Code
            </span>
            <div className="relative">
              <input
                aria-label="Google Site Verification Code"
                id="googlesettings-92"
                name="googlesettings92"
                type="text"
                value={googleVerification}
                onChange={(e) => updateSeo('googleSearchConsole', e.target.value)}
                placeholder="e.g. Jm4Wpi-T25Q4Te4kL..."
                className="w-full pl-10 pr-4 py-3 border border-slate-200 dark:border-admin-border rounded-lg dark:bg-admin-canvas dark:text-white font-mono text-sm focus:ring-2 focus:ring-blue-500 outline-hidden dark:focus:ring-gray-400"
              />
              <Search
                className="absolute left-3 top-3.5 text-slate-400 dark:text-gray-400"
                size={16}
              />
            </div>
            <CodeNote
              value={googleVerification}
              used={verificationToken}
              valid={verificationValid}
              hint="Google cannot read this code. In Search Console, choose the HTML tag method and paste that tag."
            />
            <p className="text-xs text-slate-500 mt-2 flex items-center gap-1 dark:text-gray-400">
              <HelpCircle size={12} />
              <span>
                Paste the full meta tag or just the verification code from{' '}
                <a
                  href="https://search.google.com/search-console"
                  target="_blank"
                  rel="noopener noreferrer"
                  className="text-blue-600 hover:underline"
                >
                  Google Search Console
                </a>
                .
              </span>
            </p>
            <p className="text-xs text-slate-500 mt-2 dark:text-gray-400">
              A configured code does not confirm ownership verification. Complete verification in
              Google Search Console.
            </p>
          </div>
        </div>
      </section>

      {/* 2. Google Analytics 4 */}
      <fieldset
        aria-label="Google Analytics settings"
        disabled={!canManageAnalytics}
        className="min-w-0 bg-white dark:bg-admin-panel rounded-xl shadow-xs border border-slate-200 dark:border-admin-border overflow-hidden disabled:opacity-70"
      >
        <div className="p-6 border-b border-slate-100 dark:border-admin-border flex justify-between items-center bg-orange-50/50 dark:bg-orange-900/10">
          <div className="flex items-center gap-3">
            <div className="p-2 bg-orange-100 dark:bg-orange-900/30 rounded-lg text-orange-600 dark:text-orange-400">
              <BarChart3 size={20} />
            </div>
            <div>
              <h3 className="font-bold text-slate-900 dark:text-white">Google Analytics 4</h3>
              <p className="text-xs text-slate-500 dark:text-gray-400">
                Track visitor traffic and behavior.
              </p>
            </div>
          </div>
          {analyticsId.trim() && !measurementId ? (
            <CheckCodeBadge />
          ) : analyticsId.trim() ? (
            <span
              className={`flex items-center gap-1 text-xs font-bold px-2 py-1 rounded-full ${analyticsInactive ? 'text-slate-500 bg-slate-100 dark:bg-admin-hover dark:text-gray-400' : 'text-green-600 bg-green-100 dark:bg-green-900/20'}`}
            >
              <CheckCircle size={12} />
              {!analyticsPluginActive
                ? 'PLUGIN INACTIVE'
                : settings.analytics?.enableTracking === false
                  ? 'TRACKING DISABLED'
                  : 'CONFIGURED'}
            </span>
          ) : (
            <span className="flex items-center gap-1 text-xs font-bold text-slate-400 bg-slate-100 dark:bg-admin-hover px-2 py-1 rounded-full dark:text-gray-400">
              NOT CONFIGURED
            </span>
          )}
        </div>
        <div className="p-6 space-y-4">
          {analyticsId.trim() && !analyticsPluginActive && (
            <p role="status" className="text-sm text-slate-600 dark:text-gray-400">
              This ID is saved, but tracking is inactive. Activate VonAnalytics in Extensions &gt;
              Plugins to enable Google Analytics.
            </p>
          )}
          {!canManageAnalytics && (
            <p role="status" className="text-sm text-slate-600 dark:text-gray-400">
              Read-only. Only the Primary Admin can change analytics settings.
            </p>
          )}
          <div>
            <span className="block text-sm font-bold text-slate-700 dark:text-slate-300 mb-2">
              Measurement ID (G-Tag)
            </span>
            <div className="relative">
              <input
                id="googlesettings-148"
                name="googlesettings148"
                aria-label="Measurement ID (G-Tag)"
                type="text"
                disabled={!canManageAnalytics}
                value={analyticsId}
                onChange={(e) => updateAnalytics('googleAnalyticsId', e.target.value)}
                placeholder="e.g. G-12345678"
                className="w-full pl-10 pr-4 py-3 border border-slate-200 dark:border-admin-border rounded-lg dark:bg-admin-canvas dark:text-white font-mono text-sm focus:ring-2 focus:ring-orange-500 outline-hidden"
              />
              <BarChart3
                className="absolute left-3 top-3.5 text-slate-400 dark:text-gray-400"
                size={16}
              />
            </div>
            <CodeNote
              value={analyticsId}
              used={measurementId}
              valid={measurementId !== ''}
              hint="No measurement ID found, so nothing is tracked. Enter the ID that starts with G- from your Google Analytics web stream. Google retired UA- IDs."
            />
          </div>

          <p className="text-xs text-slate-500 dark:text-gray-400">
            Status reflects this site's configuration, not confirmed Google data delivery. Tracking
            also follows the site's analytics consent settings.
          </p>

          <div className="flex flex-col sm:flex-row gap-4 pt-2">
            <label
              className={`flex items-center gap-2 ${canManageAnalytics ? 'cursor-pointer' : 'cursor-not-allowed'}`}
            >
              <input
                id="googlesettings-161"
                name="googlesettings161"
                type="checkbox"
                disabled={!canManageAnalytics}
                checked={settings.analytics?.enableTracking ?? true}
                onChange={(e) => updateAnalytics('enableTracking', e.target.checked)}
                className="w-4 h-4 text-orange-600 rounded-sm focus:ring-orange-500 dark:accent-gray-400"
              />
              <span className="text-sm text-slate-700 dark:text-slate-300">Enable Tracking</span>
            </label>
          </div>
          <p className="text-xs text-slate-500 dark:text-gray-400">
            GA4 manages IP handling through Google's service and privacy controls. The legacy IP
            masking option is no longer shown here; it was not a GDPR compliance switch. Review{' '}
            <a
              href="https://support.google.com/analytics/answer/9019185?hl=en"
              target="_blank"
              rel="noopener noreferrer"
              className="text-orange-600 hover:underline"
            >
              Google's privacy controls
            </a>{' '}
            alongside your site's consent requirements.
          </p>
        </div>
      </fieldset>

      {/* 3. Google AdSense */}
      <section className="bg-white dark:bg-admin-panel rounded-xl shadow-xs border border-slate-200 dark:border-admin-border overflow-hidden">
        <div className="p-6 border-b border-slate-100 dark:border-admin-border flex justify-between items-center bg-green-50/50 dark:bg-green-900/10">
          <div className="flex items-center gap-3">
            <div className="p-2 bg-green-100 dark:bg-green-900/30 rounded-lg text-green-600 dark:text-green-400">
              <DollarSign size={20} />
            </div>
            <div>
              <h3 className="font-bold text-slate-900 dark:text-white">Google AdSense</h3>
              <p className="text-xs text-slate-500 dark:text-gray-400">
                Monetize your content with ads.
              </p>
            </div>
          </div>
          {adsenseId.trim() && !publisherValid ? (
            <CheckCodeBadge />
          ) : adsenseId.trim() ? (
            <span className="flex items-center gap-1 text-xs font-bold text-green-600 bg-green-100 dark:bg-green-900/20 px-2 py-1 rounded-full">
              <CheckCircle size={12} /> CONFIGURED
            </span>
          ) : (
            <span className="flex items-center gap-1 text-xs font-bold text-slate-400 bg-slate-100 dark:bg-admin-hover px-2 py-1 rounded-full dark:text-gray-400">
              NOT CONFIGURED
            </span>
          )}
        </div>
        <div className="p-6 space-y-4">
          <div>
            <span className="block text-sm font-bold text-slate-700 dark:text-slate-300 mb-2">
              Overview Settings
            </span>
            <div className="bg-slate-50 dark:bg-admin-canvas/50 p-4 rounded-lg text-sm text-slate-600 dark:text-gray-400 mb-4 border border-slate-100 dark:border-white/10">
              <p>
                To configure Header, In-feed, and Popup placements, please visit the{' '}
                <strong>Ads</strong> tab.
              </p>
            </div>

            <span className="block text-sm font-bold text-slate-700 dark:text-slate-300 mb-2">
              Publisher ID / Verification Code
            </span>
            <div className="relative">
              <input
                id="googlesettings-223"
                name="googlesettings223"
                aria-label="Publisher ID / Verification Code"
                type="text"
                value={adsenseId}
                onChange={(e) => updateAds('adsenseVerification', e.target.value)}
                placeholder="e.g. pub-1234567890123456"
                className="w-full pl-10 pr-4 py-3 border border-slate-200 dark:border-admin-border rounded-lg dark:bg-admin-canvas dark:text-white font-mono text-sm focus:ring-2 focus:ring-green-500 outline-hidden"
              />
              <DollarSign
                className="absolute left-3 top-3.5 text-slate-400 dark:text-gray-400"
                size={16}
              />
            </div>
            <CodeNote
              value={adsenseId}
              used={publisherId}
              valid={publisherValid}
              hint="Ads cannot load with this ID. Enter the publisher ID from AdSense: pub- followed by 16 digits."
            />
            <p className="text-xs text-slate-500 mt-2 dark:text-gray-400">
              The verification tag is added to the <code>&lt;head&gt;</code>. The AdSense loader
              runs only when Master Ad Switch is enabled, and not on login, admin or 404 pages. A
              saved ID does not confirm Google approval or ad delivery.
            </p>
          </div>
        </div>
      </section>
    </div>
  );
};
