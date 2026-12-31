import { API, BASE_PATH } from '../../../../config/site.config';
import { vonFetch } from '../../../../utils/api';

interface LibraryFile {
  path?: string;
  type?: string;
  storage?: string;
  extension?: string;
}

const CDN_TIMEOUT_MS = 15000;
const SERVER_TIMEOUT_MS = 5000;
const SERVER_ATTEMPTS = 5;
const TESTABLE_IMAGES = ['jpg', 'jpeg', 'png', 'gif', 'webp'];

const normalize = (address?: string) => (address || '').trim().replace(/\/+$/, '');
const encodePath = (path: string) => path.split('/').map(encodeURIComponent).join('/');

export const cdnAddressChanged = (saved?: string, next?: string) =>
  normalize(saved) !== normalize(next);

/** The address a new upload gets; keep in step with voncms_build_cdn_media_url() in PHP. */
const cdnImageAddress = (cdn: string, path: string) =>
  `${cdn}${/\/uploads$/i.test(cdn) ? '' : '/uploads'}/${encodePath(path)}`;

/** Loads the image the way a visitor's browser does, so it needs no CORS setup on the CDN. */
const opensAsImage = (address: string, timeout: number) =>
  new Promise<boolean>((resolve) => {
    const image = new Image();
    const timer = window.setTimeout(() => finish(false), timeout);
    const finish = (opened: boolean) => {
      window.clearTimeout(timer);
      resolve(opened);
    };
    image.onload = () => finish(image.naturalWidth > 0);
    image.onerror = () => finish(false);
    image.src = address;
  });

/** False when the server only redirects to the copy in R2. */
const serverHasCopy = async (address: string) =>
  (await fetch(address, { method: 'HEAD', redirect: 'manual' })).ok;

/** A recent library image that this server really serves, or null when there is none. */
async function findServerImage(): Promise<string | null> {
  try {
    const response = await vonFetch(`${API.listMedia}?page=1&limit=32`);
    const data = await response.json();
    const images = ((data.files || []) as LibraryFile[]).filter(
      (file) =>
        file.path &&
        file.type === 'image' &&
        TESTABLE_IMAGES.includes((file.extension || '').toLowerCase())
    );
    let attempts = 0;
    for (const image of images) {
      if (attempts === SERVER_ATTEMPTS) break;
      const path = (image.path as string).replace(/^\/+/, '');
      const address = `${BASE_PATH}uploads/${encodePath(path)}`;
      if (image.storage === 'r2' && !(await serverHasCopy(address))) continue;
      attempts += 1;
      if (await opensAsImage(address, SERVER_TIMEOUT_MS)) return path;
    }
  } catch {
    // Without the library the address cannot be tested; the caller asks the owner.
  }
  return null;
}

/**
 * Explains and tests a CDN change before it is saved.
 * Returns null to go on, '' when the owner cancelled, or the problem to show.
 */
export async function checkCdnChange(saved?: string, next?: string): Promise<string | null> {
  const previous = normalize(saved);
  const cdn = normalize(next);
  if (
    previous &&
    !window.confirm(
      `New images will no longer use ${previous}. Images added with that address still load from it, so keep that CDN active. Save this change?`
    )
  ) {
    return '';
  }
  if (!cdn) return null;
  const path = await findServerImage();
  if (!path) {
    return window.confirm(
      'VonCMS found no image on this server to test the CDN address with. If the address is wrong, new images will not show. Save it anyway?'
    )
      ? null
      : '';
  }
  if (await opensAsImage(cdnImageAddress(cdn, path), CDN_TIMEOUT_MS)) return null;
  return 'An image from this site did not load through the CDN address. Nothing was saved. Check that the address is correct, that the CDN points at this site, and that it uses HTTPS if this site does.';
}
