export type ContentImageSizes = Record<string, [width: number, height: number]>;

/**
 * Give article images the real file size reported by the server, so the browser can hold their
 * space before they load. Only the rendered copy changes; the editor keeps the saved markup.
 */
export const applyContentImageSizes = (html: string, sizes?: ContentImageSizes): string => {
  if (!sizes || !html || typeof document === 'undefined') return html;
  const template = document.createElement('template');
  template.innerHTML = html;
  let changed = false;
  template.content.querySelectorAll('img[src]').forEach((image) => {
    const [width, height] = sizes[image.getAttribute('src') || ''] || [];
    if (!width || !height) return;
    const saved = (name: string) => Number(image.getAttribute(name) || NaN);
    if (saved('width') > 0 && saved('height') > 0) return;
    // An author's own width stays; only the matching height is added.
    const shownWidth = saved('width') > 0 ? saved('width') : width;
    image.setAttribute('width', String(shownWidth));
    image.setAttribute('height', String(Math.round((shownWidth * height) / width)));
    changed = true;
  });
  return changed ? template.innerHTML : html;
};
