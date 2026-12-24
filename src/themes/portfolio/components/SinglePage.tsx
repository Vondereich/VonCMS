import { Page } from '../../../types';
import { getPublicHomeHref } from '../../../utils/siteUtils';
import { handleCrawlableLinkClick } from '../../../utils/linkEvents';

// Theme SDK
import { ContentRenderer } from '../../shared';
import { PortfolioColors } from '../portfolioTheme';

// ===== SINGLE PAGE VIEW =====
const SinglePage = ({
  page,
  colors,
  onBack,
}: {
  page: Page;
  colors: PortfolioColors;
  onBack: () => void;
}) => (
  <article style={{ background: colors.bg }} className="min-h-screen">
    {/* Simple Hero */}
    <div className="relative h-[40vh] bg-black/50">
      <div className="w-full h-full" style={{ background: colors.gradientPrimary }} />
      <div className="absolute inset-0" style={{ background: colors.gradientDark, opacity: 0.8 }} />

      {/* Back button */}
      <a
        href={getPublicHomeHref()}
        onClick={(event) => handleCrawlableLinkClick(event, onBack)}
        className="absolute top-24 left-6 flex items-center gap-2 px-4 py-2 rounded-full text-white bg-black/30 backdrop-blur-xs hover:bg-black/50 transition-colors z-10"
      >
        <svg className="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
          <path strokeLinecap="round" strokeLinejoin="round" strokeWidth={2} d="M15 19l-7-7 7-7" />
        </svg>
        Back
      </a>

      {/* Title */}
      <div className="absolute bottom-0 left-0 right-0 p-8 md:p-16 flex justify-center">
        <h1
          className="text-2xl sm:text-3xl md:text-4xl lg:text-5xl font-bold mb-4 text-center"
          style={{ color: colors.text }}
        >
          {page.title}
        </h1>
      </div>
    </div>

    {/* Content */}
    <div className="max-w-4xl mx-auto px-6 py-16">
      <ContentRenderer
        className="prose prose-lg dark:prose-invert max-w-none"
        style={{ color: colors.text }}
        html={page.content || ''}
      />
    </div>
  </article>
);

export default SinglePage;
