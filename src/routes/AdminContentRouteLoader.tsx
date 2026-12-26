import React, { useEffect, useLayoutEffect, useRef } from 'react';
import { useLocation } from 'react-router';
import type { User } from '../types';

interface AdminContentRouteLoaderProps {
  user: User | null;
  loadPosts: (limit?: number) => Promise<boolean>;
  loadPages: (limit?: number) => Promise<boolean>;
  resetContentLoadCoverage: () => void;
}

const AdminContentRouteLoader: React.FC<AdminContentRouteLoaderProps> = ({
  user,
  loadPosts,
  loadPages,
  resetContentLoadCoverage,
}) => {
  const location = useLocation();
  const userKey = user ? `${String(user.id)}:${String(user.role || '').toLowerCase()}` : '';
  const previousUserKeyRef = useRef(userKey);

  useLayoutEffect(() => {
    if (previousUserKeyRef.current === userKey) return;
    previousUserKeyRef.current = userKey;
    resetContentLoadCoverage();
  }, [resetContentLoadCoverage, userKey]);

  useEffect(() => {
    if (!userKey) return;

    const routePath = (location.pathname.replace(/\/+$/, '') || '/').toLowerCase();
    const normalizedRole = String(user?.role || '').toLowerCase();
    const canAccessAdmin = ['admin', 'root', 'moderator', 'writer'].includes(normalizedRole);
    const canManageEditorialContent = ['admin', 'root', 'moderator'].includes(normalizedRole);
    if (!canAccessAdmin) return;

    let retryTimeout: number | null = null;
    let cancelled = false;

    const loadWithOneRetry = async (
      loader: (limit?: number) => Promise<boolean>,
      limit: number
    ) => {
      const loaded = await loader(limit);
      if (!loaded && !cancelled) {
        retryTimeout = window.setTimeout(() => {
          if (!cancelled) void loader(limit);
        }, 2000);
      }
    };

    if (routePath === '/admin' || routePath === '/admin/dashboard') {
      void loadWithOneRetry(loadPosts, 5);
    } else if (routePath === '/admin/posts') {
      void loadWithOneRetry(loadPosts, 200);
    } else if (routePath === '/admin/pages' && canManageEditorialContent) {
      void loadWithOneRetry(loadPages, 200);
    }

    return () => {
      cancelled = true;
      if (retryTimeout !== null) window.clearTimeout(retryTimeout);
    };
  }, [loadPages, loadPosts, location.pathname, user?.role, userKey]);

  return null;
};

export default AdminContentRouteLoader;
