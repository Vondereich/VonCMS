import React, { useEffect, useLayoutEffect, useMemo, useRef, useState, lazy } from 'react';
import { Navigate, useLocation, useNavigate, useSearchParams } from 'react-router';
import type { Page, Post, User } from '../types';
import { API } from '../config/site.config';
import { createEmptyEditorItem } from '../hooks';
import { vonFetch } from '../utils/api';
import type { ContentActions, UpdateSettings } from './types';

const PostEditor = lazy(() => import('../components/PostEditor'));

interface PostEditorWrapperProps {
  editingItem: Post | Page | null;
  isPage: boolean;
  navigation: import('../types').NavItem[];
  posts?: Post[];
  pages?: Page[];
  handleSaveContent: ContentActions['handleSaveContent'];
  settings: import('../types').SiteSettings;
  handleUpdateSettings: UpdateSettings;
  user: User | null;
}
const PostEditorWrapper: React.FC<PostEditorWrapperProps> = ({
  editingItem,
  isPage,
  navigation,
  posts = [],
  pages = [],
  handleSaveContent,
  settings,
  handleUpdateSettings,
  user,
}) => {
  const navigate = useNavigate();
  const [searchParams] = useSearchParams();

  // Read from URL query param - this persists across hard refresh
  const editorType = searchParams.get('type');
  const editorItemId = searchParams.get('id') || '';
  const editorLocation = useLocation();
  // The sidebar counter can restart after reload; the committed route key cannot collide with it.
  const createDraftKey =
    !editorItemId && editorLocation.state?.createDraftKey != null ? editorLocation.key : null;
  const hasEditorType = editorType === 'post' || editorType === 'page';
  const effectiveIsPage = hasEditorType ? editorType === 'page' : isPage;
  const [recoveredEditorItem, setRecoveredEditorItem] = useState<Post | Page | null>(null);
  const [recoveredEditorItemIsComplete, setRecoveredEditorItemIsComplete] = useState(false);
  const [isRecoveringEditorItem, setIsRecoveringEditorItem] = useState(false);
  const [hasTriedEditorRecovery, setHasTriedEditorRecovery] = useState(false);
  const recoveredEditorIdentityRef = useRef('');
  const draftUsername = user?.username;
  const draftAvatar = user?.avatar;
  const newEditorSeed = useMemo(
    () => ({
      key: createDraftKey,
      item:
        hasEditorType && !editorItemId
          ? createEmptyEditorItem(
              effectiveIsPage,
              draftUsername === undefined ? null : { username: draftUsername, avatar: draftAvatar }
            )
          : null,
    }),
    [editorItemId, effectiveIsPage, hasEditorType, createDraftKey, draftAvatar, draftUsername]
  );
  const newEditorItem = newEditorSeed.item;
  // URL identity owns the editor; a Create link must never reuse the previous article.
  const routedEditingItem =
    !hasEditorType ||
    (editorItemId && effectiveIsPage === isPage && String(editingItem?.id || '') === editorItemId)
      ? editingItem
      : null;
  const recoveryIdentity = `${effectiveIsPage ? 'page' : 'post'}:${editorItemId}`;
  const matchingRecoveredItem =
    recoveredEditorIdentityRef.current === recoveryIdentity ? recoveredEditorItem : null;
  const effectiveEditingItem = routedEditingItem || newEditorItem || matchingRecoveredItem;
  // A completed save may update its own record, but cannot control a later editor entry.
  const editorEntry = useMemo(
    () => ({
      active: false,
      type: editorType,
      id: editorItemId,
      draftKey: newEditorSeed.key,
      routeKey: editorLocation.key,
    }),
    [editorType, editorItemId, newEditorSeed.key, editorLocation.key]
  );
  useLayoutEffect(() => {
    editorEntry.active = true;
    return () => {
      editorEntry.active = false;
    };
  }, [editorEntry]);
  const editorDirtyRef = useRef(false);
  const trackEditorDirty = React.useCallback(
    (dirty: boolean) => {
      if (editorEntry.active) editorDirtyRef.current = dirty;
    },
    [editorEntry]
  );
  const navigateAfterSave = (destination: string) => {
    if (editorEntry.active) navigate(destination);
  };
  const confirmEditorLeave = () =>
    !editorDirtyRef.current || window.confirm('Discard the unsaved changes in this editor?');

  useEffect(() => {
    editorDirtyRef.current = false;
    const guardLinkNavigation = (event: MouseEvent) => {
      if (
        !editorDirtyRef.current ||
        event.defaultPrevented ||
        event.button !== 0 ||
        event.metaKey ||
        event.ctrlKey ||
        event.shiftKey ||
        event.altKey
      )
        return;
      const link = event.target instanceof Element ? event.target.closest('a[href]') : null;
      if (!(link instanceof HTMLAnchorElement) || link.hasAttribute('download')) return;
      if (link.target && link.target.toLowerCase() !== '_self') return;
      const destination = new URL(link.href);
      const sameDocument =
        destination.origin === window.location.origin &&
        destination.pathname === window.location.pathname &&
        destination.search === window.location.search;
      // Create is a fresh draft even at the same URL: it MUST reach confirmation.
      const requestsFreshDraft = link.dataset['adminCreate'] === 'true';
      if (sameDocument) {
        if (!requestsFreshDraft) return;
      }
      if (!window.confirm('Discard the unsaved changes in this editor?')) {
        // Cancel before the router/Create onClick can change the draft-entry state.
        event.preventDefault();
        event.stopPropagation();
      }
    };
    const guardUnload = (event: BeforeUnloadEvent) => {
      if (!editorDirtyRef.current) return;
      event.preventDefault();
      event.returnValue = '';
    };
    document.addEventListener('click', guardLinkNavigation, true);
    window.addEventListener('beforeunload', guardUnload);
    return () => {
      document.removeEventListener('click', guardLinkNavigation, true);
      window.removeEventListener('beforeunload', guardUnload);
    };
  }, [editorType, editorItemId, createDraftKey]);
  const normalizedUserRole = String(user?.role || '').toLowerCase();
  const canManagePages = ['admin', 'root', 'moderator'].includes(normalizedUserRole);

  useEffect(() => {
    window.scrollTo({ top: 0, left: 0 });
  }, [editorType, editorItemId]);

  useEffect(() => {
    let cancelled = false;

    if (routedEditingItem) {
      recoveredEditorIdentityRef.current = '';
      setRecoveredEditorItem(null);
      setRecoveredEditorItemIsComplete(false);
      setIsRecoveringEditorItem(false);
      setHasTriedEditorRecovery(false);
      return;
    }

    if (!editorItemId) {
      recoveredEditorIdentityRef.current = '';
      setRecoveredEditorItem(null);
      setRecoveredEditorItemIsComplete(false);
      setIsRecoveringEditorItem(false);
      setHasTriedEditorRecovery(false);
      return;
    }

    // Collection refreshes after save must not reseed the active editor's draft.
    if (recoveredEditorIdentityRef.current === recoveryIdentity) return;

    const localEditorSource = effectiveIsPage ? pages : posts;
    const localMatch = localEditorSource.find(
      (item: Post | Page) => String(item.id) === editorItemId
    );
    if (localMatch) {
      recoveredEditorIdentityRef.current = recoveryIdentity;
      setRecoveredEditorItem(localMatch as Post | Page);
      setRecoveredEditorItemIsComplete(false);
      setIsRecoveringEditorItem(false);
      setHasTriedEditorRecovery(true);
      return;
    }

    const recoverEditorItem = async () => {
      recoveredEditorIdentityRef.current = '';
      setRecoveredEditorItem(null);
      setRecoveredEditorItemIsComplete(false);
      setIsRecoveringEditorItem(true);
      setHasTriedEditorRecovery(false);

      try {
        if (effectiveIsPage) {
          const res = await vonFetch(`${API.getPages}?id=${encodeURIComponent(editorItemId)}`);
          const data = await res.json();
          const page = data?.pages?.[0];

          if (!cancelled && data?.success && page) {
            recoveredEditorIdentityRef.current = recoveryIdentity;
            setRecoveredEditorItemIsComplete(true);
            setRecoveredEditorItem({
              id: String(page.id || ''),
              title: page.title || '',
              content: page.content || '',
              status: page.status || 'draft',
              updatedAt: page.updatedAt || page.updated_at || '',
              updated_at: page.updated_at,
              contentRevision: page.contentRevision,
              slug: page.slug || '',
              excerpt: page.excerpt || '',
              category: 'Page',
              author: page.author || '',
              author_id: page.author_id || null,
              createdAt: page.createdAt || page.created_at || '',
              created_at: page.created_at,
              publishedAt: page.publishedAt || page.published_at || '',
              published_at: page.published_at,
              metaDescription: page.metaDescription || page.meta_description || '',
              keywords: page.keywords || '',
            } as Page);
          }
          return;
        }

        const res = await vonFetch(`${API.getPost}?id=${encodeURIComponent(editorItemId)}`, {
          headers: { 'Content-Type': 'application/json' },
        });
        const data = await res.json();
        const post = data?.post;

        if (!cancelled && data?.success && post) {
          recoveredEditorIdentityRef.current = recoveryIdentity;
          setRecoveredEditorItemIsComplete(true);
          setRecoveredEditorItem({
            id: String(post.id || ''),
            title: post.title || '',
            excerpt: post.excerpt || '',
            content: post.content || '',
            image: post.image || '',
            imageSrcSet: post.imageSrcSet || post.image_srcset || '',
            status: post.status || 'draft',
            category: post.category || 'Uncategorized',
            updatedAt: post.updatedAt || post.updated_at || '',
            updated_at: post.updated_at,
            contentRevision: post.contentRevision,
            author: post.author || '',
            author_data: post.author_data,
            author_id: post.author_id || null,
            readTime: post.readTime || post.read_time || '',
            metaDescription: post.metaDescription || post.meta_description || '',
            keywords: post.keywords || '',
            slug: post.slug || '',
            scheduledAt: post.scheduledAt || post.scheduled_at || '',
            scheduled_at: post.scheduled_at,
            publishedAt: post.publishedAt || post.published_at || '',
            published_at: post.published_at,
            createdAt: post.createdAt || post.created_at || '',
            created_at: post.created_at,
          } as Post);
        }
      } catch (error) {
        console.error('Failed to recover editor item:', error);
      } finally {
        if (!cancelled) {
          setIsRecoveringEditorItem(false);
          setHasTriedEditorRecovery(true);
        }
      }
    };

    void recoverEditorItem();

    return () => {
      cancelled = true;
    };
  }, [routedEditingItem, editorItemId, effectiveIsPage, recoveryIdentity, pages, posts]);

  useEffect(() => {
    if (
      !effectiveEditingItem &&
      !isRecoveringEditorItem &&
      (!editorItemId || hasTriedEditorRecovery)
    ) {
      navigate(effectiveIsPage ? '/admin/pages' : '/admin/posts', { replace: true });
    }
  }, [
    effectiveEditingItem,
    editorItemId,
    effectiveIsPage,
    hasTriedEditorRecovery,
    isRecoveringEditorItem,
    navigate,
  ]);

  if (effectiveIsPage && !canManagePages) {
    return <Navigate to="/admin/posts" replace />;
  }

  if (!effectiveEditingItem || isRecoveringEditorItem) {
    return null;
  }

  return (
    <PostEditor
      key={`${effectiveIsPage ? 'page' : 'post'}:${editorItemId || 'new'}${createDraftKey === null ? '' : `:${createDraftKey}`}`}
      initialItem={effectiveEditingItem}
      initialItemIsComplete={Boolean(
        recoveredEditorItem &&
        recoveredEditorItemIsComplete &&
        effectiveEditingItem === recoveredEditorItem
      )}
      isPage={effectiveIsPage}
      navigation={navigation}
      posts={posts}
      settings={settings}
      userRole={user?.role}
      onDirtyChange={trackEditorDirty}
      onSave={(item, addToMenu, isAutoSave, saveOptions) =>
        handleSaveContent(
          item,
          addToMenu,
          navigateAfterSave,
          settings,
          handleUpdateSettings,
          isAutoSave,
          effectiveIsPage,
          { ...saveOptions, previousTitle: effectiveEditingItem.title }
        )
      }
      onBack={() => {
        if (confirmEditorLeave()) navigate(effectiveIsPage ? '/admin/pages' : '/admin/posts');
      }}
    />
  );
};

export default PostEditorWrapper;
