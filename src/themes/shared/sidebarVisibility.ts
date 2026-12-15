import type { SiteSettings } from '../../types';

interface SidebarContentOptions {
  includeNewsletter?: boolean;
}

type SidebarSettings = Pick<SiteSettings, 'sidebarLayout' | 'publicCategories' | 'adminProfile'>;

const renderableSidebarWidgetTypes = new Set(['trending', 'custom']);

export const hasVisibleSidebarWidgets = (settings: SidebarSettings): boolean => {
  const profile = settings.adminProfile;
  return (settings.sidebarLayout || []).some(
    (widget) =>
      widget.isVisible !== false &&
      (renderableSidebarWidgetTypes.has(widget.type as string) ||
        (widget.type === 'profile' && Boolean(profile?.name || profile?.bio || profile?.avatar)) ||
        (widget.type === 'categories' &&
          (settings.publicCategories || []).some(
            (category) => typeof category === 'string' && category.trim() !== ''
          )))
  );
};

export const hasSidebarNewsletter = (settings: Pick<SiteSettings, 'newsletter'>): boolean =>
  Boolean(
    settings.newsletter?.enabled &&
    (settings.newsletter.position === 'sidebar' || settings.newsletter.position === 'both')
  );

export const hasActiveSidebarContent = (
  settings: SidebarSettings & Pick<SiteSettings, 'newsletter'>,
  { includeNewsletter = true }: SidebarContentOptions = {}
): boolean =>
  hasVisibleSidebarWidgets(settings) || (includeNewsletter && hasSidebarNewsletter(settings));
