import React, { useState, useEffect, useEffectEvent } from 'react';
import notify from '../utils/toast';
import {
  Post,
  Page,
  MediaItem,
  ContentAuditLog,
  type PostSaveOptions,
  type PostStatus,
  type PostWorkflowAction,
  type UserRole,
  type SiteSettings,
} from '../types';
import Editor from './Editor';
import { API } from '../config/site.config';
import { useDebouncedSearchQuery } from '../hooks/useDebouncedSearchQuery';
import { vonFetch, getErrorMessage } from '../utils/api';
import { getAuthHeader } from '../config/auth.config';
import { getCategoryFolderConflict } from '../utils/siteUtils';
import {
  Activity,
  AlertTriangle,
  ArrowLeft,
  CheckCircle,
  FileText,
  Globe,
  Images,
  Sparkles,
  Upload,
  X,
} from 'lucide-react';
import { trimTrailingHtml } from '../utils/colorSanitizer';
import { htmlToPlainText, sanitizeEditorHtml } from '../utils/security';
import { analyzeSEO, SEOAnalysisResult } from '../utils/seoAnalyzer';
import { SafeImage } from './SafeImage';
import AiWritingPanel from './editor/AiWritingPanel';
import FeaturedMediaLibraryModal from './editor/FeaturedMediaLibraryModal';
import { PostEditorAuditHistoryModal, PostEditorAuditSummary } from './editor/PostEditorAudit';
import PostEditorSeoPanel from './editor/PostEditorSeoPanel';
import { getPostEditorAutofillText, getPostEditorCleanText } from './editor/postEditorTextHelpers';
import { slugify } from '../utils/slugify';
import { useAiWriting } from '../hooks/useAiWriting';
import { getPostStatusLabel, isPostReviewer, isPostWriter } from '../utils/contentCapabilities';
import {
  AUTOSAVE_INTERVAL_MS,
  SAVE_CONFLICT_MESSAGE,
  buildAutoSaveCandidate,
  hasUnsavedEditorContentChanges,
  hasUnsavedEditorChanges,
  buildSaveStatusLabel,
  buildSavedSnapshot,
  mergeSavedEditorChanges,
  formatScheduledTarget,
  isFutureSchedule,
  minimumScheduleInput,
  PAST_SCHEDULE_MESSAGE,
  getSaveStatusClassName,
  normalizeScheduledAtForSave,
  normalizeScheduledInputValue,
  type SaveStatus,
} from './editor/postEditorSaveHelpers';

interface PostEditorProps {
  initialItem: Post | Page | null;
  initialItemIsComplete?: boolean;
  isPage: boolean;
  navigation: { url: string }[];
  posts?: Post[];
  userRole?: UserRole;
  onSave: (
    item: Post | Page,
    addToMenu: boolean,
    isAutoSave?: boolean,
    saveOptions?: PostSaveOptions
  ) => Promise<import('../types').ContentSaveResult | null | undefined>;
  onBack: () => void;
  onDirtyChange?: (isDirty: boolean) => void;
  settings?: SiteSettings;
}

const TITLE_MAX_LENGTH = 255;
const EXCERPT_RECOMMENDED_MAX_LENGTH = 200;
const EXCERPT_MAX_LENGTH = 220;
type MobileEditorPanel = 'write' | 'publish' | 'ai';

