import React, { useState, useEffect, useCallback, useRef } from 'react';
import { Post, Page, type PostStatus, type SiteSettings, type UserRole } from '../../../../types';
import { decodeEntities } from '../../../../utils/textUtils';
import { vonFetch } from '../../../../utils/api';
import { API } from '../../../../config/site.config';
import {
  Plus,
  CheckSquare,
  Square,
  Trash2,
  Search,
  ExternalLink,
  SquarePen,
  Eye,
} from 'lucide-react';
import {
  getPermalink,
  getPagePermalink,
  normalizeSchemaDateTime,
} from '../../../../utils/siteUtils';
import SmartPagination from '../../../../components/SmartPagination';
import AdminModal from '../../../../components/admin/AdminModal';
import {
  PUBLIC_SEARCH_MAX_LENGTH,
  normalizePublicSearchInput,
} from '../../../../hooks/usePublicPostsQuery';
import {
  canDeletePostForRole,
  getPostStatusClassName,
  getPostStatusLabel,
  isPostReviewer,
  isPostWriter,
} from '../../../../utils/contentCapabilities';

interface NavItem {
  id: string;
  label: string;
  url: string;
  type: string;
}
interface ContentManagerProps {
  type: 'post' | 'page';
  posts?: Post[];
  pages?: Page[];
  settings: SiteSettings;
  navigation?: NavItem[];
  onEdit: (id: string | null, isPage?: boolean) => void;
  onDelete?: (id: string, isPage?: boolean) => Promise<boolean>;
  onToggleNav?: (pageId: string, title: string) => void;
  refreshKey?: number; // External trigger to re-fetch current page (after delete/save)
  userRole?: UserRole;
}

interface FetchMeta {
  page: number;
  limit: number;
  total: number;
  totalPages: number;
  hasMore: boolean;
}

const formatDateTime = (value?: string) => {
  if (!value) return '-';
  const normalized = value.includes('T') ? value : value.replace(' ', 'T');
  const parsed = new Date(normalized);
  if (Number.isNaN(parsed.getTime())) {
    return value;
  }
  return parsed.toLocaleDateString(undefined, {
    day: 'numeric',
    month: 'short',
    year: 'numeric',
    hour: '2-digit',
    minute: '2-digit',
  });
};

const hasBeenEdited = (item: Post | Page) => {
  const createdValue = item.createdAt || item.created_at;
  const updatedValue = item.updatedAt || item.updated_at;
  if (!createdValue || !updatedValue) return false;

  const createdTime = new Date(
    createdValue.includes('T') ? createdValue : createdValue.replace(' ', 'T')
  ).getTime();
  const updatedTime = new Date(
    updatedValue.includes('T') ? updatedValue : updatedValue.replace(' ', 'T')
  ).getTime();

  if (!Number.isNaN(createdTime) && !Number.isNaN(updatedTime)) {
    return updatedTime > createdTime;
  }

  return updatedValue !== createdValue;
};

const formatCreatedDateTime = (value?: string) => {
  if (!value) return '-';
  const normalized = value.includes('T') ? value : value.replace(' ', 'T');
  const parsed = new Date(normalized);
  if (Number.isNaN(parsed.getTime())) {
    return value;
  }
  return parsed.toLocaleDateString(undefined, {
    day: 'numeric',
    month: 'short',
    year: 'numeric',
  });
};

const formatCompactDate = (value?: string) => {
  if (!value) return '-';
  const normalized = value.includes('T') ? value : value.replace(' ', 'T');
  const parsed = new Date(normalized);
  if (Number.isNaN(parsed.getTime())) {
    return value;
  }
  return parsed.toLocaleDateString(undefined, {
    day: 'numeric',
    month: 'short',
  });
};

const formatCompactDateTime = (value?: string) => {
  if (!value) return { date: '-', time: '' };
  const normalized = value.includes('T') ? value : value.replace(' ', 'T');
  const parsed = new Date(normalized);
  if (Number.isNaN(parsed.getTime())) {
    return { date: value, time: '' };
  }
  return {
    date: parsed.toLocaleDateString(undefined, {
      day: 'numeric',
      month: 'short',
    }),
    time: parsed.toLocaleTimeString(undefined, {
      hour: '2-digit',
      minute: '2-digit',
    }),
  };
};

const getPublishDateTime = (item: Post) =>
  item.status === 'scheduled'
    ? item.scheduledAt || item.scheduled_at || item.createdAt || item.created_at
    : item.publishedAt ||
      item.published_at ||
      item.scheduledAt ||
      item.scheduled_at ||
      item.createdAt ||
      item.created_at;

const getAuthorName = (item: Post | Page) =>
  (item.author || item.author_data?.username || '').trim();

