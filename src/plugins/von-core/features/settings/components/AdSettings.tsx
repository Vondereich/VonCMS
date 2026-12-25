import React from 'react';
import { SiteSettings } from '../../../../../types';
import { Layout, Image, ExternalLink, Zap, Info, ShieldCheck, HelpCircle } from 'lucide-react';

interface AdSettingsProps {
  settings: SiteSettings;
  onChange: import('../../../../../types').SettingsFieldChange<SiteSettings['ads']>;
}

function BannerSnippetGuidance() {
  return (
    <>
      <li>
        <strong className="mb-0.5 block text-slate-700 dark:text-slate-300">Source</strong>
        Paste the provider snippet exactly as supplied.
      </li>
      <li>
        <strong className="mb-0.5 block text-slate-700 dark:text-slate-300">Center a banner</strong>
        If a banner appears left-aligned, wrap the full provider snippet like this.
        <pre className="mt-2 rounded-md border border-slate-200 bg-white p-2 text-slate-700 whitespace-pre-wrap wrap-anywhere dark:border-admin-border dark:bg-admin-panel dark:text-slate-200">
          <code>
            {'<div style="text-align: center;">\n  <!-- Paste the ad snippet here. -->\n</div>'}
          </code>
        </pre>
      </li>
    </>
  );
}

