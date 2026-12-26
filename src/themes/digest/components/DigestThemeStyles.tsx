import React from 'react';
import { DarkModeStyles } from '../../../styles/DarkModeStyles';

// ===== DIGEST GLOBAL STYLES =====
// Unique Digest visual styling - vibrant and distinct from TechPress
const DigestThemeStyles: React.FC = () => (
  <>
    <DarkModeStyles prefix="digest" accentColor="var(--digest-accent, #00D1D1)" />
    <style>{`
        /* Additional theme-specific overrides */
        .dark .digest-content h1,
        .dark .digest-content h2,
        .dark .digest-content h3,
        .dark .digest-content h4,
        .dark .digest-content h5,
        .dark .digest-content h6 {
            color: #ffffff !important;
        }

        /* ===== DIGEST UNIQUE STYLING ===== */
        .dark .digest-category-pill {
            box-shadow: 0 0 12px var(--pill-color, rgba(0, 209, 209, 0.4));
            transition: all 0.3s ease;
        }
        .dark .digest-category-pill:hover {
            box-shadow: 0 0 20px var(--pill-color, rgba(0, 209, 209, 0.6));
            transform: translateY(-1px);
        }

        .digest-card {
            transition: all 0.3s cubic-bezier(0.4, 0, 0.2, 1);
            position: relative;
            overflow: hidden;
        }
        .digest-card::before {
            content: '';
            position: absolute;
            inset: 0;
            opacity: 0;
            transition: opacity 0.3s ease;
            pointer-events: none;
        }
        .dark .digest-card::before {
            background: linear-gradient(145deg, rgba(255, 255, 255, 0.05) 0%, transparent 50%);
        }
        .digest-card:hover::before {
            opacity: 1;
        }
        .dark .digest-card:hover {
            border-color: rgba(0, 209, 209, 0.3) !important;
            box-shadow: 0 8px 30px rgba(0, 0, 0, 0.4), 0 0 20px rgba(0, 209, 209, 0.1);
        }
        .digest-card:hover {
            transform: translateY(-2px);
            box-shadow: 0 12px 40px rgba(0, 0, 0, 0.1);
        }

        .dark .digest-hero-accent {
            box-shadow: 0 0 30px var(--digest-accent, rgba(0, 209, 209, 0.5));
            animation: pulse-glow 2s ease-in-out infinite;
        }
        @keyframes pulse-glow {
            0%, 100% { opacity: 0.8; }
            50% { opacity: 1; }
        }

        .digest-nav {
            backdrop-filter: blur(12px) saturate(180%);
            -webkit-backdrop-filter: blur(12px) saturate(180%);
        }

        .digest-warm-shadow {
            box-shadow: 0 4px 20px rgba(0, 0, 0, 0.05);
        }
    `}</style>
  </>
);

export default DigestThemeStyles;
