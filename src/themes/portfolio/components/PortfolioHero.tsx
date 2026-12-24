import ThemeImage from '../../shared/ThemeImage';

// Theme SDK
import { getResponsiveImageAttributes } from '../../shared';
import {
  PortfolioSettings,
  PortfolioColors,
  getAnimationClass,
  getAnimationStyle,
} from '../portfolioTheme';
import SocialLinks from './SocialLinks';

interface PortfolioHeroProps {
  settings: PortfolioSettings;
  name: string;
  tagline: string;
  colors: PortfolioColors;
  isDark?: boolean;
  featuredImage?: string;
  featuredImageSrcSet?: string;
}

// ===== HERO COMPONENTS =====

// Fullscreen Hero
export const HeroFullscreen = ({ settings, name, tagline, colors }: PortfolioHeroProps) => (
  <section
    className="relative min-h-screen flex items-center justify-center overflow-hidden"
    style={{ background: colors.bg }}
  >
    {/* Animated gradient background */}
    <div
      className="absolute inset-0 opacity-30"
      style={{
        background: colors.gradientPrimary,
        filter: 'blur(100px)',
        transform: 'scale(1.2)',
      }}
    />

    {/* Grid pattern overlay */}
    <div
      className="absolute inset-0 opacity-10"
      style={{
        backgroundImage: `radial-gradient(${colors.accent} 1px, transparent 1px)`,
        backgroundSize: '30px 30px',
      }}
    />

    {/* Content */}
    <div className="relative z-10 text-center px-6 max-w-4xl mx-auto">
      <div
        className={getAnimationClass(settings.animationStyle)}
        style={getAnimationStyle(settings.animationStyle, 0)}
      >
        <span
          className="inline-block px-4 py-2 rounded-full text-sm font-medium mb-6"
          style={{
            background: colors.accentLight,
            color: colors.accent,
          }}
        >
          {settings.heroWelcomeText}
        </span>
      </div>

      <h1
        className={`text-2xl sm:text-3xl md:text-4xl lg:text-5xl font-bold mb-6 ${getAnimationClass(settings.animationStyle)}`}
        style={{ color: colors.text, ...getAnimationStyle(settings.animationStyle, 1) }}
      >
        {name || 'Creative Portfolio'}
      </h1>

      <p
        className={`text-xl md:text-2xl max-w-2xl mx-auto mb-10 ${getAnimationClass(settings.animationStyle)}`}
        style={{ color: colors.textSecondary, ...getAnimationStyle(settings.animationStyle, 2) }}
      >
        {tagline || 'Showcasing creative works and professional projects'}
      </p>

      <div
        className={getAnimationClass(settings.animationStyle)}
        style={getAnimationStyle(settings.animationStyle, 3)}
      >
        <a
          href="#projects"
          className="inline-flex items-center gap-2 px-8 py-4 rounded-full font-semibold text-white transition-all hover:scale-105 hover:shadow-lg"
          style={{ background: colors.gradientPrimary }}
        >
          {settings.heroButtonText}
          <svg className="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
            <path
              strokeLinecap="round"
              strokeLinejoin="round"
              strokeWidth={2}
              d="M19 14l-7 7m0 0l-7-7m7 7V3"
            />
          </svg>
        </a>
      </div>

      {/* Social Links */}
      <div
        className={getAnimationClass(settings.animationStyle)}
        style={getAnimationStyle(settings.animationStyle, 4)}
      >
        <SocialLinks settings={settings} colors={colors} />
      </div>
    </div>

    {/* Scroll indicator */}
    <div className="absolute bottom-8 left-1/2 -translate-x-1/2 animate-bounce">
      <div
        className="w-6 h-10 rounded-full border-2 flex items-start justify-center p-2"
        style={{ borderColor: colors.textMuted }}
      >
        <div
          className="w-1.5 h-3 rounded-full animate-pulse"
          style={{ background: colors.accent }}
        />
      </div>
    </div>
  </section>
);

// Split Hero
export const HeroSplit = ({
  settings,
  name,
  tagline,
  colors,
  featuredImage,
  featuredImageSrcSet,
}: PortfolioHeroProps) => (
  <section className="min-h-screen grid md:grid-cols-2" style={{ background: colors.bg }}>
    {/* Left: Content */}
    <div className="flex items-center justify-center p-8 md:p-16 order-2 md:order-1">
      <div className="max-w-lg">
        <span
          className={`inline-block px-4 py-2 rounded-full text-sm font-medium mb-6 ${getAnimationClass(settings.animationStyle)}`}
          style={{
            background: colors.accentLight,
            color: colors.accent,
            ...getAnimationStyle(settings.animationStyle, 0),
          }}
        >
          Portfolio
        </span>

        <h1
          className={`text-2xl sm:text-3xl md:text-4xl lg:text-5xl font-bold mb-6 ${getAnimationClass(settings.animationStyle)}`}
          style={{ color: colors.text, ...getAnimationStyle(settings.animationStyle, 1) }}
        >
          {name || 'Creative Portfolio'}
        </h1>

        <p
          className={`text-lg mb-8 ${getAnimationClass(settings.animationStyle)}`}
          style={{ color: colors.textSecondary, ...getAnimationStyle(settings.animationStyle, 2) }}
        >
          {tagline || 'Showcasing creative works and professional projects'}
        </p>

        <div
          className={`flex gap-4 ${getAnimationClass(settings.animationStyle)}`}
          style={getAnimationStyle(settings.animationStyle, 3)}
        >
          <a
            href="#projects"
            className="px-6 py-3 rounded-full font-medium text-white transition-all hover:scale-105"
            style={{ background: colors.gradientPrimary }}
          >
            View Projects
          </a>
        </div>

        {/* Social Links */}
        <div
          className={getAnimationClass(settings.animationStyle)}
          style={getAnimationStyle(settings.animationStyle, 4)}
        >
          <SocialLinks settings={settings} colors={colors} />
        </div>
      </div>
    </div>

    {/* Right: Image */}
    <div
      className="relative min-h-[50vh] md:min-h-screen order-1 md:order-2"
      style={{ background: colors.gradientPrimary }}
    >
      {featuredImage && (
        <ThemeImage
          {...getResponsiveImageAttributes(
            { image: featuredImage, imageSrcSet: featuredImageSrcSet },
            'splitHero'
          )}
          alt="Featured"
          fetchPriority="high"
          className="absolute inset-0 w-full h-full object-cover mix-blend-overlay opacity-60"
        />
      )}
      {/* Decorative shapes */}
      <div className="absolute bottom-0 left-0 w-full h-32 bg-linear-to-t from-black/20 to-transparent" />
    </div>
  </section>
);

// Minimal Hero
export const HeroMinimal = ({ settings, name, tagline, colors }: PortfolioHeroProps) => (
  <section className="py-20 px-6" style={{ background: colors.bg }}>
    <div className="max-w-4xl mx-auto text-center">
      <h1
        className={`text-2xl sm:text-3xl md:text-4xl font-bold mb-4 ${getAnimationClass(settings.animationStyle)}`}
        style={{ color: colors.text, ...getAnimationStyle(settings.animationStyle, 0) }}
      >
        {name || 'Portfolio'}
      </h1>
      <p
        className={`text-lg ${getAnimationClass(settings.animationStyle)}`}
        style={{ color: colors.textSecondary, ...getAnimationStyle(settings.animationStyle, 1) }}
      >
        {tagline || 'Creative works & projects'}
      </p>
    </div>
  </section>
);
