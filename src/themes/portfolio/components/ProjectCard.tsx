import { useState } from 'react';
import { Post, SiteSettings } from '../../../types';
import { getPermalink } from '../../../utils/siteUtils';
import { handleCrawlableLinkClick } from '../../../utils/linkEvents';
import ThemeImage from '../../shared/ThemeImage';

// Theme SDK
import { decodeEntities, getResponsiveImageAttributes } from '../../shared';
import {
  PortfolioColors,
  PortfolioSettings,
  getAnimationClass,
  getAnimationStyle,
} from '../portfolioTheme';

// ===== PROJECT CARD =====
const ProjectCard = ({
  project,
  colors,
  settings,
  siteSettings,
  index,
  onClick,
  imageMode = 'gridThreeMd',
  titleHoverColor = colors.accent,
}: {
  project: Post;
  colors: PortfolioColors;
  settings:
    PortfolioSettings | (SiteSettings & { animationStyle?: PortfolioSettings['animationStyle'] });
  siteSettings: SiteSettings;
  index: number;
  onClick: (id: string) => void;
  imageMode?: Parameters<typeof getResponsiveImageAttributes>[1];
  titleHoverColor?: string;
}) => {
  const [isHovered, setIsHovered] = useState(false);

  return (
    <article
      className={`group relative overflow-hidden rounded-2xl cursor-pointer transition-all duration-500 ${getAnimationClass(settings.animationStyle)}`}
      style={{
        background: colors.bgSecondary,
        border: `1px solid ${colors.cardBorder}`,
        boxShadow: isHovered ? colors.cardGlow : colors.cardShadow,
        transform: isHovered ? 'translateY(-8px) scale(1.02)' : 'translateY(0) scale(1)',
        ...getAnimationStyle(settings.animationStyle, Math.min(index, 2)),
      }}
      onMouseEnter={() => setIsHovered(true)}
      onMouseLeave={() => setIsHovered(false)}
      onClick={() => onClick(project.id)}
    >
      {/* Image */}
      <div className="relative aspect-4/3 overflow-hidden">
        {project.image ? (
          <ThemeImage
            {...getResponsiveImageAttributes(project, imageMode)}
            alt={decodeEntities(project.title)}
            loading="lazy"
            className="w-full h-full object-cover transition-transform duration-700 group-hover:scale-110"
          />
        ) : (
          <div
            className="w-full h-full flex items-center justify-center"
            style={{ background: colors.gradientPrimary }}
          >
            <span className="text-6xl opacity-50">🎨</span>
          </div>
        )}

        {/* Overlay gradient */}
        <div
          className="absolute inset-0 opacity-0 group-hover:opacity-100 transition-opacity duration-300"
          style={{ background: `linear-gradient(180deg, transparent 0%, ${colors.accent}90 100%)` }}
        />

        {/* Category badge */}
        {project.category && (
          <span
            className="absolute top-4 left-4 px-3 py-1 rounded-full text-xs font-medium text-white"
            style={{ background: `${colors.accent}CC` }}
          >
            {project.category}
          </span>
        )}

        {/* View icon on hover */}
        <div className="absolute inset-0 flex items-center justify-center opacity-0 group-hover:opacity-100 transition-opacity duration-300">
          <div className="w-14 h-14 rounded-full bg-white/20 backdrop-blur-xs flex items-center justify-center">
            <svg
              className="w-6 h-6 text-white"
              fill="none"
              stroke="currentColor"
              viewBox="0 0 24 24"
            >
              <path
                strokeLinecap="round"
                strokeLinejoin="round"
                strokeWidth={2}
                d="M15 12a3 3 0 11-6 0 3 3 0 016 0z"
              />
              <path
                strokeLinecap="round"
                strokeLinejoin="round"
                strokeWidth={2}
                d="M2.458 12C3.732 7.943 7.523 5 12 5c4.478 0 8.268 2.943 9.542 7-1.274 4.057-5.064 7-9.542 7-4.477 0-8.268-2.943-9.542-7z"
              />
            </svg>
          </div>
        </div>
      </div>

      {/* Content */}
      <div className="p-6">
        <h3
          className="text-lg font-semibold mb-2 line-clamp-2 transition-colors duration-300"
          style={{ color: isHovered ? titleHoverColor : colors.text }}
        >
          <a
            href={getPermalink(project, siteSettings)}
            onClick={(event) =>
              handleCrawlableLinkClick(event, () => {
                onClick(project.id);
              })
            }
          >
            {decodeEntities(project.title)}
          </a>
        </h3>
        {project.excerpt && (
          <p className="text-sm line-clamp-2" style={{ color: colors.textSecondary }}>
            {decodeEntities(project.excerpt)}
          </p>
        )}
      </div>
    </article>
  );
};

export default ProjectCard;
