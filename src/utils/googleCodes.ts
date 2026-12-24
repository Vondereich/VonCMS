/** Reads Google codes the way people paste them. Keep in step with public/document_seo_helper.php. */

const tagContent = (value: string): string =>
  (/content=["']([^"']+)["']/.exec(value)?.[1] ?? value).trim();

export const searchConsoleToken = (value: string): string => {
  const token = tagContent(value);
  return /^["']?google-site-verification\s*=\s*([\w-]+)["']?$/i.exec(token)?.[1] ?? token;
};

export const isSearchConsoleToken = (token: string): boolean => /^[\w-]+$/.test(token);

export const adsensePublisher = (value: string): string => {
  const publisher = tagContent(value);
  const id = /pub-\d+/i.exec(publisher)?.[0] ?? (/^\d{16}$/.test(publisher) && `pub-${publisher}`);
  return id ? `ca-${id.toLowerCase()}` : publisher;
};

export const isAdsensePublisher = (publisher: string): boolean => /^ca-pub-\d{16}$/.test(publisher);

/** Returns a Google tag ID, or an empty string when the text holds none that still collects data. */
export const googleAnalyticsId = (value: string): string => {
  const text = value.trim();
  const id = /^(?:GT?|AW|DC)-[A-Z0-9]+$/i.test(text)
    ? text
    : /(?:[?&]id=|['"])(GT?-[A-Z0-9]+)(?=['"&\s]|$)/i.exec(text)?.[1];
  return id?.toUpperCase() ?? '';
};
