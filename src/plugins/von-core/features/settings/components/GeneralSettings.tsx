import React, { useState } from 'react';
import toast from 'react-hot-toast';

import { HeaderIdentityMode, SiteSettings } from '../../../../../types';
import { API } from '../../../../../config/site.config';
import { getAuthHeader } from '../../../../../config/auth.config';
import { vonFetch, getErrorMessage } from '../../../../../utils/api';
import {
  DEFAULT_SITE_DATE_FORMAT,
  SITE_DATE_FORMAT_OPTIONS,
  resolveHeaderIdentityMode,
} from '../../../../../utils/siteUtils';
import { getTimeZoneOptions } from '../../../../../utils/timeZones';
import { Upload, Image as ImageIcon, Loader2 } from 'lucide-react';
import { AdminPalettePicker } from './AdminPalettePicker';

interface GeneralSettingsProps {
  settings: SiteSettings;
  onChange: import('../../../../../types').SettingsFieldChange<SiteSettings>;
  canManageSecrets?: boolean;
}

export const GeneralSettings: React.FC<GeneralSettingsProps> = ({
  settings,
  onChange,
  canManageSecrets = false,
}) => {
  const [uploading, setUploading] = useState<
    'logo' | 'favicon' | 'ogImage' | 'ogImageSquare' | null
  >(null);

  const [sendingTestEmail, setSendingTestEmail] = useState(false);

  const handleSendTestEmail = async () => {
    setSendingTestEmail(true);
    try {
      const res = await vonFetch(API.sendTestEmail, { method: 'POST' });
      const data = await res.json().catch(() => null);
      if (data?.success !== true) throw new Error(data?.error || 'Test email was not sent.');
      toast.success(data.message, { duration: 8000 });
    } catch (error) {
      toast.error(getErrorMessage(error), { duration: 10000 });
    } finally {
      setSendingTestEmail(false);
    }
  };

  const headerIdentityMode = resolveHeaderIdentityMode(settings);

  const handleHeaderIdentityModeChange = (event: React.ChangeEvent<HTMLSelectElement>) => {
    const mode = event.target.value as HeaderIdentityMode;
    onChange('headerIdentityMode', mode);
    onChange('useLogoAsTitle', mode === 'logo_only');
  };

  const handleFileUpload = async (
    e: React.ChangeEvent<HTMLInputElement>,
    type: 'logo' | 'favicon' | 'ogImage' | 'ogImageSquare'
  ) => {
    const file = e.target.files?.[0];
    if (!file) return;

    setUploading(type);
    const formData = new FormData();
    formData.append('file', file);
    formData.append('context', 'system');
    formData.append('systemImageType', type);

    try {
      const endpoint = API.uploadFile;

      const res = await vonFetch(endpoint, {
        method: 'POST',
        headers: {
          ...(getAuthHeader() ? { Authorization: getAuthHeader() } : {}),
        },
        body: formData,
      });

      const data = await res.json().catch(() => null);

      if (!res.ok) {
        throw new Error(data?.error || `Upload failed with status: ${res.status}`);
      }

      if (data && data.success && data.url) {
        let key: 'logoUrl' | 'faviconUrl' | 'ogImageUrl' | 'ogImageSquareUrl' = 'logoUrl';
        if (type === 'favicon') key = 'faviconUrl';
        if (type === 'ogImage') key = 'ogImageUrl';
        if (type === 'ogImageSquare') key = 'ogImageSquareUrl';

        onChange(key, data.url);
        toast.success('Image uploaded successfully');
      } else {
        throw new Error(data?.error || 'Unknown upload error');
      }
    } catch (error) {
      console.error('Upload error:', error);
      // Show the actual error message from server if available
      toast.error(getErrorMessage(error, 'Failed to upload file. Check console.'));
    } finally {
      setUploading(null);
      // Reset input
      e.target.value = '';
    }
  };

  const handlePostsPerPageBlur = (event: React.FocusEvent<HTMLInputElement>) => {
    let val = parseInt(event.currentTarget.value, 10);

    if (isNaN(val) || val < 6) {
      val = 6;
      toast.error('Minimum posts per page is 6');
    } else if (val > 50) {
      val = 50;
      toast.error('Maximum posts per page is 50');
    }

    onChange('postsPerPage', val);
  };

  return (
    <div className="bg-white dark:bg-admin-panel rounded-xl shadow-xs border border-slate-200 dark:border-admin-border p-6 space-y-6 animate-fade-in">
      <h3 className="text-lg font-semibold text-slate-900 dark:text-white border-b border-slate-100 dark:border-admin-border pb-2">
        Site Information
      </h3>
      <div className="grid grid-cols-1 md:grid-cols-2 gap-6">
        <div className="md:col-span-2">
          <span className="block text-sm font-bold text-slate-700 dark:text-slate-300 mb-2">
            Website Name
          </span>
          <input
            aria-label="Website Name"
            id="generalsettings-107"
            name="generalsettings107"
            type="text"
            value={settings.siteName}
            onChange={(e) => onChange('siteName', e.target.value)}
            className="w-full p-3 rounded-lg border border-slate-300 dark:border-admin-border-strong bg-slate-50 dark:bg-admin-canvas dark:text-white text-lg font-medium"
            placeholder="E.g. My Awesome Blog"
          />
          <p className="text-xs text-slate-500 mt-1 dark:text-gray-400">
            This name will appear in the header and browser tab.
          </p>
        </div>
        <div className="md:col-span-2">
          <span className="block text-sm font-bold text-slate-700 dark:text-slate-300 mb-2">
            Site Description (SEO)
          </span>
          <textarea
            id="generalsettings-122"
            name="generalsettings122"
            aria-label="Site Description (SEO)"
            rows={3}
            value={settings.siteDescription}
            onChange={(e) => onChange('siteDescription', e.target.value)}
            className="w-full p-3 rounded-lg border border-slate-300 dark:border-admin-border-strong bg-slate-50 dark:bg-admin-canvas dark:text-white"
            placeholder="E.g. Portal sharing knowledge about technology..."
          />
        </div>
        <div className="md:col-span-2">
          <span className="block text-sm font-bold text-slate-700 dark:text-slate-300 mb-2">
            Site Tagline
          </span>
          <input
            aria-label="Site Tagline"
            id="generalsettings-134"
            name="generalsettings134"
            type="text"
            value={settings.siteTagline || ''}
            onChange={(e) => onChange('siteTagline', e.target.value)}
            className="w-full p-3 rounded-lg border border-slate-300 dark:border-admin-border-strong bg-slate-50 dark:bg-admin-canvas dark:text-white text-lg"
            placeholder="E.g. Think. Create. Share."
          />
          <p className="text-xs text-slate-500 mt-1 dark:text-gray-400">
            Short tagline shown on the homepage.
          </p>
        </div>
        <div className="md:col-span-2">
          <span className="text-sm font-bold text-slate-700 dark:text-slate-300 mb-2 flex items-center gap-2">
            Site Language (ISO Code)
            <span className="bg-purple-100 text-purple-700 text-[10px] px-2 py-0.5 rounded-full uppercase tracking-widest font-extrabold ml-1">
              AI Ready
            </span>
          </span>
          <input
            id="generalsettings-150"
            name="generalsettings150"
            aria-label="Site Language (ISO Code) AI Ready"
            type="text"
            value={settings.site_language || ''}
            onChange={(e) => onChange('site_language', e.target.value)}
            className="w-full p-3 rounded-lg border border-slate-300 dark:border-admin-border-strong bg-slate-50 dark:bg-admin-canvas dark:text-white text-lg font-mono placeholder:font-sans"
            placeholder="e.g. ms, en, ar, hi"
          />
          <p className="text-xs text-slate-500 mt-1 dark:text-gray-400">
            Enter the 2-letter ISO 639-1 language code (e.g. <strong>ms</strong>,{' '}
            <strong>en</strong>) or multiple separated by comma (e.g. <strong>ms, en</strong>). This
            helps AI crawler agents automatically index your content in the correct language.
          </p>
        </div>
        <div className="md:col-span-2">
          <AdminPalettePicker
            value={settings.adminPalette}
            onChange={(palette) => onChange('adminPalette', palette)}
          />
        </div>
        {/* Logo Upload */}
        <div>
          <span className="block text-sm font-bold text-slate-700 dark:text-slate-300 mb-2">
            Site Logo
          </span>
          <div className="flex items-center gap-4">
            {settings.logoUrl ? (
              <div className="relative w-20 h-20 bg-slate-100 dark:bg-admin-canvas rounded-lg border border-slate-200 dark:border-admin-border flex items-center justify-center overflow-hidden">
                <img
                  src={settings.logoUrl}
                  alt="Logo"
                  className="max-w-full max-h-full object-contain"
                />
                <button
                  onClick={() => onChange('logoUrl', '')}
                  className="absolute top-0 right-0 bg-red-500 text-white p-1 rounded-bl-lg hover:bg-red-600"
                >
                  ×
                </button>
              </div>
            ) : (
              <div className="w-20 h-20 bg-slate-100 dark:bg-admin-canvas rounded-lg border border-dashed border-slate-300 dark:border-admin-border-strong flex items-center justify-center text-slate-400 dark:text-gray-400">
                <ImageIcon size={24} />
              </div>
            )}
            <div className="flex-1">
              <label className="cursor-pointer inline-flex items-center gap-2 px-4 py-2 bg-blue-600 hover:bg-blue-700 text-white rounded-lg transition-colors dark:bg-admin-hover dark:hover:bg-admin-hover-strong">
                {uploading === 'logo' ? (
                  <Loader2 className="animate-spin" size={18} />
                ) : (
                  <Upload size={18} />
                )}
                <span>{uploading === 'logo' ? 'Uploading...' : 'Upload Logo'}</span>
                <input
                  id="generalsettings-196"
                  name="generalsettings196"
                  type="file"
                  className="hidden"
                  accept=".svg,.jpg,.jpeg,.png,.gif,.webp,.ico,image/svg+xml,image/jpeg,image/png,image/gif,image/webp,image/x-icon,image/vnd.microsoft.icon"
                  onChange={(e) => handleFileUpload(e, 'logo')}
                  disabled={uploading === 'logo'}
                />
              </label>
              <p className="text-xs text-slate-500 mt-2 dark:text-gray-400">
                Supported: JPG, PNG, GIF, WebP, or ICO, max 10MB. Static vector SVG: max 1MB; no
                scripts, animation, embedded content or external resources. Existing theme logo size
                limits still apply.
                <br />
                <span className="text-[10px] opacity-80">
                  Best size: <strong>200x50px</strong> (Landscape) or <strong>64x64px</strong>{' '}
                  (Square).
                </span>
              </p>

              <div className="mt-3">
                <label
                  htmlFor="headerIdentityMode"
                  className="mb-1.5 block text-xs font-bold text-slate-700 dark:text-slate-300"
                >
                  Header Identity
                </label>
                <select
                  id="headerIdentityMode"
                  value={headerIdentityMode}
                  onChange={handleHeaderIdentityModeChange}
                  className="w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm text-slate-700 outline-hidden focus:border-blue-500 focus:ring-2 focus:ring-blue-500/20 dark:border-admin-border-strong dark:bg-admin-panel dark:text-slate-200 dark:focus:border-gray-400 dark:focus:ring-gray-400/20"
                >
                  <option value="logo_and_text">Logo + Text</option>
                  <option value="logo_only">Logo Only</option>
                  <option value="text_only">Text Only</option>
                </select>
                <p className="mt-1.5 text-[10px] leading-relaxed text-slate-400 dark:text-gray-400">
                  Text Only hides the uploaded logo without deleting it. Logo Only falls back to the
                  website name until a logo is uploaded.
                </p>
              </div>
              <div
                className={`mt-3 flex items-start gap-2 ${!settings.logoUrl ? 'opacity-50' : ''}`}
              >
                <input
                  type="checkbox"
                  id="invertLogoInDarkMode"
                  checked={settings.invertLogoInDarkMode || false}
                  onChange={(e) => onChange('invertLogoInDarkMode', e.target.checked)}
                  disabled={!settings.logoUrl}
                  className="mt-0.5 w-4 h-4 text-blue-600 bg-gray-100 border-gray-300 rounded-sm focus:ring-blue-500 dark:focus:ring-gray-400 dark:ring-offset-gray-800 focus:ring-2 dark:bg-gray-700 dark:border-gray-600 cursor-pointer disabled:cursor-not-allowed"
                />
                <div>
                  <label
                    htmlFor="invertLogoInDarkMode"
                    className={`text-xs font-bold text-slate-700 dark:text-slate-300 ${settings.logoUrl ? 'cursor-pointer' : 'cursor-not-allowed'}`}
                  >
                    Invert logo in dark mode
                  </label>
                  <p className="text-[10px] text-slate-400 leading-tight mt-0.5 dark:text-gray-400">
                    Best for black or monochrome PNG logos. Leave off for full-color logos.
                  </p>
                </div>
              </div>
            </div>
          </div>
        </div>
        {/* Favicon Upload */}
        <div>
          <span className="block text-sm font-bold text-slate-700 dark:text-slate-300 mb-2">
            Site Favicon
          </span>
          <div className="flex items-center gap-4">
            {settings.faviconUrl ? (
              <div className="relative w-12 h-12 bg-slate-100 dark:bg-admin-canvas rounded-lg border border-slate-200 dark:border-admin-border flex items-center justify-center overflow-hidden">
                <img
                  src={settings.faviconUrl}
                  alt="Favicon"
                  className="max-w-full max-h-full object-contain"
                />
                <button
                  onClick={() => onChange('faviconUrl', '')}
                  className="absolute top-0 right-0 bg-red-500 text-white p-0.5 rounded-bl-lg hover:bg-red-600 text-xs w-5 h-5 flex items-center justify-center"
                >
                  ×
                </button>
              </div>
            ) : (
              <div className="w-12 h-12 bg-slate-100 dark:bg-admin-canvas rounded-lg border border-dashed border-slate-300 dark:border-admin-border-strong flex items-center justify-center text-slate-400 dark:text-gray-400">
                <ImageIcon size={16} />
              </div>
            )}
            <div className="flex-1">
              <label className="cursor-pointer inline-flex items-center gap-2 px-4 py-2 bg-slate-200 dark:bg-admin-hover hover:bg-slate-300 dark:hover:bg-admin-hover-strong text-slate-800 dark:text-white rounded-lg transition-colors">
                {uploading === 'favicon' ? (
                  <Loader2 className="animate-spin" size={18} />
                ) : (
                  <Upload size={18} />
                )}
                <span>{uploading === 'favicon' ? 'Uploading...' : 'Upload Favicon'}</span>
                <input
                  id="generalsettings-276"
                  name="generalsettings276"
                  type="file"
                  className="hidden"
                  accept=".png,.ico,image/png,image/x-icon,image/vnd.microsoft.icon"
                  onChange={(e) => handleFileUpload(e, 'favicon')}
                  disabled={uploading === 'favicon'}
                />
              </label>
              <p className="text-xs text-slate-500 mt-2 dark:text-gray-400">
                Recommended: 48x48 or larger PNG (min 48px for Google Search). ICO also supported.
              </p>
            </div>
          </div>
        </div>
        {/* Social Share Images (Large & Square) */}
        <div className="md:col-span-2">
          <span className="block text-sm font-bold text-slate-700 dark:text-slate-300 mb-2">
            Social Share Images
          </span>
          <div className="grid grid-cols-1 md:grid-cols-2 gap-6">
            {/* LARGE IMAGE (Facebook / LinkedIn) */}
            <div>
              <p className="text-xs font-semibold text-slate-500 mb-2 dark:text-gray-400">
                Large (Facebook / LinkedIn)
              </p>
              <div className="flex items-center gap-4">
                {settings.ogImageUrl ? (
                  <div className="relative w-24 h-12 bg-slate-100 dark:bg-admin-canvas rounded-lg border border-slate-200 dark:border-admin-border flex items-center justify-center overflow-hidden group">
                    <img
                      src={settings.ogImageUrl}
                      alt="Social Share Large"
                      className="w-full h-full object-cover"
                    />
                    <button
                      onClick={() => onChange('ogImageUrl', '')}
                      className="absolute top-0 right-0 bg-red-500 text-white p-0.5 w-5 h-5 flex items-center justify-center rounded-bl-lg hover:bg-red-600 opacity-0 group-hover:opacity-100 transition-opacity"
                    >
                      ×
                    </button>
                  </div>
                ) : (
                  <div className="w-24 h-12 bg-slate-100 dark:bg-admin-canvas rounded-lg border border-dashed border-slate-300 dark:border-admin-border-strong flex items-center justify-center text-slate-400 dark:text-gray-400">
                    <ImageIcon size={20} />
                  </div>
                )}
                <div className="flex-1">
                  <label className="cursor-pointer inline-flex items-center gap-2 px-3 py-1.5 bg-slate-200 dark:bg-admin-hover hover:bg-slate-300 dark:hover:bg-admin-hover-strong text-slate-800 dark:text-white rounded-lg transition-colors text-xs font-medium">
                    {uploading === 'ogImage' ? (
                      <Loader2 className="animate-spin" size={14} />
                    ) : (
                      <Upload size={14} />
                    )}
                    <span>{uploading === 'ogImage' ? 'Uploading...' : 'Upload Large'}</span>
                    <input
                      id="generalsettings-329"
                      name="generalsettings329"
                      type="file"
                      className="hidden"
                      accept=".jpg,.jpeg,.png,image/jpeg,image/png"
                      onChange={(e) => handleFileUpload(e, 'ogImage')}
                      disabled={uploading === 'ogImage'}
                    />
                  </label>
                  <p className="text-[10px] text-slate-500 mt-1 dark:text-gray-400">
                    Rec: <strong>1200x630</strong> (JPG/PNG).
                  </p>
                </div>
              </div>
            </div>

            {/* SQUARE IMAGE (WhatsApp / Twitter) */}
            <div>
              <p className="text-xs font-semibold text-slate-500 mb-2 dark:text-gray-400">
                Square (WhatsApp / Twitter)
              </p>
              <div className="flex items-center gap-4">
                {settings.ogImageSquareUrl ? (
                  <div className="relative w-12 h-12 bg-slate-100 dark:bg-admin-canvas rounded-lg border border-slate-200 dark:border-admin-border flex items-center justify-center overflow-hidden group">
                    <img
                      src={settings.ogImageSquareUrl}
                      alt="Social Share Square"
                      className="w-full h-full object-cover"
                    />
                    <button
                      onClick={() => onChange('ogImageSquareUrl', '')}
                      className="absolute top-0 right-0 bg-red-500 text-white p-0.5 w-5 h-5 flex items-center justify-center rounded-bl-lg hover:bg-red-600 opacity-0 group-hover:opacity-100 transition-opacity"
                    >
                      ×
                    </button>
                  </div>
                ) : (
                  <div className="w-12 h-12 bg-slate-100 dark:bg-admin-canvas rounded-lg border border-dashed border-slate-300 dark:border-admin-border-strong flex items-center justify-center text-slate-400 dark:text-gray-400">
                    <ImageIcon size={16} />
                  </div>
                )}
                <div className="flex-1">
                  <label className="cursor-pointer inline-flex items-center gap-2 px-3 py-1.5 bg-slate-200 dark:bg-admin-hover hover:bg-slate-300 dark:hover:bg-admin-hover-strong text-slate-800 dark:text-white rounded-lg transition-colors text-xs font-medium">
                    {uploading === 'ogImageSquare' ? (
                      <Loader2 className="animate-spin" size={14} />
                    ) : (
                      <Upload size={14} />
                    )}
                    <span>{uploading === 'ogImageSquare' ? 'Uploading...' : 'Upload Square'}</span>
                    <input
                      id="generalsettings-377"
                      name="generalsettings377"
                      type="file"
                      className="hidden"
                      accept=".jpg,.jpeg,.png,image/jpeg,image/png"
                      onChange={(e) => handleFileUpload(e, 'ogImageSquare')}
                      disabled={uploading === 'ogImageSquare'}
                    />
                  </label>
                  <p className="text-[10px] text-slate-500 mt-1 dark:text-gray-400">
                    Rec: <strong>500x500</strong> (&lt;300KB).
                  </p>
                </div>
              </div>
            </div>
          </div>
        </div>
        {/* New Fields: Domain & Timezone */}
        <div className="md:col-span-2">
          <span className="block text-sm font-bold text-slate-700 dark:text-slate-300 mb-2">
            Domain URL
          </span>
          <input
            aria-label="Domain URL"
            id="generalsettings-398"
            name="generalsettings398"
            type="url"
            value={settings.domainUrl || ''}
            onChange={(e) => onChange('domainUrl', e.target.value)}
            disabled={!canManageSecrets}
            className="w-full p-3 rounded-lg border border-slate-300 dark:border-admin-border-strong bg-slate-50 dark:bg-admin-canvas dark:text-white"
            placeholder="https://example.com"
          />
          <p className="text-xs text-slate-500 mt-1 dark:text-gray-400">
            {canManageSecrets
              ? 'The full URL of your site (e.g. https://mysite.com).'
              : 'Only the primary administrator can change the site domain used in account emails.'}
          </p>
        </div>
        <div>
          <span className="block text-sm font-bold text-slate-700 dark:text-slate-300 mb-2">
            Time Zone
          </span>
          <select
            id="generalsettings-413"
            name="generalsettings413"
            aria-label="Time Zone"
            value={settings.timeZone || 'UTC'}
            onChange={(e) => onChange('timeZone', e.target.value)}
            className="w-full p-3 rounded-lg border border-slate-300 dark:border-admin-border-strong bg-slate-50 dark:bg-admin-canvas dark:text-white"
          >
            {getTimeZoneOptions(settings.timeZone).map((option) => (
              <option key={option.value} value={option.value}>
                {option.label}
              </option>
            ))}
          </select>
        </div>
        <div>
          <span className="block text-sm font-bold text-slate-700 dark:text-slate-300 mb-2">
            Date Format
          </span>
          <select
            id="generalsettings-date-format"
            name="generalsettingsDateFormat"
            aria-label="Date Format"
            value={settings.dateFormat || DEFAULT_SITE_DATE_FORMAT}
            onChange={(e) => onChange('dateFormat', e.target.value as SiteSettings['dateFormat'])}
            className="w-full p-3 rounded-lg border border-slate-300 dark:border-admin-border-strong bg-slate-50 dark:bg-admin-canvas dark:text-white"
          >
            {SITE_DATE_FORMAT_OPTIONS.map((option) => (
              <option key={option.value} value={option.value}>
                {option.label}
              </option>
            ))}
          </select>
          <p className="text-xs text-slate-500 mt-1 dark:text-gray-400">
            Controls human-readable dates across every public theme. Machine-readable dates, feeds,
            and permalinks keep their required formats.
          </p>
        </div>
        {/* SMTP Email Configuration */}
        <div className="md:col-span-2 border-t border-slate-200 dark:border-admin-border pt-6 mt-2">
          <h4 className="text-sm font-bold text-slate-700 dark:text-slate-300 mb-4 flex items-center gap-2">
            <svg className="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
              <path
                strokeLinecap="round"
                strokeLinejoin="round"
                strokeWidth={2}
                d="M3 8l7.89 5.26a2 2 0 002.22 0L21 8M5 19h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v10a2 2 0 002 2z"
              />
            </svg>
            Email / SMTP Configuration
          </h4>
          {!canManageSecrets ? (
            <div className="rounded-xl border border-amber-200 bg-amber-50 p-4 text-sm text-amber-800 dark:border-amber-800/50 dark:bg-amber-950/30 dark:text-amber-200">
              SMTP credentials are protected and can only be viewed or changed by the primary
              administrator.
            </div>
          ) : (
            <div className="grid grid-cols-1 md:grid-cols-2 gap-4">
              <div>
                <span className="block text-xs font-medium text-slate-600 dark:text-gray-400 mb-1">
                  SMTP Host
                </span>
                <input
                  aria-label="SMTP Host"
                  id="generalsettings-467"
                  name="generalsettings467"
                  type="text"
                  value={settings.smtpHost || ''}
                  onChange={(e) => onChange('smtpHost', e.target.value)}
                  className="w-full p-2.5 rounded-lg border border-slate-300 dark:border-admin-border-strong bg-slate-50 dark:bg-admin-canvas dark:text-white text-sm"
                  placeholder="smtp.gmail.com"
                />
              </div>
              <div>
                <span className="block text-xs font-medium text-slate-600 dark:text-gray-400 mb-1">
                  SMTP Port
                </span>
                <input
                  id="generalsettings-479"
                  name="generalsettings479"
                  aria-label="SMTP Port"
                  type="number"
                  value={settings.smtpPort || 587}
                  onChange={(e) => onChange('smtpPort', parseInt(e.target.value) || 587)}
                  className="w-full p-2.5 rounded-lg border border-slate-300 dark:border-admin-border-strong bg-slate-50 dark:bg-admin-canvas dark:text-white text-sm"
                  placeholder="587"
                />
              </div>
              <div>
                <span className="block text-xs font-medium text-slate-600 dark:text-gray-400 mb-1">
                  SMTP Username / Email
                </span>
                <input
                  aria-label="SMTP Username / Email"
                  id="generalsettings-491"
                  name="generalsettings491"
                  type="text"
                  value={settings.smtpUser || ''}
                  onChange={(e) => onChange('smtpUser', e.target.value)}
                  className="w-full p-2.5 rounded-lg border border-slate-300 dark:border-admin-border-strong bg-slate-50 dark:bg-admin-canvas dark:text-white text-sm"
                  placeholder="your@email.com"
                />
              </div>
              <div>
                <span className="block text-xs font-medium text-slate-600 dark:text-gray-400 mb-1">
                  SMTP Password
                </span>
                <input
                  id="generalsettings-503"
                  name="generalsettings503"
                  aria-label="SMTP Password"
                  type="password"
                  autoComplete="new-password"
                  value={settings.smtpPass || ''}
                  onChange={(e) => onChange('smtpPass', e.target.value || undefined)}
                  className="w-full p-2.5 rounded-lg border border-slate-300 dark:border-admin-border-strong bg-slate-50 dark:bg-admin-canvas dark:text-white text-sm"
                  aria-describedby={settings._smtpPassSaved ? 'smtp-password-help' : undefined}
                />
                {settings._smtpPassSaved && (
                  <p
                    id="smtp-password-help"
                    className="mt-1 text-xs text-slate-500 dark:text-gray-400"
                  >
                    {settings.smtpPass
                      ? 'Replaces the saved password when you save.'
                      : settings.smtpPass === ''
                        ? 'The saved password is removed when you save. '
                        : 'A password is saved. Leave blank to keep it. '}
                    {!settings.smtpPass && (
                      <button
                        type="button"
                        onClick={() =>
                          onChange('smtpPass', settings.smtpPass === '' ? undefined : '')
                        }
                        className="font-medium underline hover:text-slate-700 dark:hover:text-gray-200"
                      >
                        {settings.smtpPass === '' ? 'Keep saved password' : 'Remove saved password'}
                      </button>
                    )}
                  </p>
                )}
              </div>
              <div>
                <span className="block text-xs font-medium text-slate-600 dark:text-gray-400 mb-1">
                  Encryption
                </span>
                <select
                  aria-label="Encryption"
                  id="generalsettings-515"
                  name="generalsettings515"
                  value={settings.smtpEncryption || 'tls'}
                  onChange={(e) => onChange('smtpEncryption', e.target.value)}
                  className="w-full p-2.5 rounded-lg border border-slate-300 dark:border-admin-border-strong bg-slate-50 dark:bg-admin-canvas dark:text-white text-sm"
                >
                  <option value="tls">TLS (Recommended)</option>
                  <option value="ssl">SSL</option>
                  <option value="none" disabled>
                    None (blocked: credentials would be exposed)
                  </option>
                </select>
                {settings.smtpEncryption === 'none' && (
                  <p className="mt-1 text-xs text-red-600 dark:text-red-400">
                    Select TLS or SSL before saving. Unencrypted SMTP authentication is blocked.
                  </p>
                )}
              </div>
              <div>
                <span className="block text-xs font-medium text-slate-600 dark:text-gray-400 mb-1">
                  From Name
                </span>
                <input
                  id="generalsettings-529"
                  name="generalsettings529"
                  aria-label="From Name"
                  type="text"
                  value={settings.smtpFromName || ''}
                  onChange={(e) => onChange('smtpFromName', e.target.value)}
                  className="w-full p-2.5 rounded-lg border border-slate-300 dark:border-admin-border-strong bg-slate-50 dark:bg-admin-canvas dark:text-white text-sm"
                  placeholder="My Website"
                />
              </div>
            </div>
          )}
          {canManageSecrets && (
            <div className="mt-3">
              <label
                htmlFor="smtp-from-email"
                className="block text-xs font-medium text-slate-600 dark:text-gray-400 mb-1"
              >
                SMTP From Email
              </label>
              <input
                id="smtp-from-email"
                type="email"
                value={settings.smtpFromEmail || ''}
                onChange={(e) => onChange('smtpFromEmail', e.target.value)}
                className="w-full p-2.5 rounded-lg border border-slate-300 dark:border-admin-border-strong bg-slate-50 dark:bg-admin-canvas dark:text-white text-sm"
                placeholder="sender@example.com"
              />
              <p className="mt-1 text-xs text-slate-500 dark:text-gray-400">
                Required for provider usernames such as apikey or SES access keys. Leave empty to
                keep using an email-address SMTP username as the sender.
              </p>
            </div>
          )}
          {canManageSecrets && (
            <>
              <p className="text-xs text-slate-500 mt-3 dark:text-gray-400">
                Configure SMTP for email verification and notifications. For Gmail, use App Password
                instead of regular password.
              </p>
              <div className="mt-3 flex flex-wrap items-center gap-3">
                <button
                  type="button"
                  onClick={handleSendTestEmail}
                  disabled={sendingTestEmail}
                  aria-describedby="smtp-test-help"
                  className="inline-flex items-center gap-2 rounded-lg border border-slate-300 px-4 py-2 text-sm font-medium text-slate-700 transition-colors hover:bg-slate-100 disabled:cursor-not-allowed disabled:opacity-60 dark:border-admin-border-strong dark:text-slate-200 dark:hover:bg-admin-hover"
                >
                  {sendingTestEmail && <Loader2 size={16} className="animate-spin" />}
                  {sendingTestEmail ? 'Sending test email...' : 'Send test email'}
                </button>
                <p id="smtp-test-help" className="text-xs text-slate-500 dark:text-gray-400">
                  Goes to your own account email and uses the saved settings. Save changes first.
                </p>
              </div>
            </>
          )}
        </div>
        <div>
          <span className="block text-sm font-medium text-slate-700 dark:text-slate-300 mb-1">
            Posts Per Page
          </span>
          <input
            aria-label="Posts Per Page"
            id="generalsettings-547"
            name="generalsettings547"
            type="number"
            min="6"
            max="50"
            value={settings.postsPerPage === 0 ? '' : settings.postsPerPage}
            onChange={(e) => onChange('postsPerPage', Number(e.target.value))}
            onBlur={handlePostsPerPageBlur}
            className="w-full p-2.5 rounded-lg border border-slate-300 dark:border-admin-border-strong bg-slate-50 dark:bg-admin-canvas dark:text-white"
          />
        </div>
        <div className="flex items-center gap-3">
          {canManageSecrets && (
            <label className="block text-sm font-medium text-slate-700 dark:text-slate-300">
              Meta Description Limit
              <input
                aria-label="Meta Description Limit"
                id="meta-description-limit"
                name="metaDescriptionLimit"
                type="number"
                min={1}
                max={250}
                value={settings.metaDescriptionLimit ?? 160}
                onChange={(event) => onChange('metaDescriptionLimit', Number(event.target.value))}
                className="mt-1 w-full p-2.5 rounded-lg border border-slate-300 dark:border-admin-border-strong bg-slate-50 dark:bg-admin-canvas dark:text-white"
              />
              <span className="block mt-1 text-xs text-slate-500 dark:text-gray-400">
                Default 160; maximum 250 characters. Enforced for Post and Page saves. Excerpts
                remain limited to 220.
              </span>
            </label>
          )}
        </div>
        <div className="flex items-center gap-3">
          <input
            id="generalsettings-558"
            name="generalsettings558"
            aria-label="Maintenance mode"
            type="checkbox"
            checked={settings.maintenanceMode}
            onChange={(e) => onChange('maintenanceMode', e.target.checked)}
            className="w-4 h-4 text-primary-600 border-slate-300 rounded-sm focus:ring-primary-500 dark:accent-gray-400"
          />
          <span className="text-sm font-medium text-slate-700 dark:text-slate-300">
            Maintenance Mode
          </span>
        </div>{' '}
        <div className="flex items-center gap-3">
          <input
            aria-label="Allow Public Discussion on Posts"
            id="generalsettings-569"
            name="generalsettings569"
            type="checkbox"
            checked={settings.discussionEnabled ?? true}
            onChange={(e) => onChange('discussionEnabled', e.target.checked)}
            className="w-5 h-5 rounded-sm border-slate-300 text-primary-600 focus:ring-primary-500 dark:accent-gray-400"
          />
          <span className="text-sm font-medium text-slate-700 dark:text-slate-300">
            Allow Public Discussion on Posts
          </span>
        </div>
        <div className="flex items-center gap-3">
          <input
            id="generalsettings-580"
            name="generalsettings580"
            aria-label="Membership: Anyone can register"
            type="checkbox"
            checked={settings.registrationEnabled ?? true}
            onChange={(e) => onChange('registrationEnabled', e.target.checked)}
            className="w-5 h-5 rounded-sm border-slate-300 text-primary-600 focus:ring-primary-500 dark:accent-gray-400"
          />
          <span className="text-sm font-medium text-slate-700 dark:text-slate-300">
            Membership: Anyone can register
          </span>
        </div>
        <div className="flex items-start gap-3">
          <input
            id="generalsettings-auto-toc"
            name="generalsettingsautotoc"
            aria-label="Enable automatic TOC"
            aria-describedby="generalsettings-auto-toc-help"
            type="checkbox"
            checked={settings.autoTocEnabled ?? false}
            onChange={(e) => onChange('autoTocEnabled', e.target.checked)}
            className="w-5 h-5 shrink-0 rounded-sm border-slate-300 text-primary-600 focus:ring-primary-500 dark:accent-gray-400"
          />
          <div>
            <span className="text-sm font-medium text-slate-700 dark:text-slate-300">
              Enable automatic TOC
            </span>
            <p
              id="generalsettings-auto-toc-help"
              className="text-xs text-slate-500 mt-1 dark:text-gray-400"
            >
              Shows a table of contents in posts with at least 3 H2 or H3 headings. Saved articles
              are not changed.
            </p>
          </div>
        </div>
        {/* Spam Keywords */}
        <div className="md:col-span-2">
          <span className="block text-sm font-bold text-slate-700 dark:text-slate-300 mb-2">
            Spam Keywords (Auto-Moderation)
          </span>
          <textarea
            aria-label="Spam Keywords (Auto-Moderation)"
            id="generalsettings-595"
            name="generalsettings595"
            rows={3}
            value={
              settings.spamKeywords ||
              'viagra, cialis, casino, lottery, prize winner, click here, buy now, free money, make money fast, earn extra cash, work from home, crypto investment, bitcoin profit, forex trading, adult content, xxx, nigerian prince, wire transfer, western union'
            }
            onChange={(e) => onChange('spamKeywords', e.target.value)}
            className="w-full p-3 rounded-lg border border-slate-300 dark:border-admin-border-strong bg-slate-50 dark:bg-admin-canvas dark:text-white font-mono text-sm"
            placeholder="viagra, casino, buy now, ..."
          />
          <p className="text-xs text-slate-500 mt-1 dark:text-gray-400">
            Comma-separated keywords. Comments containing these will be held for review.
          </p>
        </div>
        {/* Share Buttons - Native react-share (no third-party script needed) */}
        <div>
          <span className="block text-sm font-medium text-slate-700 dark:text-slate-300 mb-1">
            Share Buttons Placement
          </span>
          <select
            id="generalsettings-614"
            name="generalsettings614"
            aria-label="Share Buttons Placement"
            value={settings.sharePlacement || 'bottom'}
            onChange={(e) =>
              onChange('sharePlacement', e.target.value as SiteSettings['sharePlacement'])
            }
            className="w-full p-2 rounded-lg border border-slate-300 dark:border-admin-border-strong bg-slate-50 dark:bg-admin-canvas dark:text-white"
          >
            <option value="none">Disabled</option>
            <option value="top">Top of post</option>
            <option value="bottom">Bottom of post</option>
          </select>
          <p className="text-xs text-slate-400 mt-1 dark:text-gray-400">
            Choose where share buttons appear on posts.
          </p>
        </div>
      </div>
    </div>
  );
};
