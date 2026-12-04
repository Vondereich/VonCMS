import React, { useEffect, useState } from 'react';

const PRIVATE_ENTRY_LOADER_DELAY_MS = 350;

interface PrivateEntryLoaderProps {
  label?: string;
  fullScreen?: boolean;
}

const PrivateEntryLoader: React.FC<PrivateEntryLoaderProps> = ({
  label = 'Loading secure access',
  fullScreen = true,
}) => {
  const [isVisible, setIsVisible] = useState(false);

  useEffect(() => {
    const timer = window.setTimeout(() => setIsVisible(true), PRIVATE_ENTRY_LOADER_DELAY_MS);
    return () => window.clearTimeout(timer);
  }, []);

  return (
    <div
      className={`flex items-center justify-center px-4 py-10 font-sans ${fullScreen ? 'min-h-screen bg-slate-50 dark:bg-admin-canvas' : 'min-h-48'}`}
      aria-busy="true"
    >
      {isVisible ? (
        <div
          className="flex h-14 w-14 items-center justify-center rounded-2xl border border-admin-border-strong bg-admin-panel shadow-lg shadow-slate-950/15"
          role="status"
          aria-live="polite"
        >
          <span className="h-6 w-6 animate-spin rounded-full border-[3px] border-slate-500 border-t-white motion-reduce:animate-none" />
          <span className="sr-only">{label}</span>
        </div>
      ) : null}
    </div>
  );
};

export default PrivateEntryLoader;
