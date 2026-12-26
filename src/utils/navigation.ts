import type { Page } from '../types';
import { getSameSiteCategoryNavigation, isPublicHomeTarget, normalizeSiteUrl } from './siteUtils';

export const TABLET_NAV_VISIBLE_LIMIT = 3;
export const DESKTOP_NAV_VISIBLE_LIMIT = 4;

export const shouldUseTabletBurgerMenu = (navigation?: readonly unknown[] | null): boolean =>
  (navigation?.length || 0) > TABLET_NAV_VISIBLE_LIMIT;

export const getVisibleNavigationItems = <T>(navigation?: readonly T[] | null): T[] =>
  (navigation || []).slice(0, DESKTOP_NAV_VISIBLE_LIMIT);

export const getOverflowNavigationItems = <T>(navigation?: readonly T[] | null): T[] =>
  (navigation || []).slice(DESKTOP_NAV_VISIBLE_LIMIT);

/** Which menu items a theme header shows, and the classes that switch it to the compact menu. */
export const getNavigationLayout = <T>(navigation?: readonly T[] | null) => {
  const useTabletBurgerMenu = shouldUseTabletBurgerMenu(navigation);
  return {
    navigationItems: navigation || [],
    visibleNavigationItems: getVisibleNavigationItems(navigation),
    overflowNavigationItems: getOverflowNavigationItems(navigation),
    useTabletBurgerMenu,
    desktopNavigationVisibility: useTabletBurgerMenu ? 'hidden lg:flex' : 'hidden md:flex',
    compactNavigationClassName: useTabletBurgerMenu ? 'lg:hidden' : 'md:hidden',
  };
};

interface NavigationActions {
  pages?: Page[];
  onHome: () => void;
  onPageClick?: (idOrSlug: string) => void;
  onPostClick?: (id: string) => void;
  onCategoryClick?: (category: string) => void;
}

/** Open a saved menu target inside the site when possible, otherwise as a normal address. */
export const openNavigationTarget = (
  url: string,
  { pages = [], onHome, onPageClick, onPostClick, onCategoryClick }: NavigationActions
): void => {
  if (isPublicHomeTarget(url)) return onHome();
  if (url.startsWith('page:') && onPageClick) {
    const pageId = url.split(':')[1];
    return onPageClick(pages.find((page) => page.id === pageId)?.slug || pageId);
  }
  if (url.startsWith('post:') && onPostClick) return onPostClick(url.split(':')[1]);
  const category = getSameSiteCategoryNavigation(url);
  if (category !== null && onCategoryClick) return onCategoryClick(category);
  window.location.href = normalizeSiteUrl(url);
};
