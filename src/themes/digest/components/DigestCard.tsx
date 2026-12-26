import React from 'react';
import { Post, SiteSettings } from '../../../types';
import { getPermalink, type ResponsiveImageMode } from '../../../utils/siteUtils';
import { handleCrawlableLinkClick } from '../../../utils/linkEvents';
import ThemeImage from '../../shared/ThemeImage';

// Theme SDK
import {
  decodeEntities,
  getResponsiveImageAttributes,
  formatDate,
  getPostPublishTimestamp,
} from '../../shared';
import { getColors, getCategoryColor } from '../digestTheme';
import DigestAvatar from './DigestAvatar';
import CategoryBadge from './CategoryBadge';

// ===== ARTICLE CARD =====
const DigestCard: React.FC<{
  article: Post;
  colors: ReturnType<typeof getColors>;
  settings: SiteSettings;
  onClick: (id: string) => void;
  onCategoryClick?: (category: string) => void;
  authorEmail?: string;
  authorAvatar?: string;
  imageMode?: ResponsiveImageMode;
}> = ({
  article,
  colors,
  settings,
  onClick,
  onCategoryClick,
  authorEmail,
  authorAvatar,
  imageMode = 'gridTwoMd',
}) => (
  <div
    className="digest-card group cursor-pointer rounded-xl overflow-hidden border"
    onClick={() => onClick(article.id)}
    style={{ background: colors.surface, borderColor: colors.border }}
  >
    {/* Image */}
    <div className="aspect-16/10 overflow-hidden relative">
      {article.image ? (
        <ThemeImage
          {...getResponsiveImageAttributes(article, imageMode)}
          alt={decodeEntities(article.title)}
          loading="lazy"
          className="w-full h-full object-cover transition-transform duration-500 group-hover:scale-110"
        />
      ) : (
        <div
          className="w-full h-full"
          style={{
            background: `linear-gradient(135deg, ${getCategoryColor(article.category)}40, ${colors.surface})`,
          }}
        />
      )}

      {/* Category Badge */}
      <div className="absolute top-3 left-3">
        <CategoryBadge
          category={article.category}
          onClick={() => onCategoryClick?.(article.category)}
          colors={colors}
        />
      </div>
    </div>

    {/* Content */}
    <div className="p-4">
      <h3
        className="font-bold text-lg mb-2 line-clamp-2 leading-snug group-hover:opacity-70 transition-opacity"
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
      </h3>

      <div className="flex items-center gap-2 text-xs" style={{ color: colors.textMuted }}>
        <DigestAvatar name={article.author} email={authorEmail} url={authorAvatar} size="w-6 h-6" />
        <span className="font-medium">{article.author}</span>
        <span>&bull;</span>
        <span>
          {formatDate(getPostPublishTimestamp(article), settings.timeZone, settings.dateFormat)}
        </span>
      </div>
    </div>
  </div>
);

export default DigestCard;
