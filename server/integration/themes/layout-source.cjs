const path = require('node:path');

// Bundled theme layouts keep their components in sibling modules. Contracts cover the whole theme.
const themeLayoutModules = {
  'src/themes/portfolio/Layout.tsx': [
    'portfolioTheme.ts',
    'components/SocialLinks.tsx',
    'components/PortfolioHero.tsx',
    'components/ProjectCard.tsx',
    'components/ProjectsSection.tsx',
    'components/PortfolioFooter.tsx',
    'components/PortfolioNav.tsx',
    'components/SingleProject.tsx',
    'components/SinglePage.tsx',
    'components/PortfolioProfile.tsx',
    'Layout.tsx',
  ],
  'src/themes/digest/Layout.tsx': [
    'components/DigestThemeStyles.tsx',
    'components/TrendingTicker.tsx',
    'digestTheme.ts',
    'components/DigestAvatar.tsx',
    'components/CategoryBadge.tsx',
    'components/DigestHero.tsx',
    'components/DigestCard.tsx',
    'components/DigestFooter.tsx',
    'components/DigestProfile.tsx',
    'Layout.tsx',
  ],
  'src/themes/default/Layout.tsx': [
    'components/UserAvatar.tsx',
    'components/TrendingTicker.tsx',
    'Layout.tsx',
    'components/HomeView.tsx',
    'components/SinglePostView.tsx',
  ],
  'src/themes/corporate-pro/Layout.tsx': ['components/CorporateProfile.tsx', 'Layout.tsx'],
};

// Returns the joined theme source for a listed layout, or the file itself.
const readThemeSource = (read, file) =>
  themeLayoutModules[file]
    ? themeLayoutModules[file]
        .map((module) => read(path.posix.join(path.posix.dirname(file), module)))
        .join('\n')
    : read(file);

module.exports = { readThemeSource, themeLayoutModules };
