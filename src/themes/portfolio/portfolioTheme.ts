import React from 'react';

// Type for Portfolio Settings
export interface PortfolioSettings {
  heroStyle: 'fullscreen' | 'split' | 'minimal';
  heroWelcomeText: string;
  heroButtonText: string;
  projectsTitle: string;
  projectsSubtitle: string;
  projectColumns: 2 | 3 | 4;
  animationStyle: 'fade' | 'slide' | 'none';
  accentColor: string;
  // Social Links
  githubUrl: string;
  linkedinUrl: string;
  twitterUrl: string;
  dribbbleUrl: string;
  instagramUrl: string;
  websiteUrl: string;
}

// Default settings
export const defaultSettings: PortfolioSettings = {
  heroStyle: 'fullscreen',
  heroWelcomeText: 'Welcome to my portfolio',
  heroButtonText: 'View My Work',
  projectsTitle: 'Featured Projects',
  projectsSubtitle: 'A showcase of my best work across design, development, and creative projects',
  projectColumns: 3,
  animationStyle: 'fade',
  accentColor: '#8B5CF6',
  // Social Links
  githubUrl: '',
  linkedinUrl: '',
  twitterUrl: '',
  dribbbleUrl: '',
  instagramUrl: '',
  websiteUrl: '',
};

// ===== CREATIVE COLOR PALETTE =====
export const getColors = (isDark: boolean, accent: string) => ({
  // Base colors
  bg: isDark ? '#0f0f0f' : '#fafafa',
  bgSecondary: isDark ? '#1a1a1a' : '#ffffff',
  bgTertiary: isDark ? '#252525' : '#f5f5f5',

  // Text
  text: isDark ? '#ffffff' : '#1a1a1a',
  textSecondary: isDark ? '#e5e5e5' : '#525252',
  textMuted: isDark ? '#a3a3a3' : '#737373',

  // Accent (creative gradient base)
  accent: accent,
  profileTitleHover: isDark ? accent : `color-mix(in srgb, ${accent} 40%, #1a1a1a)`,
  accentLight: isDark ? `${accent}40` : `${accent}20`,

  // Gradients (creative!)
  gradientPrimary: `linear-gradient(135deg, ${accent} 0%, #EC4899 50%, #F59E0B 100%)`,
  gradientSecondary: `linear-gradient(135deg, #3B82F6 0%, ${accent} 100%)`,
  gradientDark: isDark
    ? 'linear-gradient(180deg, rgba(0,0,0,0.8) 0%, rgba(0,0,0,0.4) 100%)'
    : 'linear-gradient(180deg, rgba(255,255,255,0.8) 0%, rgba(255,255,255,0.4) 100%)',

  // Card effects
  cardBorder: isDark ? 'rgba(255,255,255,0.1)' : 'rgba(0,0,0,0.08)',
  cardShadow: isDark ? '0 20px 40px rgba(0,0,0,0.4)' : '0 20px 40px rgba(0,0,0,0.1)',
  cardGlow: `0 0 60px ${accent}30`,
});

export type PortfolioColors = ReturnType<typeof getColors>;

// ===== ANIMATION CLASSES =====
export const getAnimationClass = (style: string | undefined) => {
  switch (style) {
    case 'fade':
      return 'opacity-0 animate-[fadeIn_0.6s_ease-out_forwards]';
    case 'slide':
      return 'opacity-0 translate-y-8 animate-[slideUp_0.6s_ease-out_forwards]';
    default:
      return '';
  }
};

export const getAnimationStyle = (style: string | undefined, delay = 0): React.CSSProperties =>
  style === 'fade' || style === 'slide' ? { animationDelay: `${delay * 100}ms` } : {};