const PostEditor: React.FC<PostEditorProps> = ({
  initialItem,
  initialItemIsComplete = false,
  isPage,
  navigation = [],
  posts = [],
  userRole,
  onSave,
  onBack,
  onDirtyChange,
  settings,
}) => {
  const [item, setItem] = useState<Post | Page | null>(initialItem);
  const normalizedRoleIsWriter = !isPage && isPostWriter(userRole);
  const normalizedRoleIsReviewer = !isPage && isPostReviewer(userRole);
  const [editorContentRevision, setEditorContentRevision] = useState(0);
  const [addToMenu, setAddToMenu] = useState(false);
  const [isSaving, setIsSaving] = useState(false);
  const [seoResult, setSeoResult] = useState<SEOAnalysisResult | null>(null);
  const [isSeoRestoring, setIsSeoRestoring] = useState(
    Boolean(initialItem?.id && !initialItemIsComplete)
  );
  const [isFeaturedLibraryOpen, setIsFeaturedLibraryOpen] = useState(false);
  const [featuredMediaFiles, setFeaturedMediaFiles] = useState<MediaItem[]>([]);
  const [isFeaturedLibraryLoading, setIsFeaturedLibraryLoading] = useState(false);
  const [featuredMediaPage, setFeaturedMediaPage] = useState(1);
  const [featuredMediaTotalPages, setFeaturedMediaTotalPages] = useState(1);
  const [featuredMediaSearchInput, setFeaturedMediaSearchInput] = useState('');
  const { query: featuredMediaSearchQuery, commit: commitFeaturedMediaSearch } =
    useDebouncedSearchQuery(featuredMediaSearchInput);
  const [auditLogs, setAuditLogs] = useState<ContentAuditLog[]>([]);
  const [isAuditLogsLoading, setIsAuditLogsLoading] = useState(false);
  const [isAuditHistoryOpen, setIsAuditHistoryOpen] = useState(false);
  const [mobilePanel, setMobilePanel] = useState<MobileEditorPanel>('write');
  const [scheduleClock, setScheduleClock] = useState(() => new Date());
  const featuredImageInputRef = React.useRef<HTMLInputElement>(null);
  const featuredMediaRequestIdRef = React.useRef(0);
  const initialAddToMenuRef = React.useRef(false);
  const addToMenuRef = React.useRef(addToMenu);
  useEffect(() => {
    addToMenuRef.current = addToMenu;
  }, [addToMenu]);
  const titleLength = item?.title?.length || 0;
  const excerptLength = item?.excerpt?.length || 0;
  const categoryFolderConflict =
    !isPage && item ? getCategoryFolderConflict((item as Post).category, item.slug) : null;
  const categoryDescription = categoryFolderConflict
    ? 'post-category-help post-category-path-warning'
    : 'post-category-help';

  const availableCategories: string[] = [];
  for (const rawCategory of [
    'Uncategorized',
    ...((settings?.categories as string[] | undefined) || []),
    ...posts.map((post) => post.category || ''),
    ...(!isPage && item && 'category' in item ? [(item as Post).category || ''] : []),
  ]) {
    const category = rawCategory.trim().replace(/\s+/g, ' ');
    if (
      category &&
      !availableCategories.some((known) => known.toLowerCase() === category.toLowerCase())
    ) {
      availableCategories.push(category);
    }
  }
  const selectedCategoryLabel = availableCategories.find(
    (known) =>
      known.toLowerCase() ===
      String(item?.category || '')
        .trim()
        .replace(/\s+/g, ' ')
        .toLowerCase()
  );

  const hasSeoItem = Boolean(item);
  const seoTitle = item?.title || '';
  const seoDescription = item?.metaDescription || item?.excerpt || '';
  const seoContent = item?.content || '';
  const seoKeywords = item?.keywords || '';
  // Only fields consumed by analysis should trigger it, not unrelated item metadata.
  useEffect(() => {
    if (!hasSeoItem || isSeoRestoring) {
      setSeoResult(null);
      return;
    }

    const result = analyzeSEO(seoTitle, seoDescription, seoContent, seoKeywords);
    setSeoResult(result);
  }, [isSeoRestoring, hasSeoItem, seoTitle, seoDescription, seoContent, seoKeywords]);

  // Keep editor content ownership tied to the item only; navigation changes must not reset full SEO data.
  useEffect(() => {
    let cancelled = false;

    setItem(initialItem);
    setEditorContentRevision((revision) => revision + 1);

    const needsFullContentRestore = Boolean(initialItem?.id && !initialItemIsComplete);
    const restoreItemId = initialItem?.id;
    setIsSeoRestoring(needsFullContentRestore);

    if (!needsFullContentRestore || !restoreItemId) {
      return () => {
        cancelled = true;
      };
    }

    const fetchFullContent = async () => {
      try {
        const res = await vonFetch(`${isPage ? API.getPages : API.getPost}?id=${restoreItemId}`, {
          headers: {
            'Content-Type': 'application/json',
            ...(getAuthHeader() ? { Authorization: getAuthHeader() } : {}),
          },
        });

        if (!res.ok) throw new Error(`HTTP ${res.status}`);

        const data = await res.json();
        const fullItem = isPage ? data.pages?.[0] : data.post;

        if (cancelled) return;

        if (!data.success || !fullItem?.contentRevision) {
          throw new Error(data.error || data.message || 'Complete editor data is unavailable.');
        }

        if (data.success && fullItem) {
          setItem((prev) => {
            if (!prev || String(prev.id || '') !== String(restoreItemId)) return prev;
            const restoredSnapshot = {
              ...prev,
              content: fullItem.content || '',
              // Restore other fields missing from list view.
              metaDescription: fullItem.meta_description || fullItem.metaDescription || '',
              keywords: fullItem.keywords || '',
              excerpt: fullItem.excerpt || '',
              title: fullItem.title || '',
              slug: fullItem.slug || '',
              status: fullItem.status || 'draft',
              ...(!isPage
                ? { image: fullItem.image || '', category: fullItem.category || 'Uncategorized' }
                : {}),
              scheduledAt: fullItem.scheduled_at || fullItem.scheduledAt || '',
              publishedAt: fullItem.published_at || fullItem.publishedAt || '',
              published_at: fullItem.published_at || fullItem.publishedAt || '',
              updatedAt: fullItem.updated_at || fullItem.updatedAt || '',
              updated_at: fullItem.updated_at || fullItem.updatedAt || '',
              contentRevision: fullItem.contentRevision,
            };
            initialItemRef.current = restoredSnapshot;
            itemRef.current = restoredSnapshot;
            return restoredSnapshot;
          });
          contentRef.current = fullItem.content || '';
          setEditorContentRevision((revision) => revision + 1);
        }
      } catch (err) {
        if (!cancelled) {
          console.error('Failed to fetch full content:', err);
          notify.error('Could not load the complete content. Please reopen the editor.');
        }
      } finally {
        if (!cancelled) {
          setIsSeoRestoring(false);
        }
      }
    };

    void fetchFullContent();

    return () => {
      cancelled = true;
    };
  }, [initialItem, initialItemIsComplete, isPage]);

  useEffect(() => {
    if (!initialItem?.id) {
      setAddToMenu(false);
      return;
    }

    const typePrefix = isPage ? 'page:' : 'post:';
    const url = `${typePrefix}${initialItem.id}`;
    const isInNavigation = navigation.some((n) => n.url === url);
    initialAddToMenuRef.current = isInNavigation;
    setAddToMenu(isInNavigation);
  }, [initialItem?.id, isPage, navigation]);

  const [lastSaved, setLastSaved] = useState<Date | null>(null);
  const [saveStatus, setSaveStatus] = useState<SaveStatus>('idle');
  const [saveError, setSaveError] = useState('');
  const [autoSaveCountdown, setAutoSaveCountdown] = useState(
    Math.ceil(AUTOSAVE_INTERVAL_MS / 1000)
  );
  const contentRef = React.useRef<string>('');
  const isSavingRef = React.useRef(false);
  const itemRef = React.useRef(item);
  const initialItemRef = React.useRef(initialItem);
  const nextAutoSaveAtRef = React.useRef(Date.now() + AUTOSAVE_INTERVAL_MS);
  const saveStatusResetRef = React.useRef<number | null>(null);

  useEffect(() => {
    setSaveError('');
    setSaveStatus('idle');
    if (saveStatusResetRef.current !== null) {
      window.clearTimeout(saveStatusResetRef.current);
      saveStatusResetRef.current = null;
    }
  }, [initialItem?.id, isPage]);

  // Keep refs in sync (no re-render)
  useEffect(() => {
    itemRef.current = item;
  }, [item]);
  useEffect(() => {
    initialItemRef.current = initialItem;
  }, [initialItem]);

  // Update ref when content changes
  useEffect(() => {
    contentRef.current = item?.content || '';
  }, [item?.content]);

  // Sync isSaving state to ref
  useEffect(() => {
    isSavingRef.current = isSaving;
  }, [isSaving]);

  const refreshAutoSaveCountdown = React.useCallback(() => {
    const remainingSeconds = Math.max(
      0,
      Math.ceil((nextAutoSaveAtRef.current - Date.now()) / 1000)
    );
    setAutoSaveCountdown(remainingSeconds);
    return remainingSeconds;
  }, []);

  const scheduleNextAutoSave = React.useCallback(() => {
    nextAutoSaveAtRef.current = Date.now() + AUTOSAVE_INTERVAL_MS;
    setAutoSaveCountdown(Math.ceil(AUTOSAVE_INTERVAL_MS / 1000));
  }, []);

  const getAutoSaveCandidate = React.useCallback(() => {
    const currentItem = itemRef.current;
    const currentInitial = initialItemRef.current;
    const currentContent = contentRef.current;
    return buildAutoSaveCandidate(currentItem, currentInitial, currentContent);
  }, []);

  useEffect(() => {
    onDirtyChange?.(
      hasUnsavedEditorChanges(
        item,
        initialItemRef.current,
        contentRef.current,
        addToMenu,
        initialAddToMenuRef.current
      )
    );
  }, [addToMenu, item, onDirtyChange]);

  // Read the latest save callback/settings without restarting the timer on each edit.
  const autoSaveLatest = useEffectEvent((currentItem: Post | Page) =>
    handleSave(undefined, true, currentItem)
  );

  // Autosave Timer - uses refs to avoid timer reset on every keystroke
  useEffect(() => {
    refreshAutoSaveCountdown();

    const timer = setInterval(() => {
      const secondsUntilSave = refreshAutoSaveCountdown();
      if (secondsUntilSave > 0) {
        return;
      }

      const { currentItem, isChanged, hasMeaningfulData, canAutoSave } = getAutoSaveCandidate();
      if (currentItem && isChanged && hasMeaningfulData && canAutoSave && !isSavingRef.current) {
        void autoSaveLatest(currentItem).finally(() => {
          scheduleNextAutoSave();
        });
        return;
      }

      scheduleNextAutoSave();
    }, 1000);

    const handleVisibilityChange = () => {
      if (document.visibilityState === 'visible') {
        refreshAutoSaveCountdown();
      }
    };

    document.addEventListener('visibilitychange', handleVisibilityChange);

    return () => {
      clearInterval(timer);
      document.removeEventListener('visibilitychange', handleVisibilityChange);
    };
  }, [getAutoSaveCandidate, refreshAutoSaveCountdown, scheduleNextAutoSave]); // Uses refs for item data

  const handleEditorChange = React.useCallback((html: string) => {
    contentRef.current = html;
    setItem((prev) => (prev ? { ...prev, content: html } : null));
  }, []);

  const handleEditorImmediateChange = React.useCallback(
    (html: string) => {
      contentRef.current = html;
      const liveItem = itemRef.current ? { ...itemRef.current, content: html } : null;
      itemRef.current = liveItem;
      onDirtyChange?.(
        hasUnsavedEditorChanges(
          liveItem,
          initialItemRef.current,
          html,
          addToMenu,
          initialAddToMenuRef.current
        )
      );
    },
    [addToMenu, onDirtyChange]
  );

  const handleTitleChange = React.useCallback((e: React.ChangeEvent<HTMLInputElement>) => {
    const { value } = e.target;
    setItem((prev) => (prev ? { ...prev, title: value } : null));
  }, []);

  const handleEditorImageClick = React.useCallback(
    (src: string) => {
      if (!isPage) {
        setItem((prev) => (prev ? { ...prev, image: src } : null));
        notify.success('Featured image updated!');
      }
    },
    [isPage]
  );

  const handleSave = async (
    statusOverride?: string,
    isAutoSave: boolean = false,
    itemOverride?: Post | Page | null,
    workflowActionOverride?: PostWorkflowAction
  ) => {
    const itemForSaveBase = itemOverride || itemRef.current || item;
    if (!itemForSaveBase || isSavingRef.current) return;

    const liveContent = contentRef.current;
    const itemForSave = { ...itemForSaveBase, content: liveContent };

    const status = statusOverride || itemForSave.status || 'draft';
    const workflowAction: PostWorkflowAction | undefined = isPage
      ? undefined
      : workflowActionOverride ||
        (status === 'published'
          ? 'publish'
          : status === 'scheduled'
            ? 'schedule'
            : status === 'archived'
              ? 'archive'
              : status === 'pending_review'
                ? normalizedRoleIsReviewer
                  ? 'save_review'
                  : 'submit_review'
                : 'save_draft');
    const expectedStatus = !isPage
      ? ((initialItemRef.current?.status || itemForSave.status || 'draft') as PostStatus)
      : undefined;

    if (itemForSave.id && !itemForSave.contentRevision) {
      if (!isAutoSave)
        notify.error('Please reopen the editor to load the current content version.');
      return;
    }

    // Validate: Require title and content for publish/schedule (not draft)
    if (status !== 'draft') {
      const plainText = htmlToPlainText(itemForSave.content);
      if (!itemForSave.title?.trim()) {
        if (!isAutoSave) notify.error('Please enter a title before publishing.');
        return;
      }
      if (!plainText) {
        if (!isAutoSave) notify.error('Please add some content before publishing.');
        return;
      }
    }

    if (status === 'scheduled' && !isPage) {
      const scheduledAt = (itemForSave as Post).scheduledAt?.trim();
      if (!scheduledAt) {
        if (!isAutoSave) notify.error('Please choose a date and time before scheduling.');
        return;
      }
      if (!isFutureSchedule(scheduledAt, settings?.timeZone)) {
        if (!isAutoSave) notify.error(PAST_SCHEDULE_MESSAGE);
        return;
      }
    }

    // Safety: Prevent rescheduling already published posts
    if (initialItem && initialItem.status === 'published' && status === 'scheduled') {
      if (!isAutoSave) notify.error('Cannot schedule an already published post.');
      return;
    }

    isSavingRef.current = true;
    if (!isAutoSave) setIsSaving(true);
    if (saveStatusResetRef.current !== null) {
      window.clearTimeout(saveStatusResetRef.current);
      saveStatusResetRef.current = null;
    }
    setSaveError('');
    setSaveStatus(isAutoSave ? 'auto-saving' : 'manual-saving');
    const manualSaveToastId = !isAutoSave
      ? notify.loading(status === 'draft' ? 'Saving draft...' : 'Saving changes...')
      : undefined;

    try {
      // Preserve author-selected colors while enforcing the editor HTML allowlist.
      let contentToSave = itemForSave.content ? sanitizeEditorHtml(itemForSave.content) : '';

      // Auto-Trimmer: Remove ghost spaces at the end
      if (contentToSave) {
        contentToSave = trimTrailingHtml(contentToSave);
      }

      const itemToSave = normalizeScheduledAtForSave(
        { ...itemForSave, content: contentToSave },
        status
      );

      const submittedAddToMenu = addToMenuRef.current;
      const savedData = await onSave(itemToSave as Post | Page, submittedAddToMenu, isAutoSave, {
        workflowAction,
        ...(!isPage && itemForSave.id ? { expectedStatus } : {}),
      });
      const savedSnapshot = buildSavedSnapshot(itemToSave as Post | Page, savedData);
      const savedStatus = savedSnapshot.status || status;
      const currentSnapshot = mergeSavedEditorChanges(
        itemForSave,
        savedSnapshot,
        itemRef.current,
        contentRef.current
      );
      const hasNewerChanges = hasUnsavedEditorChanges(
        currentSnapshot,
        savedSnapshot,
        currentSnapshot.content || '',
        addToMenuRef.current,
        submittedAddToMenu
      );
      initialItemRef.current = savedSnapshot;
      initialAddToMenuRef.current = submittedAddToMenu;
      itemRef.current = currentSnapshot;
      contentRef.current = currentSnapshot.content || '';
      setItem((prev) =>
        mergeSavedEditorChanges(itemForSave, savedSnapshot, prev, contentRef.current)
      );

      if (savedData && savedData.id) {
        void loadAuditLogs(String(savedData.id), isPage);
      }

      // Auto Save Behavior Customization
      if (!isAutoSave) {
        // Success feedback for manual saves
        const isUpdate = !!initialItem?.id;
        const contentType = isPage ? 'Page' : 'Post';
        if (manualSaveToastId) notify.dismiss(manualSaveToastId);
        if (workflowAction === 'submit_review' && savedStatus === 'pending_review') {
          notify.success('Post submitted for review.');
        } else if (workflowAction === 'withdraw_review' && savedStatus === 'draft') {
          notify.success('Submission withdrawn to Draft.');
        } else if (workflowAction === 'return_draft' && savedStatus === 'draft') {
          notify.success('Post returned to the Writer as a draft.');
        } else if (workflowAction === 'save_review' && savedStatus === 'pending_review') {
          notify.success('Review changes saved.');
        } else if (workflowAction === 'archive' && savedStatus === 'archived') {
          notify.success('Post archived successfully.');
        } else if (status === 'scheduled' && savedStatus !== 'scheduled') {
          notify.error(`${contentType} could not be scheduled and was saved as a draft.`);
        } else if (savedStatus === 'draft') {
          notify.success(`${contentType} draft saved!`);
        } else if (savedStatus === 'scheduled') {
          notify.success(`${contentType} scheduled successfully!`);
        } else {
          notify.success(isUpdate ? `${contentType} updated!` : `${contentType} published!`);
        }
      }

      setLastSaved(new Date());
      setSaveStatus(hasNewerChanges ? 'idle' : 'saved');
      onDirtyChange?.(hasNewerChanges);
      if (saveStatusResetRef.current !== null) {
        window.clearTimeout(saveStatusResetRef.current);
      }
      saveStatusResetRef.current = window.setTimeout(() => {
        if (mountedRef.current) setSaveStatus('idle');
      }, 6000);
      return savedData;
    } catch (err) {
      console.error('Save failed:', err);
      const errorMessage = getErrorMessage(err).trim();
      const isConflict =
        errorMessage === 'Content changed in another tab. Reload before saving again.';
      const reason = isConflict ? SAVE_CONFLICT_MESSAGE : errorMessage;
      setSaveError(reason);
      setSaveStatus('error');
      if (manualSaveToastId) notify.dismiss(manualSaveToastId);
      if (isConflict) {
        notify.error(SAVE_CONFLICT_MESSAGE);
      } else if (!isAutoSave) {
        notify.error(reason ? 'Save failed: ' + reason : 'Save failed. Try again.');
      }
      return null;
    } finally {
      isSavingRef.current = false;
      if (mountedRef.current && !isAutoSave) setIsSaving(false);
    }
  };

  // Track mount status
  const mountedRef = React.useRef(true);
  useEffect(() => {
    return () => {
      mountedRef.current = false;
      if (saveStatusResetRef.current !== null) {
        window.clearTimeout(saveStatusResetRef.current);
      }
    };
  }, []);

  const parseJsonResponse = React.useCallback(async (res: Response, actionLabel: string) => {
    const rawText = await res.text();

    if (!rawText) {
      throw new Error(`${actionLabel} failed: empty server response (HTTP ${res.status})`);
    }

    let data: import('../types').ContentEditorResponse;
    try {
      data = JSON.parse(rawText);
    } catch {
      const preview = rawText
        .replace(/<[^>]+>/g, ' ')
        .replace(/\s+/g, ' ')
        .trim()
        .slice(0, 140);
      const detail = preview ? `: ${preview}` : '';

      throw new Error(
        `${actionLabel} failed: server returned non-JSON response (HTTP ${res.status})${detail}`
      );
    }

    if (!res.ok || !data?.success) {
      throw new Error(data?.error || data?.message || `${actionLabel} failed (HTTP ${res.status})`);
    }

    return data;
  }, []);

  const aiAssistant = useAiWriting({
    settings,
    parseJsonResponse,
  });
  const { onGenerate, onCheck, pendingResult, clearPendingResult } = aiAssistant;

  const handleAiGenerate = React.useCallback(() => {
    if (!item) return;
    void onGenerate({
      title: item.title || '',
      content: item.content || '',
    });
  }, [onGenerate, item]);

  const handleAiCheckRequest = React.useCallback(() => {
    if (!item) return;
    void onCheck({
      content: item.content || '',
    });
  }, [onCheck, item]);

  const handleApplyAiAppend = React.useCallback(() => {
    if (!pendingResult) return;

    setItem((prev) => {
      if (!prev) return null;
      const currentContent = prev.content || '';
      const nextContent =
        currentContent.trim() && pendingResult.html.trim()
          ? `${currentContent}\n${pendingResult.html}`
          : `${currentContent}${pendingResult.html || ''}`;
      return { ...prev, content: nextContent };
    });

    clearPendingResult();
    setEditorContentRevision((revision) => revision + 1);
    notify.success('AI draft appended to the article.');
  }, [clearPendingResult, pendingResult]);

  const handleApplyAiReplace = React.useCallback(() => {
    if (!pendingResult) return;

    setItem((prev) => (prev ? { ...prev, content: pendingResult.html || prev.content } : null));
    setEditorContentRevision((revision) => revision + 1);
    notify.success(
      pendingResult.mode === 'check'
        ? 'AI-reviewed copy applied.'
        : 'AI draft replaced the current article body.'
    );
    clearPendingResult();
  }, [clearPendingResult, pendingResult]);

  const handleDiscardAiResult = React.useCallback(() => {
    clearPendingResult();
    notify.success('AI draft discarded.');
  }, [clearPendingResult]);

  const loadAuditLogs = React.useCallback(
    async (contentId: string, pageMode: boolean) => {
      if (!contentId) {
        setAuditLogs([]);
        return;
      }

      setIsAuditLogsLoading(true);
      try {
        const params = new URLSearchParams({
          id: String(contentId),
          type: pageMode ? 'page' : 'post',
        });
        const res = await vonFetch(`${API.contentAuditLogs}?${params.toString()}`, {
          headers: {
            'Content-Type': 'application/json',
            ...(getAuthHeader() ? { Authorization: getAuthHeader() } : {}),
          },
        });

        const data = await parseJsonResponse(res, 'Edit history');
        setAuditLogs(Array.isArray(data.logs) ? data.logs : []);
      } catch (err) {
        console.error('Failed to load edit history:', err);
        setAuditLogs([]);
      } finally {
        setIsAuditLogsLoading(false);
      }
    },
    [parseJsonResponse]
  );

  useEffect(() => {
    if (!item?.id) {
      setAuditLogs([]);
      setIsAuditLogsLoading(false);
      return;
    }

    void loadAuditLogs(String(item.id), isPage);
  }, [item?.id, isPage, loadAuditLogs]);

  const loadFeaturedMedia = React.useCallback(
    async (page = 1, search = featuredMediaSearchQuery) => {
      const requestId = ++featuredMediaRequestIdRef.current;
      setIsFeaturedLibraryLoading(true);
      try {
        const params = new URLSearchParams({ page: String(page), limit: '18' });
        if (search) params.set('search', search);
        const res = await vonFetch(`${API.listMedia}?${params.toString()}`);
        const data = await res.json();

        if (requestId !== featuredMediaRequestIdRef.current) return;
        if (data.success) {
          setFeaturedMediaFiles(data.files || []);
          setFeaturedMediaPage(data.currentPage || page);
          setFeaturedMediaTotalPages(data.totalPages || 1);
        } else {
          notify.error(data.message || 'Failed to load media library');
        }
      } catch {
        if (requestId === featuredMediaRequestIdRef.current) {
          notify.error('Failed to load media library');
        }
      } finally {
        if (requestId === featuredMediaRequestIdRef.current) {
          setIsFeaturedLibraryLoading(false);
        }
      }
    },
    [featuredMediaSearchQuery]
  );

  useEffect(() => {
    if (isFeaturedLibraryOpen) {
      void loadFeaturedMedia(1, featuredMediaSearchQuery);
    }
  }, [featuredMediaSearchQuery, isFeaturedLibraryOpen, loadFeaturedMedia]);

  const openFeaturedLibrary = () => {
    setIsFeaturedLibraryOpen(true);
  };

  const closeFeaturedLibrary = () => {
    featuredMediaRequestIdRef.current += 1;
    setIsFeaturedLibraryLoading(false);
    setIsFeaturedLibraryOpen(false);
  };

  const handleFeaturedMediaSearch = (event: React.FormEvent) => {
    event.preventDefault();
    const normalizedSearch = commitFeaturedMediaSearch();
    if (normalizedSearch === featuredMediaSearchQuery) {
      void loadFeaturedMedia(1, normalizedSearch);
    }
  };

  const applyFeaturedImage = (url?: string) => {
    if (!url) return;
    setItem((prev) => (prev ? { ...prev, image: url } : null));
    closeFeaturedLibrary();
    notify.success('Featured image updated!');
  };

  const handleFeaturedImageUpload = async (e: React.ChangeEvent<HTMLInputElement>) => {
    const file = e.target.files?.[0];
    if (!file) return;

    try {
      const formData = new FormData();
      formData.append('file', file);

      const res = await vonFetch(API.uploadFile, {
        method: 'POST',
        body: formData,
      });
      const data = await res.json();

      if (data.success && (data.webpUrl || data.url)) {
        applyFeaturedImage(data.webpUrl || data.url);
      } else {
        notify.error('Upload failed: ' + (data.error || data.message || 'Unknown error'));
      }
    } catch (error) {
      notify.error('Upload failed: ' + getErrorMessage(error, 'Unknown error'));
    } finally {
      e.target.value = '';
    }
  };

  if (!item) return null;
  if (isSeoRestoring) {
    return (
      <div role="status" className="p-6 text-sm text-gray-500 dark:text-gray-400">
        Loading complete content...
      </div>
    );
  }

  const postStatus = !isPage ? (item.status as PostStatus) : null;
  const isPendingReview = postStatus === 'pending_review';
  const isWriterLocked = normalizedRoleIsWriter && postStatus !== null && postStatus !== 'draft';
  const isReviewerPending = normalizedRoleIsReviewer && isPendingReview;
  const hasPendingReviewContentChanges =
    isReviewerPending &&
    hasUnsavedEditorContentChanges(item, initialItemRef.current, contentRef.current);
  const saveStatusLabel = buildSaveStatusLabel(saveStatus, lastSaved, autoSaveCountdown, saveError);
  const saveStatusClassName = getSaveStatusClassName(saveStatus);
  const publishingChecks = [
    { label: 'Title', ready: Boolean(item.title?.trim()) },
    { label: 'Content', ready: Boolean(getPostEditorCleanText(item.content || '')) },
    { label: 'Slug', ready: Boolean(item.slug?.trim()) },
    {
      label: 'Excerpt / Meta',
      ready: Boolean(item.excerpt?.trim() || item.metaDescription?.trim()),
    },
    ...(!isPage
      ? [
          { label: 'Featured Image', ready: Boolean((item as Post).image?.trim()) },
          { label: 'Category', ready: Boolean((item as Post).category?.trim()) },
          {
            label: 'Schedule',
            ready: item.status !== 'scheduled' || Boolean((item as Post).scheduledAt?.trim()),
          },
        ]
      : []),
  ];
  const completedPublishingChecks = publishingChecks.filter((check) => check.ready).length;
  const secondaryActionLabel = isReviewerPending ? 'Save Review' : 'Save Draft';
  const publishActionLabel = normalizedRoleIsWriter
    ? isPendingReview
      ? 'Withdraw to Draft'
      : isWriterLocked
        ? 'Read only'
        : 'Submit for Review'
    : item.status === 'scheduled'
      ? 'Schedule'
      : item.status === 'archived'
        ? 'Archive'
        : item.status === 'published'
          ? 'Update'
          : 'Publish';
  const handleSecondarySave = () => {
    if (isReviewerPending) {
      void handleSave('pending_review', false, undefined, 'save_review');
      return;
    }
    void handleSave('draft', false, undefined, 'save_draft');
  };
  const requireSavedReviewContent = () => {
    if (!hasPendingReviewContentChanges) return true;
    notify.info('Save review changes before changing this submission status.');
    return false;
  };
  const handlePrimaryPublish = () => {
    if (normalizedRoleIsWriter) {
      if (isPendingReview) {
        void handleSave('draft', false, undefined, 'withdraw_review');
      } else if (!isWriterLocked) {
        void handleSave('pending_review', false, undefined, 'submit_review');
      }
      return;
    }
    if (isReviewerPending && !requireSavedReviewContent()) return;
    const finalStatus =
      item.status === 'scheduled'
        ? 'scheduled'
        : item.status === 'archived'
          ? 'archived'
          : 'published';
    void handleSave(
      finalStatus,
      false,
      undefined,
      finalStatus === 'scheduled' ? 'schedule' : finalStatus === 'archived' ? 'archive' : 'publish'
    );
  };
  const handleReturnToDraft = () => {
    if (!requireSavedReviewContent()) return;
    void handleSave('draft', false, undefined, 'return_draft');
  };
  const handleReviewSchedule = () => {
    if (!(item as Post).scheduledAt?.trim()) {
      notify.info('Please pick a date and time first.');
      return;
    }
    if (isReviewerPending && !requireSavedReviewContent()) return;
    void handleSave('scheduled', false, undefined, 'schedule');
  };

  return (
    <div className="space-y-4 pb-24 animate-fade-in sm:space-y-6 xl:pb-0">
      <div className="flex min-w-0 items-center justify-between gap-3">
        <div className="flex min-w-0 items-center gap-2 sm:gap-4">
          <button
            type="button"
            onClick={onBack}
            disabled={isSaving}
            className="flex h-11 w-11 shrink-0 items-center justify-center rounded-full transition-colors hover:bg-slate-200 dark:hover:bg-admin-panel"
            aria-label={`Back to ${isPage ? 'pages' : 'posts'}`}
          >
            <ArrowLeft size={20} />
          </button>
          <div className="min-w-0">
            <h2 className="truncate text-xl font-bold text-slate-800 dark:text-white sm:text-2xl">
              {item.id ? 'Edit' : 'Create'} {isPage ? 'Page' : 'Post'}
            </h2>
            <p
              className={`${saveStatusClassName} ${saveStatus === 'error' ? 'wrap-break-word' : 'truncate'}`}
              role={saveStatus === 'error' ? 'alert' : undefined}
            >
              {saveStatusLabel}
            </p>
          </div>
        </div>
        <div className="hidden items-center gap-3 xl:flex">
          {!isWriterLocked && (
            <button
              type="button"
              onClick={handleSecondarySave}
              disabled={isSaving}
              className="hidden sm:flex items-center gap-2 px-4 py-2 bg-white dark:bg-admin-panel text-slate-700 dark:text-slate-200 hover:bg-slate-50 dark:hover:bg-admin-hover rounded-lg transition-all shadow-md font-medium disabled:opacity-50"
            >
              <CheckCircle size={16} className={isSaving ? 'animate-spin' : ''} />
              <span>{isSaving ? 'Saving...' : secondaryActionLabel}</span>
            </button>
          )}
          {!isWriterLocked && (
            <button
              type="button"
              onClick={handleSecondarySave}
              disabled={isSaving}
              className="sm:hidden p-2 bg-white dark:bg-admin-panel text-slate-700 dark:text-slate-200 hover:bg-slate-50 dark:hover:bg-admin-hover rounded-lg transition-all shadow-md font-medium disabled:opacity-50"
              title={isSaving ? 'Saving...' : secondaryActionLabel}
            >
              <CheckCircle size={18} className={isSaving ? 'animate-spin' : ''} />
            </button>
          )}
          {(!isWriterLocked || isPendingReview) && (
            <button
              type="button"
              onClick={handlePrimaryPublish}
              disabled={isSaving}
              className={`flex items-center gap-2 px-6 py-2 ${item.status === 'scheduled' ? 'bg-amber-500 hover:bg-amber-600 shadow-amber-500/30' : normalizedRoleIsWriter && isPendingReview ? 'bg-slate-700 hover:bg-slate-800 shadow-slate-500/20' : 'bg-blue-600 hover:bg-blue-700 shadow-blue-500/30'} text-white rounded-lg transition-colors shadow-lg font-medium disabled:opacity-70`}
            >
              <Globe size={18} className={isSaving ? 'animate-spin' : ''} />
              <span>{isSaving ? 'Saving...' : publishActionLabel}</span>
            </button>
          )}
        </div>
      </div>

      <div
        className="sticky top-0 z-30 -mx-3 flex overflow-x-auto border-y border-slate-200 bg-white/95 px-3 py-2 backdrop-blur-xl dark:border-admin-border dark:bg-admin-canvas/95 sm:-mx-4 sm:px-4 xl:hidden"
        aria-label="Editor sections"
      >
        {(
          [
            { id: 'write', label: 'Write', icon: <FileText size={17} /> },
            {
              id: 'publish',
              label: 'Publish & SEO',
              icon: <Globe size={17} />,
              badge:
                completedPublishingChecks < publishingChecks.length
                  ? publishingChecks.length - completedPublishingChecks
                  : undefined,
            },
            { id: 'ai', label: 'AI', icon: <Sparkles size={17} /> },
          ] as const
        ).map((panel) => (
          <button
            key={panel.id}
            type="button"
            onClick={() => setMobilePanel(panel.id)}
            aria-pressed={mobilePanel === panel.id}
            className={`flex min-h-11 shrink-0 items-center gap-2 rounded-lg px-3 text-sm font-semibold transition-colors ${
              mobilePanel === panel.id
                ? 'bg-blue-600 text-white shadow-sm dark:bg-gray-200 dark:text-gray-900'
                : 'text-slate-600 hover:bg-slate-100 dark:text-slate-300 dark:hover:bg-admin-hover'
            }`}
          >
            {panel.icon}
            {panel.label}
            {'badge' in panel && panel.badge ? (
              <span
                className={`flex h-5 min-w-5 items-center justify-center rounded-full px-1 text-[11px] ${
                  mobilePanel === panel.id
                    ? 'bg-white/20 text-white'
                    : 'bg-amber-100 text-amber-700 dark:bg-amber-900/40 dark:text-amber-300'
                }`}
              >
                {panel.badge}
              </span>
            ) : null}
          </button>
        ))}
      </div>

      <div className="grid min-w-0 grid-cols-1 gap-4 lg:gap-6 xl:grid-cols-3 xl:gap-8">
        <div
          className={`${mobilePanel === 'write' ? 'block' : 'hidden'} min-w-0 space-y-4 sm:space-y-6 xl:col-span-2 xl:block`}
        >
          <fieldset
            disabled={isWriterLocked || isSaving}
            className="flex min-w-0 flex-col gap-4 border-0 p-0 sm:gap-6"
          >
            <div className="rounded-xl border border-slate-200 bg-white p-4 shadow-xs dark:border-admin-border dark:bg-admin-panel sm:p-6">
              <input
                id="post-title"
                name="title"
                aria-label={isPage ? 'Page title' : 'Post title'}
                type="text"
                maxLength={TITLE_MAX_LENGTH}
                placeholder="Enter title here..."
                className="w-full rounded-lg border-none bg-transparent px-2 py-1 -mx-2 -my-1 text-2xl font-bold text-slate-900 placeholder-slate-300 transition-all duration-200 focus:border-blue-500 focus:ring-2 focus:ring-blue-500/20 dark:text-white dark:placeholder-slate-600 sm:text-3xl dark:focus:border-gray-400 dark:focus:ring-gray-400/20"
                value={item.title || ''}
                onChange={handleTitleChange}
              />
              <p
                className={`mt-2 text-xs ${
                  titleLength >= TITLE_MAX_LENGTH
                    ? 'text-amber-600 dark:text-amber-400'
                    : 'text-slate-500 dark:text-gray-400'
                }`}
              >
                {titleLength}/{TITLE_MAX_LENGTH} characters
              </p>
            </div>
            <div className="bg-white dark:bg-admin-panel rounded-xl shadow-md border border-slate-200 dark:border-admin-border flex flex-col">
              <Editor
                key={item.id || 'new-post'}
                initialContent={item.content || ''}
                contentRevision={editorContentRevision}
                onChange={handleEditorChange}
                onImmediateChange={handleEditorImmediateChange}
                onImageClick={isPage ? undefined : handleEditorImageClick}
                readOnly={isWriterLocked || isSaving}
              />
            </div>
          </fieldset>
        </div>

        <div className="min-w-0 space-y-6">
          <div className={`${mobilePanel === 'ai' ? 'block' : 'hidden'} xl:block`}>
            <fieldset disabled={isWriterLocked || isSaving} className="contents">
              <AiWritingPanel
                title={item.title || ''}
                hasContent={Boolean(getPostEditorCleanText(item.content || ''))}
                activeModel={aiAssistant.activeModel}
                credentialSource={aiAssistant.credentialSource}
                mode={aiAssistant.mode}
                writePrompt={aiAssistant.writePrompt}
                pendingResult={aiAssistant.pendingResult}
                isGenerating={aiAssistant.isGenerating}
                isChecking={aiAssistant.isChecking}
                isSaving={isSaving}
                onModeChange={aiAssistant.setMode}
                onWritePromptChange={aiAssistant.setWritePrompt}
                onGenerate={handleAiGenerate}
                onCheck={handleAiCheckRequest}
                onApplyAppend={handleApplyAiAppend}
                onApplyReplace={handleApplyAiReplace}
                onDiscard={handleDiscardAiResult}
              />
            </fieldset>
          </div>
          <div
            className={`${mobilePanel === 'publish' ? 'flex' : 'hidden'} flex-col gap-6 xl:flex`}
          >
            <fieldset disabled={isWriterLocked || isSaving} className="contents">
              <div className="bg-white dark:bg-admin-panel p-6 rounded-xl border border-slate-200 dark:border-admin-border shadow-xs space-y-4">
                <h3 className="font-bold text-slate-900 dark:text-white">Publishing</h3>
                <div className="rounded-lg border border-slate-200 bg-slate-50 p-3 dark:border-admin-border dark:bg-admin-canvas">
                  <div className="flex items-center justify-between gap-3">
                    <span className="text-sm font-semibold text-slate-700 dark:text-slate-200">
                      Publish readiness
                    </span>
                    <span className="text-xs font-bold text-slate-500 dark:text-gray-400">
                      {completedPublishingChecks}/{publishingChecks.length}
                    </span>
                  </div>
                  <div className="mt-2 flex flex-wrap gap-2">
                    {publishingChecks.map((check) => (
                      <span
                        key={check.label}
                        className={`rounded-full px-2 py-1 text-xs font-semibold ${
                          check.ready
                            ? 'bg-emerald-100 text-emerald-700 dark:bg-emerald-900/30 dark:text-emerald-300'
                            : 'bg-amber-100 text-amber-700 dark:bg-amber-900/30 dark:text-amber-300'
                        }`}
                      >
                        {check.ready ? 'Ready' : 'Needs'} {check.label}
                      </span>
                    ))}
                  </div>
                </div>
                <div>
                  <label
                    htmlFor="post-status"
                    className="block text-xs font-medium text-slate-500 mb-1.5 dark:text-gray-400"
                  >
                    Status
                  </label>
                  {normalizedRoleIsWriter || isReviewerPending ? (
                    <div className="rounded-lg border border-slate-200 bg-slate-50 px-3 py-2 text-sm font-semibold text-slate-700 dark:border-admin-border dark:bg-admin-canvas dark:text-slate-200">
                      {getPostStatusLabel(item.status as PostStatus)}
                    </div>
                  ) : (
                    <select
                      id="post-status"
                      name="status"
                      className="w-full p-2 rounded-lg border border-slate-200 dark:border-admin-border bg-slate-50 dark:bg-admin-canvas text-slate-900 dark:text-slate-100 focus:ring-2 focus:ring-blue-500/20 focus:border-blue-500 transition-all duration-200 text-sm dark:focus:ring-gray-400/20 dark:focus:border-gray-400"
                      value={item.status || 'draft'}
                      onChange={(e) => {
                        const newStatus = e.target.value as Post['status'];
                        // Safety: Prevent rescheduling already published posts to protect SEO
                        if (
                          initialItem &&
                          initialItem.status === 'published' &&
                          newStatus === 'scheduled'
                        ) {
                          notify.error('Cannot schedule an already published post (SEO Safety).');
                          return;
                        }
                        setItem((prev) => {
                          if (!prev) return null;
                          return isPage
                            ? ({ ...prev, status: newStatus as Page['status'] } as Page)
                            : ({ ...prev, status: newStatus } as Post);
                        });
                      }}
                    >
                      <option value="published">Published</option>
                      <option value="draft">Draft</option>
                      {!isPage && <option value="scheduled">Scheduled</option>}
                      {!isPage && <option value="archived">Archived</option>}
                    </select>
                  )}
                </div>
                {isReviewerPending && (
                  <button
                    type="button"
                    onClick={handleReturnToDraft}
                    disabled={isSaving}
                    className="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm font-semibold text-slate-700 transition-colors hover:bg-slate-100 disabled:opacity-50 dark:border-admin-border-strong dark:text-slate-200 dark:hover:bg-admin-hover"
                  >
                    Return to Draft
                  </button>
                )}
                {!isPage && (item.status === 'scheduled' || isReviewerPending) && (
                  <div className="space-y-2">
                    <label
                      htmlFor="post-publish-date"
                      className="block text-sm font-medium text-slate-500 dark:text-gray-400"
                    >
                      Publish Date & Time
                    </label>
                    <input
                      id="post-publish-date"
                      name="scheduledAt"
                      type="datetime-local"
                      min={minimumScheduleInput(settings?.timeZone, scheduleClock)}
                      onFocus={() => setScheduleClock(new Date())}
                      className="w-full p-2 rounded-lg border border-slate-200 dark:border-admin-border bg-slate-50 dark:bg-admin-canvas text-slate-900 dark:text-slate-100 focus:ring-2 focus:ring-blue-500/20 focus:border-blue-500 transition-all duration-200 text-sm dark:focus:ring-gray-400/20 dark:focus:border-gray-400"
                      value={normalizeScheduledInputValue((item as Post).scheduledAt)}
                      onChange={(e) =>
                        setItem((prev) => (prev ? { ...prev, scheduledAt: e.target.value } : null))
                      }
                    />
                    <button
                      type="button"
                      onClick={handleReviewSchedule}
                      disabled={isSaving}
                      className="w-full py-2 bg-amber-100 dark:bg-amber-900/40 text-amber-700 dark:text-amber-400 rounded-lg font-bold border border-amber-200 dark:border-amber-800 hover:bg-amber-200 dark:hover:bg-amber-800 transition-colors flex items-center justify-center gap-2"
                    >
                      <Activity size={16} />
                      <span>
                        {isSaving
                          ? 'Scheduling...'
                          : isReviewerPending
                            ? 'Schedule Submission'
                            : 'Set Schedule Now'}
                      </span>
                    </button>
                    {(item as Post).scheduledAt && (
                      <div className="flex items-center justify-between p-2 bg-amber-50 dark:bg-amber-900/30 rounded-lg border border-amber-200 dark:border-amber-800">
                        <span className="text-xs text-amber-700 dark:text-amber-300">
                          Target: {formatScheduledTarget((item as Post).scheduledAt)}
                        </span>
                        <button
                          type="button"
                          onClick={() =>
                            setItem((prev) => {
                              if (!prev) return null;
                              const currentPost = prev as Post;
                              return {
                                ...currentPost,
                                status: isReviewerPending ? currentPost.status : 'draft',
                                scheduledAt: '',
                              };
                            })
                          }
                          className="text-xs text-red-500 hover:text-red-700 font-medium"
                        >
                          Cancel
                        </button>
                      </div>
                    )}
                    <p className="text-xs text-slate-400 dark:text-gray-400">
                      Post will auto-publish at this future time ({settings?.timeZone || 'UTC'}).
                    </p>
                  </div>
                )}
                <div>
                  <div className="flex justify-between items-center mb-1">
                    <label
                      htmlFor="post-slug"
                      className="block text-sm font-medium text-slate-500 dark:text-gray-400"
                    >
                      Slug
                    </label>
                    <button
                      onClick={() => {
                        if (!item.title) {
                          notify.info('Enter a title first');
                          return;
                        }
                        // Use helper for clean text
                        const cleanTitle = getPostEditorCleanText(item.title);
                        const slug = slugify(cleanTitle.replace(/[^\p{L}\p{M}\p{N}\s-]/gu, ''));
                        if (!slug) {
                          notify.info(
                            'Leave Slug empty and save. The address is created from the title.'
                          );
                          return;
                        }
                        setItem((prev) => (prev ? { ...prev, slug } : null));
                      }}
                      className="text-xs flex items-center gap-1 text-green-600 hover:text-green-700 font-bold bg-green-50 dark:bg-green-900/30 px-2 py-1 rounded-full transition-colors"
                    >
                      <Sparkles size={12} /> Auto Generate
                    </button>
                  </div>
                  <input
                    id="post-slug"
                    name="slug"
                    type="text"
                    className="w-full p-2 rounded-lg border border-slate-200 dark:border-admin-border bg-slate-50 dark:bg-admin-canvas text-slate-900 dark:text-slate-100 focus:ring-2 focus:ring-blue-500/20 focus:border-blue-500 transition-all duration-200 text-sm dark:focus:ring-gray-400/20 dark:focus:border-gray-400"
                    placeholder="url-friendly-slug"
                    value={item.slug || ''}
                    onChange={(e) =>
                      setItem((prev) => (prev ? { ...prev, slug: e.target.value } : null))
                    }
                  />
                </div>
                {!isPage && (
                  <div>
                    <label
                      htmlFor="post-category-select"
                      className="block text-sm font-medium text-slate-500 mb-1 dark:text-gray-400"
                    >
                      Category
                    </label>
                    <div className="space-y-2">
                      <select
                        id="post-category-select"
                        name="categoryPreset"
                        aria-label="Choose existing category"
                        aria-describedby={categoryDescription}
                        value={selectedCategoryLabel || '__custom__'}
                        onChange={(e) => {
                          if (e.target.value === '__custom__') return;
                          setItem((prev) => (prev ? { ...prev, category: e.target.value } : null));
                        }}
                        className="w-full p-2 rounded-lg border border-slate-200 dark:border-admin-border bg-white dark:bg-admin-canvas text-slate-900 dark:text-slate-100 text-sm"
                      >
                        {availableCategories.map((category) => (
                          <option key={category} value={category}>
                            {category}
                          </option>
                        ))}
                        <option value="__custom__">Custom category...</option>
                      </select>
                      <input
                        id="post-category"
                        name="category"
                        aria-label="Custom category"
                        maxLength={100}
                        aria-describedby={categoryDescription}
                        type="text"
                        className="w-full p-2 rounded-lg border border-slate-200 dark:border-admin-border bg-slate-50 dark:bg-admin-canvas text-slate-900 dark:text-slate-100 focus:ring-2 focus:ring-blue-500/20 focus:border-blue-500 transition-all duration-200 text-sm dark:focus:ring-gray-400/20 dark:focus:border-gray-400"
                        value={(item as Post).category || ''}
                        placeholder="e.g. News or Technology"
                        onChange={(e) =>
                          setItem((prev) => (prev ? { ...prev, category: e.target.value } : null))
                        }
                      />
                    </div>
                    <p
                      id="post-category-help"
                      className="mt-1 text-xs text-slate-400 dark:text-gray-400"
                    >
                      Pick an existing category or type a new one. Max 100 characters. Empty values
                      still save as Uncategorized. Categories matching system or folder paths use
                      Post Name article links in Category &amp; Name mode.
                    </p>
                    {categoryFolderConflict && (
                      <div
                        id="post-category-path-warning"
                        role="status"
                        aria-live="polite"
                        className="mt-2 flex items-start gap-2 rounded-lg border border-amber-200 bg-amber-50 p-2 text-xs leading-relaxed text-amber-900 dark:border-amber-500/30 dark:bg-amber-500/10 dark:text-amber-200"
                      >
                        <AlertTriangle size={14} className="mt-0.5 shrink-0" aria-hidden="true" />
                        <span>
                          The /{categoryFolderConflict}/ path is used by VonCMS. In Category &amp;
                          Name mode, this article uses a safe fallback URL instead: Post Name, or
                          its Post ID if the slug is also reserved. The category name is unchanged;
                          saving remains available.
                        </span>
                      </div>
                    )}
                  </div>
                )}
                <div>
                  <div className="flex justify-between items-center mb-1">
                    <label
                      htmlFor="post-excerpt"
                      className="block text-sm font-medium text-slate-500 dark:text-gray-400"
                    >
                      Excerpt
                    </label>
                    <button
                      onClick={() => {
                        if (item.content) {
                          const excerpt = getPostEditorAutofillText(
                            item.content,
                            EXCERPT_RECOMMENDED_MAX_LENGTH
                          );
                          if (excerpt) {
                            setItem((prev) => (prev ? { ...prev, excerpt } : null));
                          } else {
                            notify.info(
                              'No suggestion fits. Add readable text or shorten the opening word.'
                            );
                          }
                        } else {
                          notify.info('Add content first');
                        }
                      }}
                      className="text-xs flex items-center gap-1 text-blue-600 hover:text-blue-700 font-bold bg-blue-50 dark:bg-admin-hover-strong/30 px-2 py-1 rounded-full transition-colors dark:hover:text-white"
                    >
                      <Sparkles size={12} /> Auto Fill
                    </button>
                  </div>
                  <textarea
                    id="post-excerpt"
                    name="excerpt"
                    className="w-full p-2 rounded-lg border border-slate-200 dark:border-admin-border bg-slate-50 dark:bg-admin-canvas text-slate-900 dark:text-slate-100 focus:ring-2 focus:ring-blue-500/20 focus:border-blue-500 transition-all duration-200 h-24 text-sm dark:focus:ring-gray-400/20 dark:focus:border-gray-400"
                    value={item.excerpt || ''}
                    onChange={(e) =>
                      setItem((prev) => (prev ? { ...prev, excerpt: e.target.value } : null))
                    }
                    maxLength={EXCERPT_MAX_LENGTH}
                    placeholder="Short summary (recommended 160-200, maximum 220 characters)..."
                    aria-describedby="post-excerpt-help"
                  />
                  <p
                    id="post-excerpt-help"
                    className="mt-1 flex flex-wrap items-center justify-between gap-x-3 gap-y-1 text-xs text-slate-400 dark:text-gray-400"
                  >
                    <span>
                      {excerptLength}/{EXCERPT_MAX_LENGTH} characters
                    </span>
                    <span>Recommended: 160-200 characters</span>
                  </p>
                </div>

                {/* Featured Image - For Posts Only */}
                {!isPage && (
                  <div>
                    <div className="flex justify-between items-center mb-1">
                      <label
                        htmlFor="post-image"
                        className="block text-sm font-medium text-slate-500 dark:text-gray-400"
                      >
                        Featured Image
                      </label>
                      <button
                        onClick={() => {
                          // Clear image so backend auto-detects from content
                          setItem((prev) => (prev ? { ...prev, image: '' } : null));
                          notify.success('Featured image cleared. Will auto-detect on save.');
                        }}
                        className="text-xs flex items-center gap-1 text-orange-600 hover:text-orange-700 font-bold bg-orange-50 dark:bg-orange-900/30 px-2 py-1 rounded-full transition-colors"
                      >
                        <Sparkles size={12} /> Refresh from Content
                      </button>
                    </div>
                    <div className="flex flex-wrap gap-2 mb-3">
                      <button
                        type="button"
                        onClick={() => featuredImageInputRef.current?.click()}
                        className="inline-flex items-center gap-2 px-3 py-2 rounded-lg bg-blue-600 text-white hover:bg-blue-700 transition-colors text-sm font-medium dark:bg-admin-hover dark:hover:bg-admin-hover-strong"
                      >
                        <Upload size={16} />
                        Upload Image
                      </button>
                      <button
                        type="button"
                        onClick={openFeaturedLibrary}
                        className="inline-flex items-center gap-2 px-3 py-2 rounded-lg border border-slate-200 dark:border-admin-border bg-white dark:bg-admin-canvas text-slate-700 dark:text-zinc-200 hover:bg-slate-50 dark:hover:bg-admin-hover transition-colors text-sm font-medium"
                      >
                        <Images size={16} />
                        Browse Media Gallery
                      </button>
                      <input
                        ref={featuredImageInputRef}
                        id="featured-image-upload"
                        name="featuredImageUpload"
                        aria-label="Upload featured image"
                        type="file"
                        accept="image/*"
                        className="hidden dark:accent-gray-400"
                        onChange={handleFeaturedImageUpload}
                      />
                    </div>
                    <input
                      id="post-image"
                      name="image"
                      aria-label="Featured image URL"
                      type="text"
                      className="w-full p-2 rounded-lg border border-slate-200 dark:border-admin-border bg-slate-50 dark:bg-admin-canvas text-slate-900 dark:text-slate-100 focus:ring-2 focus:ring-blue-500/20 focus:border-blue-500 transition-all duration-200 text-sm dark:focus:ring-gray-400/20 dark:focus:border-gray-400"
                      placeholder="Paste image URL if needed..."
                      value={(item as Post).image || ''}
                      onChange={(e) =>
                        setItem((prev) => (prev ? { ...prev, image: e.target.value } : null))
                      }
                    />
                    {(item as Post).image && (
                      <div className="mt-2 relative group">
                        <SafeImage
                          src={(item as Post).image}
                          alt="Featured"
                          className="w-full h-32 object-cover rounded-lg border border-slate-200 dark:border-admin-border"
                        />
                        <button
                          onClick={() => setItem((prev) => (prev ? { ...prev, image: '' } : null))}
                          className="absolute top-1 right-1 p-1 bg-red-500 text-white rounded-full opacity-0 group-hover:opacity-100 transition-opacity"
                          title="Remove image"
                        >
                          <X size={14} />
                        </button>
                      </div>
                    )}
                  </div>
                )}

                {/* Navigation Toggle */}
                {isPage && (
                  <div className="pt-4 border-t border-slate-100 dark:border-admin-border">
                    <label className="flex items-center gap-3 cursor-pointer group">
                      <div
                        className={`w-5 h-5 rounded-sm border flex items-center justify-center transition-colors ${addToMenu ? 'bg-primary-600 border-primary-600 text-white' : 'bg-white dark:bg-admin-canvas border-slate-300 dark:border-admin-border-strong'}`}
                      >
                        {addToMenu && <Globe size={12} />}
                      </div>
                      <input
                        id="post-add-menu"
                        name="addToMenu"
                        type="checkbox"
                        checked={addToMenu}
                        onChange={(e) => setAddToMenu(e.target.checked)}
                        className="hidden"
                      />
                      <span className="text-sm font-medium text-slate-700 dark:text-slate-300 group-hover:text-primary-600 transition-colors">
                        Add to Navigation Menu
                      </span>
                    </label>
                  </div>
                )}
              </div>
            </fieldset>

            <PostEditorAuditSummary
              itemId={item.id}
              logs={auditLogs}
              isLoading={isAuditLogsLoading}
              onOpenHistory={() => setIsAuditHistoryOpen(true)}
            />

            <fieldset disabled={isWriterLocked || isSaving} className="contents">
              <PostEditorSeoPanel
                metaDescriptionLimit={
                  Number.isInteger(settings?.metaDescriptionLimit) &&
                  (settings?.metaDescriptionLimit ?? 0) >= 1 &&
                  (settings?.metaDescriptionLimit ?? 0) <= 250
                    ? settings?.metaDescriptionLimit
                    : 160
                }
                item={item}
                setItem={setItem}
                isRestoring={isSeoRestoring}
                result={seoResult}
              />
            </fieldset>
          </div>
        </div>
      </div>

      <div className="admin-safe-bottom fixed inset-x-0 bottom-0 z-40 flex items-center gap-2 border-t border-slate-200 bg-white/95 px-3 pt-3 shadow-[0_-12px_28px_rgba(15,23,42,0.14)] backdrop-blur-xl dark:border-admin-border dark:bg-admin-canvas/95 xl:hidden">
        {!isWriterLocked && (
          <button
            type="button"
            onClick={handleSecondarySave}
            disabled={isSaving}
            className="flex min-h-11 flex-1 items-center justify-center gap-2 rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm font-semibold text-slate-700 transition-colors hover:bg-slate-50 disabled:opacity-50 dark:border-admin-border dark:bg-admin-panel dark:text-slate-200 dark:hover:bg-admin-hover"
          >
            <CheckCircle size={17} className={isSaving ? 'animate-spin' : ''} />
            {secondaryActionLabel}
          </button>
        )}
        {(!isWriterLocked || isPendingReview) && (
          <button
            type="button"
            onClick={handlePrimaryPublish}
            disabled={isSaving}
            className={`flex min-h-11 flex-[1.4] items-center justify-center gap-2 rounded-lg px-4 py-2 text-sm font-bold text-white shadow-lg transition-colors disabled:opacity-70 ${
              item.status === 'scheduled'
                ? 'bg-amber-500 shadow-amber-500/25 hover:bg-amber-600'
                : normalizedRoleIsWriter && isPendingReview
                  ? 'bg-slate-700 shadow-slate-500/20 hover:bg-slate-800'
                  : 'bg-blue-600 shadow-blue-500/25 hover:bg-blue-700'
            }`}
          >
            <Globe size={18} className={isSaving ? 'animate-spin' : ''} />
            {isSaving ? 'Saving...' : publishActionLabel}
          </button>
        )}
      </div>

      <PostEditorAuditHistoryModal
        isOpen={isAuditHistoryOpen}
        isPage={isPage}
        logs={auditLogs}
        isLoading={isAuditLogsLoading}
        onClose={() => setIsAuditHistoryOpen(false)}
      />

      {!isPage && (
        <FeaturedMediaLibraryModal
          isOpen={isFeaturedLibraryOpen}
          files={featuredMediaFiles}
          isLoading={isFeaturedLibraryLoading}
          page={featuredMediaPage}
          totalPages={featuredMediaTotalPages}
          searchInput={featuredMediaSearchInput}
          onSearchInputChange={setFeaturedMediaSearchInput}
          onSearch={handleFeaturedMediaSearch}
          onSelect={applyFeaturedImage}
          onPageChange={(page) => void loadFeaturedMedia(page, featuredMediaSearchQuery)}
          onClose={closeFeaturedLibrary}
        />
      )}
    </div>
  );
};

export default PostEditor;
