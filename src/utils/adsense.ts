import { isAdsensePublisher } from './googleCodes';

/**
 * Google does not allow AdSense ads inside a frame, so its standard ad unit is the only
 * provider code that renders in the page. Pasted scripts are never run: the unit's own tag is
 * kept and VonCMS adds Google's loader itself.
 */
const LOADER_URL = 'https://pagead2.googlesyndication.com/pagead/js/adsbygoogle.js';
const LOADER_TAG =
  /^<script\b[^>]*\ssrc=["']?(?:https:)?\/\/pagead2\.googlesyndication\.com\/pagead\/js\/adsbygoogle\.js(?:\?[^"'\s>]*)?["']?(?=[\s>])[^>]*>\s*<\/script\s*>/i;
const REQUEST_TAG =
  /^<script>\s*\(\s*(?:window\.)?adsbygoogle\s*=\s*window\.adsbygoogle\s*\|\|\s*\[\s*\]\s*\)\s*\.push\(\s*\{\s*\}\s*\)\s*;?\s*<\/script\s*>/i;

const attribute = (tag: string, name: string): string =>
  new RegExp(`\\s${name}=["']([^"']*)["']`, 'i').exec(tag)?.[1] ?? '';

/** Recognize standard units. Only the HTML sanitizer may remove scripts from their markup. */
export const readAdsenseUnits = (content: string): { client: string } | null => {
  const units = content.match(/<ins\b[^>]*>/gi) ?? [];
  const valid = units.every(
    (unit) =>
      attribute(unit, 'class').split(/\s+/).includes('adsbygoogle') &&
      isAdsensePublisher(attribute(unit, 'data-ad-client')) &&
      /^\d+$/.test(attribute(unit, 'data-ad-slot'))
  );
  if (!units[0] || !valid) return null;
  // A mixed snippet needs the sandbox, even when it contains a valid AdSense unit.
  for (const match of content.matchAll(/<script\b/gi)) {
    const script = content.slice(match.index);
    if (!LOADER_TAG.test(script) && !REQUEST_TAG.test(script)) return null;
  }
  return { client: attribute(units[0], 'data-ad-client') };
};

const requestedUnits = new WeakSet<Element>();

/** Loads Google's script once per page and asks it to fill each new unit once. */
export const requestAdsenseUnits = (container: HTMLElement, client: string): void => {
  if (!document.querySelector(`script[src^="${LOADER_URL}"]`)) {
    const loader = document.createElement('script');
    loader.async = true;
    loader.crossOrigin = 'anonymous';
    loader.src = `${LOADER_URL}?client=${client}`;
    document.head.appendChild(loader);
  }
  container.querySelectorAll('ins.adsbygoogle').forEach((unit) => {
    if (requestedUnits.has(unit)) return;
    requestedUnits.add(unit);
    try {
      (window.adsbygoogle ||= []).push({});
    } catch {
      // Google throws when a unit cannot be filled, for example with no visible width.
    }
  });
};
