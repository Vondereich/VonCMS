// ===== DIGEST SETTINGS TYPE =====
export interface DigestSettings {
  accentColor: string;
  showHero: boolean;
  gridColumns: 2 | 3 | 4;
  heroStyle: 'split' | 'overlay' | 'minimal';
  showSidebar: boolean;
  showTrending: boolean;
  enableMarquee: boolean;
}

export const defaultDigestSettings: DigestSettings = {
  accentColor: '#00D1D1',
  showHero: true,
  gridColumns: 4,
  heroStyle: 'split',
  showSidebar: true,
  showTrending: true,
  enableMarquee: true,
};

// ===== CATEGORY COLORS =====
const categoryColors: Record<string, string> = {
  Tech: '#22c55e',
  Technology: '#22c55e',
  Science: '#8b5cf6',
  Culture: '#3b82f6',
  Business: '#f43f5e',
  Gear: '#f59e0b',
  Sports: '#ef4444',
  Entertainment: '#ec4899',
  Health: '#14b8a6',
  Politics: '#6366f1',
  default: '#00D1D1',
};

export const getCategoryColor = (category: string): string => {
  return categoryColors[category] || categoryColors['default'];
};

// ===== COLOR SYSTEM =====
// Digest has a unique vibrant palette - distinct from TechPress
export const getColors = (isDark: boolean, accentColor: string) => {
  // Helper to determine text contrast (YIQ)
  const getContrastColor = (hex: string) => {
    if (!hex || hex.length < 7) return '#ffffff';
    const r = parseInt(hex.substring(1, 3), 16);
    const g = parseInt(hex.substring(3, 5), 16);
    const b = parseInt(hex.substring(5, 7), 16);
    const yiq = (r * 299 + g * 587 + b * 114) / 1000;
    return yiq >= 128 ? '#000000' : '#ffffff';
  };

  // Detect if color is "Orange/Yellow-ish" to apply deeper tones in light mode
  const r = parseInt(accentColor.substring(1, 3), 16);
  const g = parseInt(accentColor.substring(3, 5), 16);
  const b = parseInt(accentColor.substring(5, 7), 16);
  const isOrange = !isDark && r > 200 && g > 140 && b < 100;

  const safeAccent = isOrange ? '#e67300' : accentColor; // Deeper orange for better visibility on white

  return {
    // Backgrounds - Digest uses warmer tones
    background: isDark ? '#0d0d12' : '#faf9f7',
    surface: isDark ? '#16161d' : '#ffffff',
    surfaceHover: isDark ? '#1e1e28' : '#f5f3f0',
    surfaceAlt: isDark ? '#121217' : '#f0eeeb',

    // Text
    text: isDark ? '#f5f5f7' : '#1a1a1a',
    textSecondary: isDark ? '#a8a8b3' : '#555555',
    textMuted: isDark ? '#6b6b78' : '#888888',

    // Borders
    border: isDark ? '#2a2a35' : '#e8e5e0',
    borderLight: isDark ? '#333340' : '#f0ede8',

    // Accent
    accent: accentColor,
    safeAccent: safeAccent,
    accentHover: isDark ? `${accentColor}cc` : safeAccent,
    accentGlow: `0 0 20px ${accentColor}40`,
    accentText: isDark ? accentColor : isOrange ? '#c2410c' : accentColor,
    accentContrast: getContrastColor(accentColor),

    // Nav
    nav: isDark ? 'rgba(13, 13, 18, 0.92)' : 'rgba(250, 249, 247, 0.95)',
    navText: isDark ? '#f5f5f7' : '#1a1a1a',

    // Card gradient overlay
    cardGradient: isDark
      ? 'linear-gradient(145deg, rgba(255,255,255,0.03) 0%, transparent 50%)'
      : 'linear-gradient(145deg, rgba(0,0,0,0.01) 0%, transparent 50%)',
  };
};