const ContentManager: React.FC<ContentManagerProps> = ({
  type,
  posts: _posts,
  pages: _pages = [],
  settings,
  onEdit,
  onDelete,
  navigation = [],
  onToggleNav,
  refreshKey = 0,
  userRole,
}) => {
  const itemsPerPage = 20;

  // Own local state for displayed items — independent of useContent().posts/pages
  const [pageItems, setPageItems] = useState<(Post | Page)[]>([]);
  const [meta, setMeta] = useState<FetchMeta>({
    page: 1,
    limit: itemsPerPage,
    total: 0,
    totalPages: 1,
    hasMore: false,
  });
  const [loading, setLoading] = useState(true);

  // Filter/search state — triggers server fetch
  const [selectedCategory, setSelectedCategory] = useState<string | null>(null);
  const [selectedStatus, setSelectedStatus] = useState<PostStatus | null>(null);
  const [searchQuery, setSearchQuery] = useState('');
  const [searchInput, setSearchInput] = useState('');

  // Selection state
  const [currentPage, setCurrentPage] = useState(1);
  const [selectedItems, setSelectedItems] = useState<Set<string>>(new Set());
  const [isProcessing, setIsProcessing] = useState(false);
  const [deletePreview, setDeletePreview] = useState<{
    type: 'post' | 'page';
    items: (Post | Page)[];
  } | null>(null);
  const [deleteError, setDeleteError] = useState('');
  const deleteInFlight = useRef(false);
  const deleteOperation = useRef(0);
  const pageRequestId = useRef(0);
  const lastRefreshKey = useRef(refreshKey);
  const canReviewPosts = type === 'post' && isPostReviewer(userRole);
  const writerView = type === 'post' && isPostWriter(userRole);
  const canDeleteItem = useCallback(
    (item: Post | Page) => type === 'page' || canDeletePostForRole(userRole, (item as Post).status),
    [type, userRole]
  );
  const selectableItems = pageItems.filter(canDeleteItem);
  const getLiveHref = (item: Post | Page): string | null => {
    if (item.status !== 'published') return null;
    if (type === 'post') {
      const post = item as Post;
      const scheduledAt = String(post.scheduledAt || post.scheduled_at || '').trim();
      if (scheduledAt) {
        const scheduledTime = Date.parse(
          normalizeSchemaDateTime(scheduledAt, settings.timeZone) || ''
        );
        if (!Number.isFinite(scheduledTime) || scheduledTime > Date.now()) return null;
      }
      return getPermalink(post, settings);
    }
    return item.slug ? getPagePermalink(item) : null;
  };
  const renderLiveLink = (item: Post | Page, desktop = false) => {
    const href = getLiveHref(item);
    return href ? (
      <a
        href={href}
        target="_blank"
        rel="noopener noreferrer"
        aria-label={`View live ${type}: ${decodeEntities(item.title)} (opens in a new tab)`}
        title="View live (opens in a new tab)"
        className={`${desktop ? 'ml-2 w-11' : 'w-full min-w-0 gap-1.5 border border-slate-200 bg-slate-100 px-2 text-sm font-semibold dark:border-admin-border dark:bg-admin-hover'} inline-flex h-11 shrink-0 items-center justify-center rounded-lg text-slate-500 transition-colors hover:bg-slate-100 hover:text-primary-600 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary-500 dark:text-gray-400 dark:hover:bg-admin-hover dark:hover:text-primary-400`}
      >
        <ExternalLink size={18} aria-hidden="true" />
        {!desktop && <span>Live</span>}
      </a>
    ) : null;
  };

  // Fetch page data from server
  const fetchPage = useCallback(
    async (
      page: number,
      filters?: { search?: string; category?: string | null; status?: PostStatus | null }
    ) => {
      const requestId = ++pageRequestId.current;
      setLoading(true);
      const endpoint = type === 'post' ? API.getPosts : API.getPages;
      const params = new URLSearchParams({
        page: String(page),
        limit: String(itemsPerPage),
      });
      const supportsSearch = type === 'post' || type === 'page';
      if (supportsSearch && filters?.search) params.set('search', filters.search);
      if (type === 'post' && filters?.category) params.set('category', filters.category);
      if (type === 'post' && filters?.status) params.set('status', filters.status);
      if (type === 'post' && filters?.status === 'pending_review' && canReviewPosts) {
        params.set('scope', 'all');
      }

      try {
        const res = await vonFetch(`${endpoint}?${params.toString()}`);
        if (res.ok) {
          const data = await res.json();
          if (requestId !== pageRequestId.current) return;

          const items = type === 'post' ? data.posts || [] : data.pages || [];
          setPageItems(items);
          setSelectedItems(new Set());
          if (data.meta) {
            setMeta({
              page: data.meta.page,
              limit: data.meta.limit,
              total: data.meta.total,
              totalPages: data.meta.totalPages,
              hasMore: data.meta.hasMore,
            });
          }
        }
      } catch (e) {
        if (requestId === pageRequestId.current) {
          console.warn('Failed to fetch page:', e);
        }
      } finally {
        if (requestId === pageRequestId.current) {
          setLoading(false);
        }
      }
    },
    [type, canReviewPosts]
  );

  // Fetch on mount and when the content type or filters change.
  useEffect(() => {
    setCurrentPage(1);
    fetchPage(1, {
      search: searchQuery || undefined,
      category: selectedCategory,
      status: selectedStatus,
    });
  }, [type, searchQuery, selectedCategory, selectedStatus]); // eslint-disable-line react-hooks/exhaustive-deps

  // Revisions survive route changes; mounted batches refresh once after settling.
  useEffect(() => {
    if (lastRefreshKey.current === refreshKey || isProcessing) return;
    lastRefreshKey.current = refreshKey;
    void fetchPage(currentPage, {
      search: searchQuery || undefined,
      category: selectedCategory,
      status: selectedStatus,
    });
  }, [
    refreshKey,
    isProcessing,
    currentPage,
    fetchPage,
    searchQuery,
    selectedCategory,
    selectedStatus,
  ]);

  // Reset to page 1 when filters change
  useEffect(() => {
    setCurrentPage(1);
  }, [selectedCategory, selectedStatus, searchQuery, type]);

  useEffect(() => {
    if (type === 'page') {
      setSelectedCategory(null);
      setSelectedStatus(null);
    }
  }, [type]);

  useEffect(
    () => () => {
      pageRequestId.current += 1;
      deleteOperation.current += 1;
    },
    []
  );

  // Handle page change
  const handlePageChange = (page: number) => {
    if (page >= 1 && page <= meta.totalPages) {
      setCurrentPage(page);
      fetchPage(page, {
        search: searchQuery || undefined,
        category: selectedCategory,
        status: selectedStatus,
      });
    }
  };

  // Handle search submit
  const handleSearch = (e: React.FormEvent) => {
    e.preventDefault();
    const normalizedSearch = searchInput.trim();
    setSearchQuery(normalizedSearch.length >= 2 ? normalizedSearch : '');
  };

  // Clear search
  const clearSearch = () => {
    setSearchInput('');
    setSearchQuery('');
  };

  // Toggle Selection Logic
  const toggleSelect = (id: string) => {
    const item = pageItems.find((candidate) => candidate.id === id);
    if (!item || !canDeleteItem(item)) return;
    const newSelected = new Set(selectedItems);
    if (newSelected.has(id)) {
      newSelected.delete(id);
    } else {
      newSelected.add(id);
    }
    setSelectedItems(newSelected);
  };

  // Select All Logic
  const toggleSelectAll = () => {
    if (selectedItems.size === selectableItems.length) {
      setSelectedItems(new Set());
    } else {
      const newSelected = new Set(selectableItems.map((item) => item.id));
      setSelectedItems(newSelected);
    }
  };

  const openDeletePreview = (items: (Post | Page)[]) => {
    if (!onDelete || deleteInFlight.current) return;
    const allowed = items.filter(canDeleteItem);
    if (!allowed.length) return;
    setDeleteError('');
    setDeletePreview({ type, items: allowed.map((item) => ({ ...item })) });
  };

  const closeDeletePreview = () => {
    if (deleteInFlight.current) return;
    setDeletePreview(null);
    setDeleteError('');
  };

  const handleBulkDelete = () => {
    openDeletePreview(pageItems.filter((item) => selectedItems.has(item.id)));
  };

  const confirmDelete = async () => {
    if (!onDelete || !deletePreview || deletePreview.type !== type || deleteInFlight.current)
      return;
    deleteInFlight.current = true;
    const operation = ++deleteOperation.current;
    const preview = deletePreview;
    let remaining = preview.items;
    let deleted = 0;
    setIsProcessing(true);
    setDeleteError('');
    try {
      for (const item of preview.items) {
        if (deleteOperation.current !== operation) return;
        const accepted = await onDelete(item.id, preview.type === 'page');
        if (deleteOperation.current !== operation) return;
        if (!accepted) {
          setDeleteError(
            'Deletion stopped. The items shown below were not confirmed deleted. Review them before retrying.'
          );
          return;
        }
        deleted++;
        remaining = remaining.filter((candidate) => candidate.id !== item.id);
        setPageItems((current) => current.filter((candidate) => candidate.id !== item.id));
        setSelectedItems((current) => {
          const next = new Set(current);
          next.delete(item.id);
          return next;
        });
        if (remaining.length) setDeletePreview({ ...preview, items: remaining });
      }
      setDeletePreview(null);
    } catch {
      if (deleteOperation.current === operation)
        setDeleteError(
          'Deletion could not be confirmed. Reload the list if needed, then review the remaining items before retrying.'
        );
    } finally {
      if (deleteOperation.current === operation) {
        deleteInFlight.current = false;
        setIsProcessing(false);
        if (deleted) {
          const page =
            currentPage > 1 && deleted === pageItems.length ? currentPage - 1 : currentPage;
          setCurrentPage(page);
        }
      }
    }
  };

  const clearFilters = () => {
    setSelectedCategory(null);
    setSelectedStatus(null);
    clearSearch();
  };

  const postStatusFilters: { value: PostStatus | null; label: string }[] = [
    { value: null, label: 'All' },
    { value: 'published', label: 'Published' },
    { value: 'draft', label: 'Draft' },
    { value: 'scheduled', label: 'Scheduled' },
    ...(canReviewPosts || writerView
      ? [
          {
            value: 'pending_review' as const,
            label: canReviewPosts ? 'Review' : 'Submitted',
          },
        ]
      : []),
    { value: 'archived', label: 'Archived' },
  ];

  const emptyMessage = searchQuery
    ? `No results found for "${searchQuery}"`
    : selectedStatus === 'pending_review'
      ? canReviewPosts
        ? 'No submissions are waiting for review.'
        : 'You have no submitted articles.'
      : `No ${type === 'post' ? 'articles' : 'pages'} found.`;

  return (
    <div className="@container space-y-6 animate-fade-in">
      <div className="flex flex-col justify-between gap-4 sm:flex-row sm:items-start">
        <div className="flex flex-col gap-2">
          <div className="flex flex-wrap items-center gap-3 sm:gap-4">
            <h2 className="text-2xl font-bold text-slate-800 dark:text-white capitalize">
              {type === 'post' ? 'Article' : 'Page'} Manager
            </h2>
            {selectedItems.size > 0 && onDelete && (
              <button
                type="button"
                title="Delete selected items"
                aria-label="Review selected items for deletion"
                onClick={handleBulkDelete}
                disabled={isProcessing}
                className="admin-action-delete flex min-h-11 items-center gap-2 rounded-lg bg-red-100 px-3 py-2 text-sm font-medium text-red-600 transition-colors animate-fade-in hover:bg-red-200 disabled:cursor-wait disabled:opacity-50 dark:bg-red-900/30 dark:text-red-400 dark:hover:bg-red-900/50"
              >
                {isProcessing ? (
                  <div className="w-4 h-4 border-2 border-red-600 border-t-transparent rounded-full animate-spin"></div>
                ) : (
                  <Trash2 size={16} />
                )}
                <span>{isProcessing ? 'Processing...' : `Delete (${selectedItems.size})`}</span>
              </button>
            )}
          </div>
          {/* Active Filters Display */}
          {(selectedCategory || selectedStatus || searchQuery) && (
            <div className="flex flex-wrap items-center gap-2 text-sm">
              <span className="text-slate-500 dark:text-gray-400">Filters:</span>
              {searchQuery && (
                <button
                  onClick={clearSearch}
                  className="flex items-center gap-1 px-2 py-0.5 bg-purple-100 text-purple-700 dark:bg-purple-900/30 dark:text-purple-300 rounded-full hover:bg-purple-200 dark:hover:bg-purple-900/50 transition-colors"
                >
                  <Search size={12} />
                  <span>Search: "{searchQuery}"</span>
                  <span className="font-bold">×</span>
                </button>
              )}
              {selectedCategory && (
                <button
                  onClick={() => setSelectedCategory(null)}
                  className="flex items-center gap-1 px-2 py-0.5 bg-blue-100 text-blue-700 dark:bg-admin-hover-strong/30 dark:text-blue-300 rounded-full hover:bg-blue-200 dark:hover:bg-admin-hover-strong/50 transition-colors"
                >
                  <span>Cat: {selectedCategory}</span>
                  <span className="font-bold">×</span>
                </button>
              )}
              {selectedStatus && (
                <button
                  onClick={() => setSelectedStatus(null)}
                  className="flex items-center gap-1 px-2 py-0.5 bg-amber-100 text-amber-700 dark:bg-amber-900/30 dark:text-amber-300 rounded-full hover:bg-amber-200 dark:hover:bg-amber-900/50 transition-colors"
                >
                  <span>Status: {getPostStatusLabel(selectedStatus)}</span>
                  <span className="font-bold">×</span>
                </button>
              )}
              <button
                onClick={clearFilters}
                className="text-slate-400 hover:text-slate-600 dark:hover:text-slate-300 underline text-xs dark:text-gray-400"
              >
                Clear All
              </button>
            </div>
          )}
        </div>
        <button
          type="button"
          onClick={() => onEdit(null, type === 'page')}
          className="flex min-h-11 w-full items-center justify-center gap-2 rounded-lg bg-blue-600 px-4 py-2 text-white shadow-lg shadow-blue-500/30 transition-colors hover:bg-blue-700 sm:w-auto dark:bg-admin-hover dark:shadow-none dark:hover:bg-admin-hover-strong"
        >
          <Plus size={18} />
          <span>Add New</span>
        </button>
      </div>

      {(type === 'post' || type === 'page') && (
        <form onSubmit={handleSearch} className="flex flex-wrap gap-2">
          <div className="relative min-w-52 flex-1 max-w-md">
            <Search
              size={16}
              className="absolute left-3 top-1/2 -translate-y-1/2 text-slate-400 dark:text-gray-400"
            />
            <input
              id="contentmanager-318"
              name="contentmanager318"
              aria-label={type === 'post' ? 'Search articles' : 'Search pages'}
              type="text"
              value={searchInput}
              maxLength={PUBLIC_SEARCH_MAX_LENGTH}
              onChange={(e) => setSearchInput(normalizePublicSearchInput(e.target.value))}
              placeholder={type === 'post' ? 'Search articles...' : 'Search pages...'}
              className="w-full pl-9 pr-4 py-2 text-sm bg-white dark:bg-admin-panel border border-slate-200 dark:border-admin-border rounded-lg focus:outline-hidden focus:ring-2 focus:ring-primary-500/20 focus:border-primary-500 text-slate-900 dark:text-white placeholder-slate-400"
            />
            {searchInput.length >= PUBLIC_SEARCH_MAX_LENGTH && (
              <p className="mt-1 text-xs font-medium text-amber-600 dark:text-amber-400">
                Search is limited to {PUBLIC_SEARCH_MAX_LENGTH} characters.
              </p>
            )}
          </div>
          <button
            type="submit"
            className="min-h-11 px-4 py-2 text-sm bg-slate-100 dark:bg-admin-hover text-slate-700 dark:text-slate-300 rounded-lg hover:bg-slate-200 dark:hover:bg-admin-hover-strong transition-colors"
          >
            Search
          </button>
          {searchQuery && (
            <button
              type="button"
              onClick={clearSearch}
              className="min-h-11 px-3 py-2 text-sm text-slate-500 hover:text-slate-700 dark:hover:text-slate-300 dark:text-gray-400"
            >
              Clear
            </button>
          )}
        </form>
      )}

      {type === 'post' && (
        <div className="flex flex-wrap gap-2" aria-label="Filter articles by status">
          {postStatusFilters.map((filter) => {
            const isActive = selectedStatus === filter.value;
            return (
              <button
                key={filter.value || 'all'}
                type="button"
                onClick={() => setSelectedStatus(filter.value)}
                aria-pressed={isActive}
                className={`min-h-10 rounded-lg border px-3 py-2 text-sm font-medium transition-colors ${
                  isActive
                    ? 'border-blue-600 bg-blue-600 text-white dark:border-gray-400 dark:bg-admin-hover'
                    : 'border-slate-200 bg-white text-slate-600 hover:border-blue-300 hover:text-blue-600 dark:border-admin-border dark:bg-admin-panel dark:text-slate-300 dark:hover:border-admin-border dark:hover:text-white'
                }`}
              >
                {filter.label}
              </button>
            );
          })}
        </div>
      )}

      {loading && pageItems.length === 0 ? (
        <div className="flex items-center justify-center py-12">
          <div className="w-8 h-8 border-3 border-primary-600 border-t-transparent rounded-full animate-spin"></div>
          <span className="ml-3 text-sm text-slate-500 dark:text-gray-400">Loading...</span>
        </div>
      ) : (
        <>
          <div
            className={`overflow-hidden rounded-xl border border-slate-200 bg-white shadow-xs dark:border-admin-border dark:bg-admin-panel ${type === 'post' ? '@min-[70rem]:hidden' : '@min-[56.25rem]:hidden'}`}
          >
            {pageItems.length === 0 ? (
              <div className="px-4 py-12 text-center text-slate-500 dark:text-gray-400">
                {emptyMessage}
              </div>
            ) : (
              <div className="divide-y divide-slate-100 dark:divide-admin-border">
                {pageItems.map((item) => {
                  const isPost = type === 'post';
                  const itemPost = item as Post;
                  const isInNavigation = navigation.some(
                    (navItem) => navItem.url === `page:${item.id}`
                  );
                  return (
                    <article
                      key={item.id}
                      className={`space-y-3 p-4 transition-colors ${
                        selectedItems.has(item.id) ? 'bg-primary-50 dark:bg-primary-900/10' : ''
                      }`}
                    >
                      <div className="flex items-start gap-3">
                        {canDeleteItem(item) && (
                          <button
                            type="button"
                            onClick={() => toggleSelect(item.id)}
                            className="flex h-11 w-11 shrink-0 items-center justify-center rounded-lg text-slate-400 hover:bg-slate-100 hover:text-slate-600 dark:hover:bg-admin-hover dark:hover:text-slate-200 dark:text-gray-400"
                            aria-label={`${selectedItems.has(item.id) ? 'Deselect' : 'Select'} ${item.title}`}
                          >
                            {selectedItems.has(item.id) ? (
                              <CheckSquare size={20} className="text-primary-600" />
                            ) : (
                              <Square size={20} />
                            )}
                          </button>
                        )}
                        <div className="min-w-0 flex-1">
                          <h3 className="font-semibold leading-snug text-slate-900 dark:text-white">
                            {decodeEntities(item.title)}
                          </h3>
                          <div className="mt-2 flex flex-wrap items-center gap-2">
                            <span
                              className={`inline-flex rounded-full px-2.5 py-1 text-xs font-medium ${
                                isPost
                                  ? getPostStatusClassName(itemPost.status)
                                  : item.status === 'published'
                                    ? 'bg-green-100 text-green-800 dark:bg-green-900/30 dark:text-green-400'
                                    : 'bg-amber-100 text-amber-800 dark:bg-amber-900/30 dark:text-amber-400'
                              }`}
                            >
                              {isPost
                                ? getPostStatusLabel(itemPost.status)
                                : item.status === 'published'
                                  ? 'Published'
                                  : item.status === 'scheduled'
                                    ? 'Scheduled'
                                    : 'Draft'}
                            </span>
                            {isPost && itemPost.category && (
                              <button
                                type="button"
                                onClick={() => setSelectedCategory(itemPost.category)}
                                className="min-h-8 rounded-full bg-blue-50 px-2.5 py-1 text-xs font-medium text-blue-700 dark:bg-admin-hover-strong/30 dark:text-blue-300"
                              >
                                {itemPost.category}
                              </button>
                            )}
                          </div>
                        </div>
                      </div>

                      <dl className="grid grid-cols-2 gap-3 rounded-lg bg-slate-50 p-3 text-xs dark:bg-admin-canvas">
                        <div className="min-w-0">
                          <dt className="text-slate-400 dark:text-gray-400">Author</dt>
                          <dd className="truncate font-medium text-slate-700 dark:text-slate-200">
                            {getAuthorName(item) || '-'}
                          </dd>
                        </div>
                        <div className="min-w-0">
                          <dt className="text-slate-400 dark:text-gray-400">Created</dt>
                          <dd className="font-medium text-slate-700 dark:text-slate-200">
                            {formatCompactDate(item.createdAt || item.created_at)}
                          </dd>
                        </div>
                        {isPost && ['published', 'scheduled', 'archived'].includes(item.status) && (
                          <div className="col-span-2 min-w-0">
                            <dt className="text-slate-400 dark:text-gray-400">Publish at</dt>
                            <dd className="font-medium text-slate-700 dark:text-slate-200">
                              {formatDateTime(getPublishDateTime(itemPost))}
                            </dd>
                          </div>
                        )}
                      </dl>

                      <div className="mx-auto w-full max-w-90 space-y-2 border-t border-slate-100 pt-3 dark:border-admin-border">
                        {type === 'page' && onToggleNav && (
                          <button
                            type="button"
                            onClick={() => onToggleNav(item.id, item.title)}
                            aria-label={`${isInNavigation ? 'Remove from navigation' : 'Add to navigation'}: ${decodeEntities(item.title)}`}
                            aria-pressed={isInNavigation}
                            title={isInNavigation ? 'Remove from navigation' : 'Add to navigation'}
                            className="inline-flex min-h-11 w-full items-center justify-center whitespace-nowrap rounded-lg border border-slate-200 px-3 py-2 text-sm font-medium transition-colors hover:bg-slate-50 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary-500 dark:border-admin-border dark:hover:bg-admin-hover"
                          >
                            {isInNavigation ? 'Remove Nav' : 'Add to Nav'}
                          </button>
                        )}
                        <div className="grid auto-cols-fr grid-flow-col items-center gap-2">
                          <button
                            type="button"
                            onClick={() => onEdit(item.id, type === 'page')}
                            aria-label={`${writerView && item.status !== 'draft' ? 'View' : 'Edit'} ${type}: ${decodeEntities(item.title)}`}
                            title={
                              writerView && item.status !== 'draft' ? 'View in editor' : 'Edit'
                            }
                            className="inline-flex h-11 w-full min-w-0 items-center justify-center gap-1.5 rounded-lg bg-primary-600 px-2 text-sm font-semibold text-white transition-colors hover:bg-primary-700 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary-500"
                          >
                            {writerView && item.status !== 'draft' ? (
                              <Eye size={18} aria-hidden="true" />
                            ) : (
                              <SquarePen size={18} aria-hidden="true" />
                            )}
                            <span>{writerView && item.status !== 'draft' ? 'View' : 'Edit'}</span>
                          </button>
                          {onDelete && canDeleteItem(item) && (
                            <button
                              type="button"
                              onClick={() => openDeletePreview([item])}
                              aria-label={`Delete ${type}: ${decodeEntities(item.title)}`}
                              title="Delete"
                              className="admin-action-delete inline-flex h-11 w-full min-w-0 items-center justify-center gap-1.5 rounded-lg border border-red-100 bg-red-50 px-2 text-sm font-semibold text-red-600 transition-colors hover:bg-red-100 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-red-500 dark:border-red-400/20 dark:bg-red-900/20 dark:text-red-400 dark:hover:bg-red-900/30"
                            >
                              <Trash2 size={18} aria-hidden="true" />
                              <span>Delete</span>
                            </button>
                          )}
                          {renderLiveLink(item)}
                        </div>
                      </div>
                    </article>
                  );
                })}
              </div>
            )}
          </div>

          <div
            className={`hidden overflow-x-auto rounded-xl border border-slate-200 bg-white shadow-xs dark:border-admin-border dark:bg-admin-panel ${type === 'post' ? '@min-[70rem]:block' : '@min-[56.25rem]:block'}`}
          >
            <table
              className={`w-full ${
                type === 'post' ? 'min-w-280' : 'min-w-225'
              } table-fixed text-left border-collapse`}
            >
              <colgroup>
                <col className="w-12" />
                <col />
                {type === 'post' && <col className="w-28" />}
                <col className="w-24" />
                <col className="w-24" />
                <col className="w-28" />
                {type === 'post' && <col className="w-36" />}
                <col className={type === 'post' ? 'w-56' : 'w-80'} />
              </colgroup>
              <thead>
                <tr className="bg-slate-50 dark:bg-admin-canvas/50 border-b border-slate-200 dark:border-admin-border text-xs uppercase text-slate-500 font-medium dark:text-gray-400">
                  <th className="px-4 py-4 w-12">
                    <button
                      type="button"
                      aria-label="Select all deletable items on this page"
                      onClick={toggleSelectAll}
                      className="flex items-center text-slate-400 hover:text-slate-600 dark:hover:text-slate-200 dark:text-gray-400"
                    >
                      {selectableItems.length > 0 &&
                      selectedItems.size === selectableItems.length ? (
                        <CheckSquare size={18} className="text-primary-600" />
                      ) : (
                        <Square size={18} />
                      )}
                    </button>
                  </th>
                  <th className="px-4 py-4 pr-8">Title</th>
                  {type === 'post' && <th className="px-4 py-4">Category</th>}
                  <th className="px-4 py-4">Author</th>
                  <th className="px-4 py-4">Status</th>
                  <th className="px-4 py-4">Created</th>
                  {type === 'post' && <th className="px-4 py-4">Publish At</th>}
                  <th className="px-4 py-4 text-right">Actions</th>
                </tr>
              </thead>
              <tbody className="divide-y divide-slate-100 dark:divide-admin-border">
                {pageItems.length === 0 ? (
                  <tr>
                    <td
                      colSpan={type === 'post' ? 8 : 6}
                      className="px-4 py-12 text-center text-slate-500 dark:text-gray-400"
                    >
                      {searchQuery
                        ? `No results found for "${searchQuery}"`
                        : `No ${type === 'post' ? 'articles' : 'pages'} found.`}
                    </td>
                  </tr>
                ) : (
                  pageItems.map((item) => (
                    <tr
                      key={item.id}
                      className={`hover:bg-(--admin-table-row-hover) dark:hover:bg-admin-hover/50 transition-colors ${selectedItems.has(item.id) ? 'bg-primary-50 dark:bg-primary-900/10' : ''}`}
                    >
                      <td className="px-4 py-4">
                        {canDeleteItem(item) && (
                          <button
                            onClick={() => toggleSelect(item.id)}
                            className="flex items-center text-slate-400 hover:text-slate-600 dark:hover:text-slate-200 dark:text-gray-400"
                            aria-label={`${selectedItems.has(item.id) ? 'Deselect' : 'Select'} ${item.title}`}
                          >
                            {selectedItems.has(item.id) ? (
                              <CheckSquare size={18} className="text-primary-600" />
                            ) : (
                              <Square size={18} />
                            )}
                          </button>
                        )}
                      </td>
                      <td className="px-4 py-4 pr-8 min-w-0">
                        <p className="font-semibold text-slate-900 dark:text-white truncate max-w-full leading-snug">
                          {decodeEntities(item.title)}
                        </p>
                        <p className="text-xs text-slate-500 dark:text-gray-400 truncate max-w-full mt-1">
                          {decodeEntities('excerpt' in item ? item.excerpt || '' : '')}
                        </p>
                      </td>
                      {type === 'post' && (
                        <td className="px-4 py-4 text-sm text-slate-600 dark:text-gray-400">
                          {'category' in item && item.category && (
                            <button
                              onClick={() => setSelectedCategory(item.category as string)}
                              className="max-w-full truncate hover:text-primary-500 hover:underline decoration-dashed underline-offset-4"
                              title={`Filter by category: ${item.category}`}
                              aria-label={`Filter by category: ${item.category}`}
                            >
                              {item.category}
                            </button>
                          )}
                        </td>
                      )}
                      <td className="px-4 py-4 text-sm text-slate-600 dark:text-gray-400">
                        <span
                          className="block max-w-full truncate"
                          title={getAuthorName(item) || '-'}
                        >
                          {getAuthorName(item) || '-'}
                        </span>
                      </td>
                      <td className="px-4 py-4">
                        {type === 'post' ? (
                          <button
                            onClick={() => setSelectedStatus(item.status)}
                            title="Filter by this status"
                            className={`inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-medium transition-transform hover:scale-105 ${getPostStatusClassName(
                              item.status as PostStatus
                            )}`}
                          >
                            {getPostStatusLabel(item.status as PostStatus)}
                          </button>
                        ) : (
                          <span
                            className={`inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-medium ${
                              item.status === 'published'
                                ? 'bg-green-100 text-green-800 dark:bg-green-900/30 dark:text-green-400'
                                : 'bg-amber-100 text-amber-800 dark:bg-amber-900/30 dark:text-amber-400'
                            }`}
                          >
                            {item.status === 'published'
                              ? 'Published'
                              : item.status === 'scheduled'
                                ? 'Scheduled'
                                : 'Draft'}
                          </span>
                        )}
                      </td>
                      <td className="px-4 py-4 text-sm text-slate-500 dark:text-gray-400 whitespace-nowrap">
                        <div>{formatCreatedDateTime(item.createdAt || item.created_at)}</div>
                        {hasBeenEdited(item) && (
                          <div
                            className="mt-1 block max-w-full truncate text-xs text-slate-400 dark:text-gray-400"
                            title={`Last edited ${formatDateTime(item.updatedAt || item.updated_at)}`}
                            aria-label={`Last edited ${formatDateTime(item.updatedAt || item.updated_at)}`}
                          >
                            Edited {formatCompactDate(item.updatedAt || item.updated_at)}
                          </div>
                        )}
                      </td>
                      {type === 'post' && (
                        <td className="px-4 py-4 text-sm text-slate-500 dark:text-gray-400 whitespace-nowrap">
                          {item.status === 'draft' || item.status === 'pending_review'
                            ? '-'
                            : (() => {
                                const publishDateTime = getPublishDateTime(item as Post);
                                const publishParts = formatCompactDateTime(publishDateTime);
                                return (
                                  <span
                                    className="block leading-5"
                                    title={`Publish at ${formatDateTime(publishDateTime)}`}
                                    aria-label={`Publish at ${formatDateTime(publishDateTime)}`}
                                  >
                                    <span className="block">{publishParts.date}</span>
                                    <span className="block tabular-nums">{publishParts.time}</span>
                                  </span>
                                );
                              })()}
                        </td>
                      )}
                      <td className="px-4 py-4 text-right">
                        <div className="flex items-center justify-end whitespace-nowrap">
                          <div className="flex items-center gap-1">
                            <button
                              type="button"
                              onClick={() => onEdit(item.id, type === 'page')}
                              aria-label={`${writerView && item.status !== 'draft' ? 'View' : 'Edit'} ${type}: ${decodeEntities(item.title)}`}
                              title={
                                writerView && item.status !== 'draft' ? 'View in editor' : 'Edit'
                              }
                              className="admin-action-edit inline-flex h-11 w-11 shrink-0 items-center justify-center rounded-lg text-primary-600 transition-colors hover:bg-primary-50 hover:text-primary-800 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary-500 dark:text-primary-400 dark:hover:bg-admin-hover"
                            >
                              {writerView && item.status !== 'draft' ? (
                                <Eye size={18} aria-hidden="true" />
                              ) : (
                                <SquarePen size={18} aria-hidden="true" />
                              )}
                            </button>
                            {type === 'page' && onToggleNav && (
                              <button
                                onClick={() => onToggleNav(item.id, item.title)}
                                type="button"
                                className="min-h-11 text-sm px-3 py-1 rounded-lg border border-slate-200 dark:border-admin-border hover:bg-slate-50 dark:hover:bg-admin-hover"
                              >
                                {navigation &&
                                navigation.find((n: NavItem) => n.url === `page:${item.id}`)
                                  ? 'Remove Nav'
                                  : 'Add to Nav'}
                              </button>
                            )}
                          </div>
                          {onDelete && canDeleteItem(item) && (
                            <div className="ml-3 border-l border-slate-200 pl-3 dark:border-admin-border">
                              <button
                                type="button"
                                onClick={() => openDeletePreview([item])}
                                aria-label={`Delete ${type}: ${decodeEntities(item.title)}`}
                                title="Delete"
                                className="admin-action-delete inline-flex h-11 w-11 shrink-0 items-center justify-center rounded-lg text-red-600 transition-colors hover:bg-red-50 hover:text-red-800 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-red-500 dark:text-red-400 dark:hover:bg-red-900/20"
                              >
                                <Trash2 size={18} aria-hidden="true" />
                              </button>
                            </div>
                          )}
                          {renderLiveLink(item, true)}
                        </div>
                      </td>
                    </tr>
                  ))
                )}
              </tbody>
            </table>
          </div>

          {/* Pagination Controls */}
          {meta.totalPages > 1 && (
            <SmartPagination
              currentPage={currentPage}
              totalPages={meta.totalPages}
              onPageChange={handlePageChange}
              itemsPerPage={itemsPerPage}
              totalItems={meta.total}
            />
          )}
        </>
      )}
      <AdminModal
        isOpen={deletePreview !== null && deletePreview.type === type}
        onClose={closeDeletePreview}
        closeOnBackdrop={!isProcessing}
        closeOnEscape={!isProcessing}
        ariaLabel="Review content deletion"
        className="w-full max-w-xl overflow-hidden rounded-2xl border border-slate-200 bg-white text-slate-800 shadow-xl dark:border-admin-border dark:bg-admin-panel dark:text-slate-100"
      >
        <div className="border-b border-slate-200 px-5 py-4 dark:border-admin-border">
          <h2 className="flex items-center gap-2 text-lg font-bold">
            <Trash2 size={20} className="text-red-600 dark:text-red-400" aria-hidden="true" />
            Review deletion
          </h2>
          <p className="mt-1 text-sm text-slate-600 dark:text-slate-300">
            {deletePreview?.items.length} {type}
            {deletePreview?.items.length === 1 ? '' : 's'} selected. Check the details before
            continuing.
          </p>
        </div>
        <div className="max-h-[55dvh] space-y-3 overflow-y-auto p-5">
          {deleteError && (
            <p
              role="alert"
              className="rounded-lg bg-red-50 p-3 text-sm text-red-800 dark:bg-red-950 dark:text-red-200"
            >
              {deleteError}
            </p>
          )}
          {deletePreview?.items.map((item) => (
            <article
              key={item.id}
              className="min-w-0 rounded-xl border border-slate-200 p-4 dark:border-admin-border"
            >
              <div className="mb-2 flex flex-wrap items-center gap-2 text-xs">
                <span className="font-mono text-slate-500 dark:text-gray-400">#{item.id}</span>
                <span className={`rounded-full px-2 py-0.5 ${getPostStatusClassName(item.status)}`}>
                  {getPostStatusLabel(item.status)}
                </span>
              </div>
              <h3 className="wrap-anywhere font-semibold">
                {decodeEntities(item.title) || 'Untitled'}
              </h3>
              {item.excerpt && (
                <p className="mt-2 line-clamp-3 wrap-anywhere whitespace-pre-line text-sm text-slate-600 dark:text-slate-300">
                  {decodeEntities(item.excerpt)}
                </p>
              )}
              <p className="mt-2 wrap-anywhere text-xs text-slate-500 dark:text-gray-400">
                {getAuthorName(item) && `${getAuthorName(item)} · `}
                {item.slug ? `Slug: ${item.slug}` : 'No slug'}
              </p>
            </article>
          ))}
        </div>
        <div className="border-t border-slate-200 p-5 dark:border-admin-border">
          <p className="mb-4 text-sm text-red-700 dark:text-red-300">
            Deletion is permanent. There is no Trash or Undo. Uploaded media files are not deleted.
          </p>
          <div className="flex flex-wrap justify-end gap-3">
            <button
              type="button"
              disabled={isProcessing}
              onClick={closeDeletePreview}
              className="min-h-11 rounded-lg border border-slate-300 px-4 py-2 text-sm font-semibold hover:bg-slate-100 disabled:opacity-50 dark:border-admin-border dark:hover:bg-admin-hover"
            >
              Cancel
            </button>
            <button
              type="button"
              disabled={isProcessing}
              onClick={() => void confirmDelete()}
              className="min-h-11 rounded-lg bg-red-600 px-4 py-2 text-sm font-semibold text-white hover:bg-red-700 disabled:opacity-50"
            >
              {isProcessing ? 'Deleting...' : 'Delete permanently'}
            </button>
          </div>
        </div>
      </AdminModal>
    </div>
  );
};

export default ContentManager;
