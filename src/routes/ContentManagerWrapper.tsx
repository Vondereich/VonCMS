import React, { lazy } from 'react';
import { useNavigate } from 'react-router';
import toast from 'react-hot-toast';
import type { Page, Post, User } from '../types';
import { API } from '../config/site.config';
import { vonFetch } from '../utils/api';
import type { ContentActions } from './types';

const ContentManager = lazy(() => import('../plugins/von-core/features/content/ContentManager'));

interface ContentManagerWrapperProps {
  type: 'post' | 'page';
  refreshKey: number;
  posts?: Post[];
  pages?: Page[];
  setPosts?: ContentActions['setPosts'];
  setPages?: ContentActions['setPages'];
  settings: import('../types').SiteSettings;
  handleEdit: ContentActions['handleEdit'];
  navigation?: import('../types').NavItem[];
  onToggleNav?: (id: string, title: string) => void;
  user: User | null;
  invalidateContentLoadCoverage: ContentActions['invalidateContentLoadCoverage'];
}
const ContentManagerWrapper: React.FC<ContentManagerWrapperProps> = ({
  type,
  refreshKey,
  posts,
  pages,
  setPosts,
  setPages,
  settings,
  handleEdit,
  navigation,
  onToggleNav,
  user,
  invalidateContentLoadCoverage,
}) => {
  const navigate = useNavigate();

  return (
    <ContentManager
      key={type}
      type={type}
      posts={posts}
      pages={pages}
      settings={settings}
      navigation={navigation}
      onToggleNav={onToggleNav}
      refreshKey={refreshKey}
      userRole={user?.role}
      onEdit={(id, isPage) => handleEdit(id, isPage, navigate, user)}
      onDelete={async (id, isPage) => {
        try {
          const endpoint = isPage ? API.deletePage : API.deletePost;
          const res = await vonFetch(endpoint, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ id }),
          });
          const data = await res.json();

          if (res.ok && data.success === true) {
            invalidateContentLoadCoverage(isPage ? 'page' : 'post');
            if (isPage) {
              setPages!((prev) => prev.filter((p) => p.id !== id));
            } else {
              setPosts!((prev) => prev.filter((p) => p.id !== id));
              window.dispatchEvent(new Event('voncms:public-categories-invalidated'));
              window.dispatchEvent(new Event('voncms:pending-review-invalidated'));
            }
            return true;
          } else {
            toast.error('Failed to delete: ' + (data.message || data.error));
            return false;
          }
        } catch (e) {
          console.error('Delete error:', e);
          toast.error('Failed to delete. Check console for details.');
          return false;
        }
      }}
    />
  );
};

export default ContentManagerWrapper;
