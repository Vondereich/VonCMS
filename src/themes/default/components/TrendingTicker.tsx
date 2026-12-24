import React from 'react';
import { Post, SiteSettings } from '../../../types';
import { getPermalink } from '../../../utils/siteUtils';
import { handleCrawlableLinkClick } from '../../../utils/linkEvents';

// Theme SDK
import { decodeEntities } from '../../shared';

// ===== TRENDING TICKER (Feature Parity) =====
const TrendingTicker: React.FC<{
  posts: Post[];
  settings: SiteSettings;
  onPostClick: (id: string) => void;
  isDarkMode: boolean;
  accentColor: string;
  enableMarquee?: boolean;
}> = ({ posts, settings, onPostClick, isDarkMode, accentColor, enableMarquee = true }) => {
  if (!posts || posts.length === 0) return null;

  // Helper for contrast text (matches Digest implementation)
  const getContrastColor = (hex: string) => {
    if (!hex || hex.length < 7) return '#ffffff';
    const cleanHex = hex.replace('#', '');
    const r = parseInt(cleanHex.substring(0, 2), 16);
    const g = parseInt(cleanHex.substring(2, 4), 16);
    const b = parseInt(cleanHex.substring(4, 6), 16);
    const yiq = (r * 299 + g * 587 + b * 114) / 1000;
    return yiq >= 128 ? '#000000' : '#ffffff';
  };

  const contrastText = getContrastColor(accentColor);

  return (
    <div
      className="py-2.5 border-b overflow-hidden relative transition-colors duration-300"
      style={{
        backgroundColor: isDarkMode ? 'rgba(0,0,0,0.3)' : 'rgba(0,0,0,0.03)',
        borderColor: 'rgba(128,128,128,0.1)',
      }}
    >
      <div className="max-w-360 mx-auto px-6 lg:px-12 flex items-center gap-4">
        <span
          className="font-black text-[10px] uppercase tracking-widest px-2.5 py-1.5 rounded-sm shrink-0 animate-pulse shadow-xs"
          style={{ background: accentColor, color: contrastText }}
        >
          Latest Stories
        </span>
        <div className="flex-1 overflow-hidden">
          <div
            className={`flex gap-10 whitespace-nowrap ${enableMarquee ? 'animate-marquee hover:[animation-play-state:paused]' : 'overflow-x-auto no-scrollbar'}`}
          >
            {posts.map((post) => (
              <a
                key={post.id}
                href={getPermalink(post, settings)}
                onClick={(event) => handleCrawlableLinkClick(event, () => onPostClick(post.id))}
                className="text-sm font-bold cursor-pointer hover:opacity-70 transition-opacity flex items-center gap-2"
                style={{ color: 'var(--text-primary)' }}
              >
                <span className="opacity-40" style={{ color: accentColor }}>
                  #
                </span>
                <span>{decodeEntities(post.title)}</span>
              </a>
            ))}
            {/* Duplicate for infinite marquee effect - only if enabled */}
            {enableMarquee &&
              posts.map((post) => (
                <a
                  key={`${post.id}-clone`}
                  href={getPermalink(post, settings)}
                  onClick={(event) => handleCrawlableLinkClick(event, () => onPostClick(post.id))}
                  className="text-sm font-bold cursor-pointer hover:opacity-70 transition-opacity flex items-center gap-2"
                  style={{ color: 'var(--text-primary)' }}
                >
                  <span className="opacity-40" style={{ color: accentColor }}>
                    #
                  </span>
                  <span>{decodeEntities(post.title)}</span>
                </a>
              ))}
          </div>
        </div>
      </div>
    </div>
  );
};

export default TrendingTicker;
