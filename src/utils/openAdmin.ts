import { BASE_PATH } from '../config/site.config';

/** A page running AdSense keeps its script until a fresh document loads, so admin starts one. */
export const openAdminFromSite = (navigate: (path: string) => void, path: string): void => {
  if (document.querySelector('script[src*="/pagead/js/adsbygoogle.js"]')) {
    window.location.assign(BASE_PATH + path.replace(/^\//, ''));
  } else {
    navigate(path);
  }
};
