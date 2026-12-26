import React from 'react';
import type { User } from '../../../types';
import { handleCrawlableLinkClick } from '../../../utils/linkEvents';
import { getPublicProfileHref } from '../../../utils/siteUtils';

type ItemProps = Omit<React.HTMLAttributes<HTMLElement>, 'onClick' | 'children'>;

interface AccountMenuItemsProps {
  user: User;
  onViewProfile: (username: string) => void;
  onNavigateAdmin: () => void;
  onLogout: () => void;
  onClose: () => void;
  /** Colors and hover behavior come from the theme. */
  profileProps?: ItemProps;
  dashboardProps?: ItemProps;
  dividerProps?: ItemProps;
  logoutProps?: ItemProps;
}

const itemProps = ({ className = '', ...props }: ItemProps = {}) => ({
  ...props,
  className: `w-full px-4 py-2.5 text-left text-sm font-medium transition-colors flex items-center gap-3 ${className}`,
});

const MenuIcon: React.FC<{ d: string }> = ({ d }) => (
  <svg className="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
    <path strokeLinecap="round" strokeLinejoin="round" strokeWidth={2} d={d} />
  </svg>
);

/** View Profile, Dashboard (staff only) and Logout for a theme's signed-in menu. */
const AccountMenuItems: React.FC<AccountMenuItemsProps> = ({
  user,
  onViewProfile,
  onNavigateAdmin,
  onLogout,
  onClose,
  profileProps,
  dashboardProps,
  dividerProps: { className: dividerClassName = '', ...dividerProps } = {},
  logoutProps,
}) => {
  const run = (action: () => void) => () => {
    action();
    onClose();
  };

  return (
    <div className="py-2">
      <a
        href={getPublicProfileHref(user.username)}
        onClick={(event) =>
          handleCrawlableLinkClick(
            event,
            run(() => onViewProfile(user.username))
          )
        }
        {...itemProps(profileProps)}
      >
        <MenuIcon d="M16 7a4 4 0 11-8 0 4 4 0 018 0zM12 14a7 7 0 00-7 7h14a7 7 0 00-7-7z" />
        View Profile
      </a>
      {['Admin', 'Moderator', 'Writer'].includes(user.role) && (
        <button onClick={run(onNavigateAdmin)} {...itemProps(dashboardProps)}>
          <MenuIcon d="M9 19v-6a2 2 0 00-2-2H5a2 2 0 00-2 2v6a2 2 0 002 2h2a2 2 0 002-2zm0 0V9a2 2 0 012-2h2a2 2 0 012 2v10m-6 0a2 2 0 002 2h2a2 2 0 002-2m0 0V5a2 2 0 012-2h2a2 2 0 012 2v14a2 2 0 01-2 2h-2a2 2 0 01-2-2z" />
          Dashboard
        </button>
      )}
      <div className={`my-2 border-t ${dividerClassName}`} {...dividerProps}></div>
      <button onClick={run(onLogout)} {...itemProps(logoutProps)}>
        <MenuIcon d="M17 16l4-4m0 0l-4-4m4 4H7m6 4v1a3 3 0 01-3 3H6a3 3 0 01-3-3V7a3 3 0 013-3h4a3 3 0 013 3v1" />
        Logout
      </button>
    </div>
  );
};

export default AccountMenuItems;
