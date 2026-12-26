import { CookiePreferencesButton } from '../../../components/CookieBanner';
import React from 'react';
import { SiteSettings } from '../../../types';
import { Rss } from 'lucide-react';
import { getBasePathPrefix } from '../../../utils/siteUtils';

// Theme SDK
import { VonNewsletter } from '../../shared';
import { getColors } from '../digestTheme';

// ===== FOOTER =====
const DigestFooter: React.FC<{ settings: SiteSettings; colors: ReturnType<typeof getColors> }> = ({
  settings,
  colors,
}) => {
  const rssPath = `${getBasePathPrefix()}/rss`;
  return (
    <footer
      className="mt-auto border-t py-8"
      style={{ background: colors.surfaceAlt, borderColor: colors.border }}
    >
      <div className="max-w-7xl mx-auto px-5 space-y-8">
        {/* Newsletter Widget */}
        {settings.newsletter?.enabled &&
          (settings.newsletter?.position === 'footer' ||
            settings.newsletter?.position === 'both') && (
            <VonNewsletter
              settings={settings.newsletter}
              variant="footer"
              accentColor={settings.theme?.digest?.accentColor || '#00D1D1'}
              themeColors={{
                surface: colors.surface,
                surfaceAlt: colors.surfaceHover,
                border: colors.border,
                text: colors.text,
                textSecondary: colors.textSecondary,
              }}
            />
          )}

        <div className="flex flex-col md:flex-row items-center justify-between gap-4">
          <div className="max-w-xl text-center md:text-left">
            <span className="font-bold" style={{ color: colors.text }}>
              {settings.siteName}
            </span>
            {settings.siteDescription && (
              <p className="mt-2 text-sm leading-relaxed" style={{ color: colors.textSecondary }}>
                {settings.siteDescription}
              </p>
            )}
            {settings.siteTagline && (
              <p className="mt-1 text-xs italic" style={{ color: colors.textSecondary }}>
                {settings.siteTagline}
              </p>
            )}
          </div>

          <div className="flex flex-wrap items-center justify-center gap-x-6 gap-y-2">
            <a
              href={rssPath}
              className="hover:opacity-100 transition-opacity flex items-center gap-1.5"
              style={{ color: colors.textSecondary }}
              title="RSS Feed"
            >
              <Rss size={14} />
              <span className="text-sm">RSS</span>
            </a>
            <CookiePreferencesButton
              className="text-sm hover:opacity-100 transition-opacity"
              style={{ color: colors.textSecondary }}
            />
            <p className="text-sm" style={{ color: colors.textSecondary }}>
              &copy; {new Date().getFullYear()} {settings.siteName}. Powered by VonCMS.
            </p>
          </div>
        </div>
      </div>
    </footer>
  );
};

export default DigestFooter;