export const AdSettings: React.FC<AdSettingsProps> = ({ settings, onChange }) => {
  return (
    <div className="bg-slate-50 dark:bg-admin-canvas/50 rounded-xl p-6 space-y-8 animate-fade-in max-w-6xl mx-auto">
      <aside
        id="adsettings-public-notice"
        aria-label="Public ad code"
        className="rounded-xl border border-amber-200 bg-amber-50 p-4 text-sm text-amber-950 dark:border-amber-800 dark:bg-amber-950/40 dark:text-amber-100"
      >
        <p className="flex flex-wrap items-center gap-2 font-semibold">
          <Info size={16} aria-hidden="true" /> Ad code is public
          <span className="rounded-full bg-amber-100 px-2 py-0.5 text-xs dark:bg-amber-900">
            Public
          </span>
        </p>
        <p className="mt-2">
          Saved ad snippets and URLs are included in public site data and can be read through
          browser developer tools, even when an ad slot is disabled. Never paste private API keys,
          passwords or access tokens here. Use Settings &gt; API for your Gemini key.
        </p>
        <p className="mt-2 text-xs">
          AdSense publisher IDs are public identifiers, not secret keys.
        </p>
      </aside>

      {/* GLOBAL SWITCH */}
      <div className="bg-white dark:bg-admin-panel p-6 rounded-2xl border border-slate-200 dark:border-admin-border shadow-xs flex items-center justify-between">
        <div className="flex items-center gap-3">
          <div className="p-2 bg-blue-100 dark:bg-admin-hover-strong/30 text-blue-600 dark:text-blue-400 rounded-lg">
            <Zap size={20} />
          </div>
          <div>
            <h3 className="text-sm font-bold text-slate-800 dark:text-white">Master Ad Switch</h3>
            <p className="text-xs text-slate-500 dark:text-gray-400">
              Controls Header, In-feed, Popup, and the built-in AdSense loader
            </p>
          </div>
        </div>
        <label className="relative inline-flex items-center cursor-pointer">
          <input
            id="adsettings-27"
            name="adsettings27"
            type="checkbox"
            aria-label="Master Ad Switch"
            checked={!!settings.ads.adsEnabled}
            onChange={(e) => onChange('adsEnabled', e.target.checked)}
            className="sr-only peer"
          />
          <div className="w-11 h-6 bg-slate-200 peer-focus:outline-hidden peer-focus:ring-4 peer-focus:ring-blue-300 dark:peer-focus:ring-gray-400 rounded-full peer dark:bg-admin-hover peer-checked:after:translate-x-full peer-checked:after:border-white after:content-[''] after:absolute after:top-[2px] after:left-[2px] after:bg-white after:border-slate-300 after:border after:rounded-full after:h-5 after:w-5 after:transition-all dark:border-admin-border-strong peer-checked:bg-blue-600 dark:peer-checked:bg-gray-500"></div>
        </label>
      </div>

      <div className="grid grid-cols-1 gap-6">
        {/* HEADER AD */}
        <div className="bg-white dark:bg-admin-panel p-6 rounded-2xl border border-slate-200 dark:border-admin-border shadow-xs space-y-4">
          <div className="flex items-center justify-between border-b border-slate-100 dark:border-admin-border pb-3">
            <div className="flex items-center gap-2">
              <Layout className="text-blue-500" size={18} />
              <h3 className="font-bold text-slate-800 dark:text-white">Header Ad (Top Banner)</h3>
            </div>
            <span className="bg-green-100 dark:bg-green-900/30 text-green-600 dark:text-green-400 text-[10px] font-bold px-2 py-0.5 rounded-full uppercase">
              High Visibility
            </span>
          </div>

          <div className="grid grid-cols-1 md:grid-cols-3 gap-4">
            <div className="min-w-0 md:col-span-2 md:grid">
              <textarea
                aria-label="Header ad code"
                aria-describedby="adsettings-public-notice"
                id="adsettings-52"
                name="adsettings52"
                rows={6}
                value={settings.ads.headerAd}
                onChange={(e) => onChange('headerAd', e.target.value)}
                placeholder="<!-- Paste top ad code here -->"
                className="block w-full resize-y p-3 font-mono text-xs rounded-lg border border-slate-200 dark:border-admin-border bg-slate-50 dark:bg-admin-canvas dark:text-white focus:ring-2 focus:ring-blue-500 outline-hidden transition-colors md:min-h-64 dark:focus:ring-gray-400"
              />
            </div>
            <div className="bg-slate-50 dark:bg-admin-canvas/50 p-5 rounded-xl space-y-4 border border-slate-100 dark:border-white/10">
              <div className="flex items-center gap-2 text-xs font-bold text-slate-700 dark:text-slate-300">
                <HelpCircle size={14} className="text-blue-500" />
                <span>Guidance</span>
              </div>
              <ul className="text-[11px] text-slate-500 dark:text-gray-400 space-y-3">
                <li className="flex gap-3 items-start">
                  <div>
                    <strong className="text-slate-700 dark:text-slate-300 block mb-0.5 whitespace-nowrap">
                      Header ad code
                    </strong>
                    Use responsive display or leaderboard code.
                  </div>
                </li>
                <li className="flex gap-3 items-start">
                  <div>
                    <strong className="text-slate-700 dark:text-slate-300 block mb-0.5 whitespace-nowrap">
                      Placement
                    </strong>
                    Shows above site content when the header slot is enabled.
                  </div>
                </li>
                <BannerSnippetGuidance />
                <li className="flex gap-3 items-start">
                  <div>
                    <strong className="text-slate-700 dark:text-slate-300 block mb-0.5 whitespace-nowrap">
                      Boundary
                    </strong>
                    VonCMS contains the slot; your ad network controls delivery and reporting.
                  </div>
                </li>
              </ul>
            </div>
          </div>
        </div>

        {/* IN-FEED AD */}
        <div className="bg-white dark:bg-admin-panel p-6 rounded-2xl border border-slate-200 dark:border-admin-border shadow-xs space-y-4">
          <div className="flex flex-col items-start gap-3 border-b border-slate-100 pb-3 sm:flex-row sm:items-center sm:justify-between dark:border-admin-border">
            <div className="flex items-center gap-2">
              <Image className="text-orange-500" size={18} />
              <h3 className="font-bold text-slate-800 dark:text-white">
                In-Feed Ad (Post Injection)
              </h3>
            </div>
            <div className="flex w-full flex-col items-stretch gap-2 sm:w-auto sm:flex-row sm:items-center sm:gap-3">
              <div className="flex min-w-0 items-center justify-between gap-2 sm:justify-start">
                <span className="text-[10px] font-bold text-slate-400 uppercase tracking-wider dark:text-gray-400">
                  Frequency:
                </span>
                <select
                  id="adsettings-112"
                  name="adsettings112"
                  aria-label="Selection"
                  value={settings.ads.inFeedFrequency || 6}
                  onChange={(e) => onChange('inFeedFrequency', parseInt(e.target.value))}
                  className="min-w-0 grow cursor-pointer rounded-lg border border-slate-200 bg-slate-50 px-3 py-1 text-xs font-bold text-slate-700 outline-hidden transition-all focus:ring-2 focus:ring-orange-500 sm:grow-0 dark:border-admin-border dark:bg-admin-canvas dark:text-slate-300"
                >
                  <option value={6}>Every 6 Posts</option>
                  <option value={8}>Every 8 Posts</option>
                  <option value={10}>Every 10 Posts</option>
                  <option value={12}>Every 12 Posts</option>
                </select>
              </div>
              <span className="self-start rounded-full bg-orange-100 px-2 py-0.5 text-[10px] font-bold text-orange-600 uppercase sm:self-auto dark:bg-orange-900/30 dark:text-orange-400">
                Native Placement
              </span>
            </div>
          </div>

          <div className="grid grid-cols-1 md:grid-cols-3 gap-6">
            <div className="min-w-0 md:col-span-2 md:grid">
              <textarea
                aria-label="In-feed ad code"
                aria-describedby="adsettings-public-notice"
                id="adsettings-131"
                name="adsettings131"
                rows={6}
                value={settings.ads.inFeedAd}
                onChange={(e) => onChange('inFeedAd', e.target.value)}
                placeholder="<!-- Paste native/feed ad code here -->"
                className="block w-full resize-y p-4 font-mono text-xs rounded-xl border border-slate-200 dark:border-admin-border bg-slate-50 dark:bg-admin-canvas dark:text-white focus:ring-2 focus:ring-blue-500 outline-hidden transition-colors shadow-inner md:min-h-64 dark:focus:ring-gray-400"
              />
            </div>
            <div className="bg-slate-50 dark:bg-admin-canvas/50 p-5 rounded-xl space-y-4 border border-slate-100 dark:border-white/10">
              <div className="flex items-center gap-2 text-xs font-bold text-slate-700 dark:text-slate-300">
                <Info size={14} className="text-orange-500" />
                <span>In-feed ad code</span>
              </div>
              <ul className="text-[11px] text-slate-500 dark:text-gray-400 space-y-3">
                <li className="flex gap-3 items-start">
                  <div>
                    <strong className="text-slate-700 dark:text-slate-300 block mb-0.5 whitespace-nowrap">
                      Schedule
                    </strong>
                    Runs after the selected post interval:{' '}
                    <span className="text-orange-600 dark:text-orange-400 font-bold">
                      every {settings.ads.inFeedFrequency || 6} posts
                    </span>
                    .
                  </div>
                </li>
                <li className="flex gap-3 items-start">
                  <div>
                    <strong className="text-slate-700 dark:text-slate-300 block mb-0.5 whitespace-nowrap">
                      Format
                    </strong>
                    Use in-feed/native markup or a responsive display unit.
                  </div>
                </li>
                <BannerSnippetGuidance />
                <li className="flex gap-3 items-start">
                  <div>
                    <strong className="text-slate-700 dark:text-slate-300 block mb-0.5 whitespace-nowrap">
                      Scope
                    </strong>
                    Applies to post lists only, not inside individual articles.
                  </div>
                </li>
              </ul>
            </div>
          </div>
        </div>

        {/* POPUP AD */}
        <div className="bg-white dark:bg-admin-panel p-6 rounded-2xl border border-slate-200 dark:border-admin-border shadow-xs space-y-4">
          <div className="flex items-center justify-between border-b border-slate-100 dark:border-admin-border pb-3">
            <div className="flex items-center gap-3">
              <ExternalLink className="text-purple-500" size={18} />
              <div>
                <h3 className="font-bold text-slate-800 dark:text-white leading-tight">
                  Popup Ad (Interstitial)
                </h3>
                <p className="text-[10px] text-slate-400 font-normal dark:text-gray-400">
                  Displayed as an overlay on page load
                </p>
              </div>
            </div>
            <label className="relative inline-flex items-center cursor-pointer scale-90">
              <input
                id="adsettings-196"
                name="adsettings196"
                type="checkbox"
                aria-label="Enable popup ads"
                checked={settings.ads.popupEnabled}
                onChange={(e) => onChange('popupEnabled', e.target.checked)}
                className="sr-only peer"
              />
              <div className="w-11 h-6 bg-slate-200 peer-focus:outline-hidden rounded-full peer dark:bg-admin-hover peer-checked:after:translate-x-full peer-checked:after:border-white after:content-[''] after:absolute after:top-[2px] after:left-[2px] after:bg-white after:border-slate-300 after:border after:rounded-full after:h-5 after:w-5 after:transition-all dark:border-admin-border-strong peer-checked:bg-purple-600"></div>
            </label>
          </div>

          <div className="grid grid-cols-1 md:grid-cols-3 gap-6">
            <div className="min-w-0 md:col-span-2 md:grid">
              <textarea
                id="adsettings-208"
                name="adsettings208"
                aria-label="Popup ad code"
                aria-describedby="adsettings-public-notice"
                rows={4}
                value={settings.ads.popupAd}
                onChange={(e) => onChange('popupAd', e.target.value)}
                placeholder="<!-- Paste popup/interstitial script here -->"
                className="block w-full resize-y p-4 font-mono text-xs rounded-xl border border-slate-200 dark:border-admin-border bg-slate-50 dark:bg-admin-canvas dark:text-white focus:ring-2 focus:ring-purple-500 outline-hidden transition-colors shadow-inner md:min-h-64"
              />
            </div>
            <div className="bg-slate-50 dark:bg-admin-canvas/50 p-5 rounded-xl space-y-4 border border-slate-100 dark:border-white/10">
              <div className="flex items-center gap-2 text-xs font-bold text-slate-700 dark:text-slate-300">
                <ShieldCheck size={14} className="text-purple-500" />
                <span>Popup ad code</span>
              </div>
              <ul className="text-[11px] text-slate-500 dark:text-gray-400 space-y-3">
                <li className="flex gap-3 items-start">
                  <div>
                    <strong className="text-slate-700 dark:text-slate-300 block mb-0.5 whitespace-nowrap">
                      Safety
                    </strong>
                    Use a trusted provider. Configure any required ad consent with that provider;
                    the analytics consent banner does not control these snippets.
                  </div>
                </li>
                <li className="flex gap-3 items-start">
                  <div>
                    <strong className="text-slate-700 dark:text-slate-300 block mb-0.5 whitespace-nowrap">
                      Timing
                    </strong>
                    Prefer provider-side delay controls instead of redirect behavior.
                  </div>
                </li>
                <li className="flex gap-3 items-start">
                  <div>
                    <strong className="text-slate-700 dark:text-slate-300 block mb-0.5 whitespace-nowrap">
                      Scope
                    </strong>
                    Runs only when popup ads are enabled.
                  </div>
                </li>
                <li className="flex gap-3 items-start">
                  <div>
                    <strong className="text-slate-700 dark:text-slate-300 block mb-0.5 whitespace-nowrap">
                      AdSense
                    </strong>
                    Google does not allow AdSense in popups. Use Header, In-feed or a sidebar
                    widget.
                  </div>
                </li>
              </ul>
            </div>
          </div>
        </div>
      </div>
    </div>
  );
};
