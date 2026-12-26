import React, { useEffect, useMemo, useRef } from 'react';
import { useLocation } from 'react-router';
import { AD_ALLOWED_STYLE_PROPS, sanitizeHtml } from '../../../utils/security';
import { readAdsenseUnits, requestAdsenseUnits } from '../../../utils/adsense';
import { BASE_PATH } from '../../../config/site.config';

interface AdBlockProps {
  content?: string;
  className?: string;
  slotId?: string; // e.g. 'header', 'sidebar', 'infeed'
}

export const AdBlock: React.FC<AdBlockProps> = ({ content, className, slotId }) => {
  const containerRef = useRef<HTMLDivElement>(null);
  const location = useLocation();
  const pathname = location.pathname;

  const { safeContent, requiresIsolation, adsenseClient } = useMemo(() => {
    if (!content) return { safeContent: '', requiresIsolation: false };
    try {
      const adOptions = {
        ADD_TAGS: ['script', 'iframe', 'ins', 'div', 'span', 'a', 'img'],
        ADD_ATTR: [
          'src',
          'async',
          'crossorigin',
          'style',
          'class',
          'id',
          'target',
          'width',
          'height',
          'allow',
          'frameborder',
          'scrolling',
          'href',
          'alt',
        ],
        ALLOW_DATA_ATTR: true,
        FORCE_BODY: true,
        styleAllowlist: AD_ALLOWED_STYLE_PROPS,
        sandboxedAdContent: true,
      };
      const activeMarkup = /<(script|iframe|style|form|input|button|select|textarea)(?:\s|\/?>)/i;
      // Sanitized first, so a script inside an HTML comment does not count as part of the ad.
      const boundedContent = sanitizeHtml(content, adOptions);
      // Google also bans AdSense in floating boxes, so popups never get the in-page unit.
      const adsense = slotId === 'popup' ? null : readAdsenseUnits(boundedContent);
      if (adsense) {
        const unitContent = sanitizeHtml(content, { ...adOptions, FORBID_TAGS: ['script'] });
        if (!activeMarkup.test(unitContent)) {
          return {
            safeContent: unitContent,
            requiresIsolation: false,
            adsenseClient: adsense.client,
          };
        }
      }
      const isolatedContent = sanitizeHtml(content, {
        ...adOptions,
        preserveSandboxedAdStyles: true,
      });
      // Additional layout CSS is safe only inside the opaque-origin iframe, never the page.
      const requiresIsolation =
        boundedContent !== isolatedContent || activeMarkup.test(isolatedContent);
      return {
        safeContent: requiresIsolation ? isolatedContent : boundedContent,
        requiresIsolation,
      };
    } catch {
      return { safeContent: '', requiresIsolation: false };
    }
  }, [content, slotId]);

  useEffect(() => {
    if (adsenseClient && containerRef.current) {
      requestAdsenseUnits(containerRef.current, adsenseClient);
    }
  }, [safeContent, pathname, adsenseClient]);

  useEffect(() => {
    if (!requiresIsolation || !containerRef.current || !safeContent) return;

    const iframe = document.createElement('iframe');
    iframe.style.width = '100%';
    iframe.style.maxWidth = '100%';
    iframe.style.minWidth = '0';
    iframe.style.border = 'none';
    iframe.style.overflow = 'hidden';
    iframe.style.display = 'block';
    iframe.style.height = '1px';
    iframe.title = 'Advertisement';
    iframe.setAttribute('scrolling', 'no');
    // The ad stays isolated, but the advertiser page it opens is a normal tab with its own storage.
    iframe.setAttribute(
      'sandbox',
      'allow-scripts allow-popups allow-popups-to-escape-sandbox allow-forms allow-modals'
    );

    const handleMessage = (event: MessageEvent) => {
      if (event.source !== iframe.contentWindow) return;
      const height = Number(event.data?.height);
      if (event.data?.type === 'adHeight' && Number.isFinite(height) && height > 0 && iframe) {
        iframe.style.height = Math.min(Math.ceil(height), 10000) + 'px';
      }
    };
    window.addEventListener('message', handleMessage);

    const finalHtml = `
        <!DOCTYPE html>
        <html>
        <head>
          <base href="${window.location.origin}${BASE_PATH}" target="_blank">
          <style>
            /* Match the embedding page so the browser keeps the iframe canvas transparent. */
            html {
              color-scheme: light dark;
            }

            html, body {
              width: 100%;
              max-width: 100%;
              min-width: 0;
              margin: 0;
              padding: 0;
              overflow: hidden;
              box-sizing: border-box;
            }

            body {
              display: flow-root;
              min-height: 1px;
            }
          </style>
        </head>
        <body>
          ${safeContent}
          <script>
            // The block keeps these names apart from the ad's own globals.
            {
              // Links aimed at the page or the frame would be blocked or load inside the ad box.
              document.addEventListener('click', (event) => {
                const link = event.target instanceof Element && event.target.closest('a[target]');
                if (link) link.target = '_blank';
              }, true);
              // Banner sizes are fixed by the provider, so a wider ad shrinks to fit instead of being cut.
              const fitWidth = () => {
                const { style } = document.body;
                style.width = style.maxWidth = style.transform = '';
                const slotWidth = document.documentElement.clientWidth;
                const adWidth = document.body.scrollWidth;
                if (!slotWidth || adWidth <= slotWidth + 1) return 1;
                style.width = adWidth + 'px';
                style.maxWidth = 'none';
                style.transformOrigin = '0 0';
                style.transform = 'scale(' + slotWidth / adWidth + ')';
                return slotWidth / adWidth;
              };
              const updateHeight = () => {
                const scale = fitWidth();
                const height = Math.ceil(scale * Math.max(
                  document.body.scrollHeight,
                  document.body.offsetHeight
                ));
                if (height > 0 && window.parent) {
                  window.parent.postMessage({ type: 'adHeight', height: height }, '*');
                }
              };
              window.onload = () => requestAnimationFrame(updateHeight);
              requestAnimationFrame(updateHeight);
              window.setTimeout(updateHeight, 100);
              window.setTimeout(updateHeight, 500);
              window.setTimeout(updateHeight, 1000);
              if (window.ResizeObserver) {
                const observer = new ResizeObserver(() => updateHeight());
                observer.observe(document.body);
              }
              let lastWidth = window.innerWidth;
              window.addEventListener('resize', () => {
                if (window.innerWidth === lastWidth) return;
                lastWidth = window.innerWidth;
                updateHeight();
                // Responsive ads often resize themselves a moment later.
                window.setTimeout(updateHeight, 500);
              });
            }
          </script>
        </body>
        </html>
      `;
    iframe.srcdoc = finalHtml;
    containerRef.current.replaceChildren();
    containerRef.current.appendChild(iframe);

    return () => {
      window.removeEventListener('message', handleMessage);
      // Remove only the iframe owned by this effect, never a newer container's markup.
      iframe.remove();
    };
  }, [safeContent, pathname, requiresIsolation]);

  if (!safeContent) return null;

  const wrapperKey = pathname + (slotId || '');
  const wrapperProps = {
    id: slotId ? `ad-slot-${slotId}` : undefined,
    className: `ad-slot-wrapper ${slotId ? `ad-slot-${slotId}` : ''} ${className || ''}`,
    style: {
      minHeight: '1px',
      display: 'flex',
      justifyContent: 'center',
      alignItems: 'center',
      width: '100%',
      maxWidth: '100%',
      minWidth: '0',
      overflow: 'hidden',
      margin: '0 auto',
      boxSizing: 'border-box' as const,
    },
  };

  // Only sanitized markup without scripts, frames, or stylesheet tags may share theme CSS.
  if (!requiresIsolation) {
    return (
      <div
        key={wrapperKey}
        {...wrapperProps}
        ref={containerRef}
        className={`${wrapperProps.className} **:box-border **:min-w-0 [&_a]:inline-block [&_a]:max-w-full [&_div]:max-w-full [&_iframe]:w-full [&_iframe]:max-w-full [&_iframe]:align-middle [&_img]:inline-block [&_img]:h-auto [&_img]:max-w-full [&_ins]:inline-block [&_ins]:w-full [&_ins]:max-w-full`}
        style={{
          ...wrapperProps.style,
          // Google measures the slot, and a flex item around an empty unit has no width.
          display: adsenseClient ? 'block' : 'flex',
          textAlign: 'center' as const,
        }}
        // nosemgrep: react-dangerouslysetinnerhtml -- non-executable ad markup is rendered only after sanitizeHtml builds safeContent.
        dangerouslySetInnerHTML={{ __html: safeContent }}
      />
    );
  }

  // Active content and stylesheets use the isolated container handled by useEffect.
  return <div key={wrapperKey} {...wrapperProps} ref={containerRef} />;
};

export default AdBlock;
