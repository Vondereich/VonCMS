const path = require('node:path');

// Large files keep some parts in sibling modules. A source contract covers the file with its parts.
// Paths are relative to the main file and follow the order of the original source.
const sourceModules = {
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
  'public/api/schema_repair_helper.php': [
    'schema_definitions_helper.php',
    'schema_repair_helper.php',
  ],
  'public/api/tools/wp_import.php': [
    'wp_content_helper.php',
    'wp_image_helper.php',
    'wp_import.php',
  ],
};

// Returns the joined source for a listed file, or the file itself.
const readSplitSource = (read, file) =>
  sourceModules[file]
    ? sourceModules[file]
        .map((module) => read(path.posix.join(path.posix.dirname(file), module)))
        .join('\n')
    : read(file);

module.exports = { readSplitSource };
