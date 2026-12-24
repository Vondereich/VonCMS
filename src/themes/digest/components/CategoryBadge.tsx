import React from 'react';
import { getPublicCategoryHref } from '../../../utils/siteUtils';
import { handleCrawlableLinkClick } from '../../../utils/linkEvents';
import { getColors } from '../digestTheme';

// ===== CATEGORY BADGE =====
const CategoryBadge: React.FC<{
  category: string;
  onClick?: () => void;
  size?: 'sm' | 'md';
  colors: ReturnType<typeof getColors>;
}> = ({ category, onClick, size = 'sm', colors }) => {
  const label = category || 'General';

  return (
    <a
      href={getPublicCategoryHref(label)}
      title={label}
      onClick={(e) => {
        e.stopPropagation();
        handleCrawlableLinkClick(e, () => onClick?.());
      }}
      className={`
inline-flex max-w-40 sm:max-w-48 items-center overflow-hidden rounded font-bold uppercase tracking-wider cursor-pointer
transition-all hover:scale-105 hover:shadow-lg whitespace-nowrap digest-category-pill
                ${size === 'sm' ? 'px-2.5 py-1 text-[10px]' : 'px-3 py-1.5 text-xs'}
`}
      style={
        {
          backgroundColor: colors.safeAccent,
          color: colors.accentContrast,
          '--pill-color': `${colors.accent}66`,
        } as React.CSSProperties & { '--pill-color': string }
      }
    >
      <span className="truncate">{label}</span>
    </a>
  );
};

export default CategoryBadge;
