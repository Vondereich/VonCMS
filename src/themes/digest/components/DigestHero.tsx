import React from 'react';
import { Post, SiteSettings } from '../../../types';
import { getPermalink } from '../../../utils/siteUtils';
import { handleCrawlableLinkClick } from '../../../utils/linkEvents';
import ThemeImage from '../../shared/ThemeImage';

// Theme SDK
import {
  decodeEntities,
  getResponsiveImageAttributes,
  formatDate,
  getPostPublishTimestamp,
} from '../../shared';
import { getColors } from '../digestTheme';
import DigestAvatar from './DigestAvatar';
import CategoryBadge from './CategoryBadge';

// ===== HERO SECTION =====
const DigestHero: React.FC<{
  article: Post;
  colors: ReturnType<typeof getColors>;
  settings: SiteSettings;
  onClick: (id: string) => void;
  onCategoryClick?: (category: string) => void;
  authorEmail?: string;
  authorAvatar?: string;
}> = ({ article, colors, settings, onClick, onCategoryClick, authorEmail, authorAvatar }) => {
  if (!article) return null;

  return (
    <div
      className="relative overflow-hidden rounded-xl group cursor-pointer mb-8 border shadow-xs"
      onClick={() => onClick(article.id)}
      style={{ background: colors.surface, borderColor: colors.border }}
    >
      <div className="flex flex-col lg:flex-row">
        {/* Image Side */}
        <a
          href={getPermalink(article, settings)}
          onClick={(event) =>
            handleCrawlableLinkClick(event, () => {
              onClick(article.id);
            })
          }
          className="lg:w-3/5 aspect-video overflow-hidden relative block"
          aria-label={decodeEntities(article.title)}
        >
          {article.image ? (
            <ThemeImage
              {...getResponsiveImageAttributes(article, 'portalHero')}
              alt={decodeEntities(article.title)}
              fetchPriority="high"
              className="absolute inset-0 w-full h-full object-cover transition-transform duration-500 group-hover:scale-105"
            />
          ) : (
            <div className="absolute inset-0 w-full h-full bg-linear-to-br from-slate-700 to-slate-900" />
          )}
          {/* Gradient overlay for mobile */}
          <div className="absolute inset-0 bg-linear-to-t from-black/60 via-transparent to-transparent lg:hidden" />
        </a>

        {/* Content Side */}
        <div className="lg:w-2/5 p-6 lg:p-8 flex flex-col justify-center relative">
          {/* Accent bar */}
          <div
            className="absolute right-0 top-1/2 -translate-y-1/2 w-1 h-20 rounded-l hidden lg:block"
            style={{ backgroundColor: colors.accent }}
          />

          <div className="mb-4">
            <CategoryBadge
              category={article.category}
              onClick={() => onCategoryClick?.(article.category)}
              size="md"
              colors={colors}
            />
          </div>

          <h1
            className="text-lg sm:text-2xl lg:text-4xl font-black mb-4 leading-tight tracking-tight line-clamp-3 group-hover:opacity-80 transition-opacity"
            style={{ color: colors.text }}
          >
            <a
              href={getPermalink(article, settings)}
              onClick={(event) =>
                handleCrawlableLinkClick(event, () => {
                  onClick(article.id);
                })
              }
            >
              {decodeEntities(article.title)}
            </a>
          </h1>

          <p
            className="text-sm sm:text-base lg:text-lg mb-6 line-clamp-2 lg:line-clamp-3 leading-relaxed"
            style={{ color: colors.textSecondary }}
          >
            {decodeEntities(article.excerpt)}
          </p>

          <div className="flex items-center gap-3">
            <DigestAvatar
              name={article.author}
              email={authorEmail}
              url={authorAvatar}
              size="w-10 h-10"
            />
            <div>
              <p className="font-semibold text-sm" style={{ color: colors.text }}>
                {article.author}
              </p>
              <div className="flex items-center gap-2">
                <p className="text-xs" style={{ color: colors.textMuted }}>
                  {formatDate(
                    getPostPublishTimestamp(article),
                    settings.timeZone,
                    settings.dateFormat
                  )}
                </p>
                <span className="text-xs" style={{ color: colors.textMuted }}>
                  &bull;
                </span>
                <span className="text-xs font-medium" style={{ color: colors.textMuted }}>
                  {article.readTime || '5 min read'}
                </span>
              </div>
            </div>
          </div>
        </div>
      </div>
    </div>
  );
};

export default DigestHero;
