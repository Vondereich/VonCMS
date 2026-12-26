import { CookiePreferencesButton } from '../../../components/CookieBanner';
import { SiteSettings } from '../../../types';
import { Rss } from 'lucide-react';
import { getBasePathPrefix } from '../../../utils/siteUtils';

// Theme SDK
import { VonNewsletter } from '../../shared';
import { PortfolioColors } from '../portfolioTheme';

// ===== FOOTER =====
const PortfolioFooter = ({
  colors,
  settings,
}: {
  colors: PortfolioColors;
  settings: SiteSettings;
}) => {
  const rssPath = `${getBasePathPrefix()}/rss`;
  return (
    <footer
      className="py-6 px-6 text-center"
      style={{
        background: colors.bgSecondary,
        borderTop: `1px solid ${colors.cardBorder}`,
      }}
    >
      <div className="max-w-4xl mx-auto mb-12">
        {/* Newsletter Widget - Portfolio Style */}
        {settings?.newsletter?.enabled &&
          (settings.newsletter?.position === 'footer' ||
            settings.newsletter?.position === 'both') && (
            <VonNewsletter
              settings={settings.newsletter}
              variant="footer"
              accentColor={colors.accent}
              themeColors={{
                surface: colors.bgTertiary,
                surfaceAlt: colors.bgSecondary,
                border: colors.cardBorder,
                text: colors.text,
                textSecondary: colors.textSecondary,
              }}
            />
          )}
      </div>

      <p
        className="text-sm mb-4 flex flex-wrap items-center justify-center gap-x-6 gap-y-2"
        style={{ color: colors.textMuted }}
      >
        <a
          href={rssPath}
          className="hover:opacity-100 transition-opacity flex items-center gap-1.5"
          style={{ color: colors.textMuted }}
          title="RSS Feed"
        >
          <Rss size={14} />
          <span>RSS</span>
        </a>
        <CookiePreferencesButton
          className="hover:opacity-100 transition-opacity"
          style={{ color: colors.textMuted }}
        />
        <span>Powered by VonCMS</span>
      </p>
    </footer>
  );
};

export default PortfolioFooter;
