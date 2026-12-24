import React from 'react';
import { Post, SiteSettings } from '../../../types';
import { getPermalink } from '../../../utils/siteUtils';
import { handleCrawlableLinkClick } from '../../../utils/linkEvents';

// Theme SDK
import { decodeEntities } from '../../shared';
import { getColors } from '../digestTheme';

const TrendingTicker: React.FC<{
  posts: Post[];
  settings: SiteSettings;
  colors: ReturnType<typeof getColors>;
  onPostClick: (id: string) => void;
  enableMarquee?: boolean;
}> = ({ posts, settings, colors, onPostClick, enableMarquee = true }) => {
  if (!posts || posts.length === 0) return null;
  return (
    <div
      className="py-2.5 border-b overflow-hidden relative"
      style={{ background: colors.surfaceAlt, borderColor: colors.border }}
    >
      <div className="max-w-7xl mx-auto px-5 flex items-center gap-4">
        <span
          className="font-black text-[10px] uppercase tracking-widest px-2.5 py-1.5 rounded-sm shrink-0 animate-pulse shadow-xs"
          style={{ background: colors.safeAccent, color: colors.accentContrast }}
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
                style={{ color: colors.text }}
              >
                <span className="opacity-60" style={{ color: colors.accentText }}>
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
                  style={{ color: colors.text }}
                >
                  <span className="opacity-60" style={{ color: colors.accentText }}>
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
