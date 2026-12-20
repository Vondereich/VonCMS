import React, { useState, useEffect, useCallback, useRef } from 'react';
import { X, ChevronLeft, ChevronRight } from 'lucide-react';

const SWIPE_THRESHOLD_PX = 50;
const SWIPE_VERTICAL_TOLERANCE_PX = 80;

export const GlobalLightbox: React.FC = () => {
  const [isOpen, setIsOpen] = useState(false);
  const [currentImage, setCurrentImage] = useState<string>('');
  const [gallery, setGallery] = useState<string[]>([]);
  const [currentIndex, setCurrentIndex] = useState(0);
  const touchStartRef = useRef<{ x: number; y: number } | null>(null);
  const dialogRef = useRef<HTMLDivElement | null>(null);
  const closeButtonRef = useRef<HTMLButtonElement | null>(null);
  const previouslyFocusedRef = useRef<HTMLElement | null>(null);

  // Listen for article hero and content image clicks.
  useEffect(() => {
    const handleImageClick = (e: MouseEvent) => {
      if (!(e.target instanceof Element)) return;
      const target = e.target;
      const img =
        target instanceof HTMLImageElement
          ? target
          : target.closest('[data-voncms-hero-trigger]')?.querySelector('img');
      if (!img || img.closest('a')) return;
      const articleMedia =
        img.matches('[data-voncms-article-hero]') || img.closest('[data-voncms-article-body]');
      const contentContainer = articleMedia
        ? img.closest('main') || img.closest('article')
        : img.closest('.prose') || img.closest('.post-content');

      if (contentContainer) {
        const selector = articleMedia
          ? '[data-voncms-article-hero], [data-voncms-article-body] img'
          : 'img';
        const allImages = Array.from(contentContainer.querySelectorAll<HTMLImageElement>(selector))
          .filter((image) => !image.closest('a'))
          .map((image) => image.src)
          .filter(Boolean);

        const clickedSrc = img.src;
        const index = allImages.indexOf(clickedSrc);

        if (index !== -1) {
          setGallery(allImages);
          setCurrentIndex(index);
          setCurrentImage(clickedSrc);
          setIsOpen(true);
          e.preventDefault();
          e.stopPropagation();
        }
      }
    };

    document.addEventListener('click', handleImageClick);
    return () => document.removeEventListener('click', handleImageClick);
  }, []);

  const close = useCallback(() => setIsOpen(false), []);

  const next = useCallback(() => {
    setCurrentIndex((previousIndex) => (previousIndex + 1) % gallery.length);
  }, [gallery.length]);

  const prev = useCallback(() => {
    setCurrentIndex((previousIndex) => (previousIndex - 1 + gallery.length) % gallery.length);
  }, [gallery.length]);

  // Keyboard Navigation
  useEffect(() => {
    if (!isOpen) return;

    previouslyFocusedRef.current =
      document.activeElement instanceof HTMLElement ? document.activeElement : null;
    const previousOverflow = document.body.style.overflow;
    document.body.style.overflow = 'hidden';
    const focusTimer = window.setTimeout(() => {
      (closeButtonRef.current || dialogRef.current)?.focus();
    }, 0);

    const handleKeyDown = (e: KeyboardEvent) => {
      if (e.key === 'Escape') {
        e.preventDefault();
        close();
        return;
      }
      if (e.key === 'ArrowLeft') {
        e.preventDefault();
        prev();
        return;
      }
      if (e.key === 'ArrowRight') {
        e.preventDefault();
        next();
        return;
      }
      if (e.key !== 'Tab' || !dialogRef.current) return;

      const focusable = Array.from(
        dialogRef.current.querySelectorAll<HTMLElement>(
          'button:not([disabled]), [tabindex]:not([tabindex="-1"])'
        )
      ).filter((element) => element.offsetParent !== null);
      if (focusable.length === 0) {
        e.preventDefault();
        dialogRef.current.focus();
        return;
      }

      const first = focusable[0];
      const last = focusable[focusable.length - 1];
      if (e.shiftKey && document.activeElement === first) {
        e.preventDefault();
        last.focus();
      } else if (!e.shiftKey && document.activeElement === last) {
        e.preventDefault();
        first.focus();
      }
    };

    window.addEventListener('keydown', handleKeyDown);
    return () => {
      window.clearTimeout(focusTimer);
      window.removeEventListener('keydown', handleKeyDown);
      document.body.style.overflow = previousOverflow;
      previouslyFocusedRef.current?.focus({ preventScroll: true });
    };
  }, [close, isOpen, next, prev]);

  const handleTouchStart = (event: React.TouchEvent) => {
    if (gallery.length <= 1) return;

    const touch = event.touches[0];
    if (!touch) return;

    touchStartRef.current = { x: touch.clientX, y: touch.clientY };
  };

  const handleTouchEnd = (event: React.TouchEvent) => {
    const start = touchStartRef.current;
    touchStartRef.current = null;

    if (!start || gallery.length <= 1) return;

    const touch = event.changedTouches[0];
    if (!touch) return;

    const deltaX = touch.clientX - start.x;
    const deltaY = touch.clientY - start.y;

    if (
      Math.abs(deltaX) < SWIPE_THRESHOLD_PX ||
      Math.abs(deltaY) > SWIPE_VERTICAL_TOLERANCE_PX ||
      Math.abs(deltaX) < Math.abs(deltaY) * 1.2
    ) {
      return;
    }

    if (deltaX < 0) next();
    else prev();
  };

  // Sync currentImage with index when it changes
  useEffect(() => {
    if (gallery.length > 0) {
      setCurrentImage(gallery[currentIndex]);
    }
  }, [currentIndex, gallery]);

  if (!isOpen) return null;

  return (
    <div
      ref={dialogRef}
      role="dialog"
      aria-modal="true"
      aria-label="Image lightbox"
      tabIndex={-1}
      className="modal-enter fixed inset-0 z-9999 flex items-center justify-center bg-black/95 backdrop-blur-xs"
      onTouchStart={handleTouchStart}
      onTouchEnd={handleTouchEnd}
      onPointerDown={(event) => {
        if (event.target === event.currentTarget) close();
      }}
    >
      {/* Controls */}
      <button
        ref={closeButtonRef}
        type="button"
        onClick={close}
        className="absolute top-4 right-4 text-white p-2 hover:bg-white/10 rounded-full transition-colors z-50"
        aria-label="Close image lightbox"
      >
        <X size={32} />
      </button>

      {/* Navigation */}
      {gallery.length > 1 && (
        <>
          <button
            type="button"
            onClick={prev}
            className="absolute left-4 top-1/2 -translate-y-1/2 text-white p-4 hover:bg-white/10 rounded-full transition-colors z-50 hidden md:block"
            aria-label="Previous image"
          >
            <ChevronLeft size={48} />
          </button>
          <button
            type="button"
            onClick={next}
            className="absolute right-4 top-1/2 -translate-y-1/2 text-white p-4 hover:bg-white/10 rounded-full transition-colors z-50 hidden md:block"
            aria-label="Next image"
          >
            <ChevronRight size={48} />
          </button>
        </>
      )}

      {/* Image */}
      <div className="relative max-w-full max-h-screen p-4 flex items-center justify-center">
        <img
          src={currentImage}
          alt={`Gallery ${currentIndex + 1}`}
          className="max-w-full max-h-[90vh] object-contain shadow-2xl rounded-xs select-none"
          onClick={(e) => e.stopPropagation()}
        />

        {/* Counter */}
        {gallery.length > 1 && (
          <div className="absolute -bottom-10 left-1/2 -translate-x-1/2 text-white/70 text-sm font-medium bg-black/50 px-3 py-1 rounded-full">
            {currentIndex + 1} / {gallery.length}
          </div>
        )}
      </div>
    </div>
  );
};
