import React, { useCallback, useEffect, useLayoutEffect, useReducer, useRef } from 'react';
import Gravatar from '../../../../components/Gravatar';
import { SafeImage } from '../../../../components/SafeImage';
import { Comment, Post, SiteSettings } from '../../../../types';
import { getPermalink, normalizeSiteUrl } from '../../../../utils/siteUtils';
import { API } from '../../../../config/site.config';
import { vonFetch } from '../../../../utils/api';
import {
  AlertTriangle,
  Check,
  ExternalLink,
  Loader2,
  MessageSquare,
  Search,
  Trash2,
} from 'lucide-react';
import SmartPagination from '../../../../components/SmartPagination';
import AdminModal from '../../../../components/admin/AdminModal';

interface DiscussionManagerProps {
  comments: Comment[];
  posts: Post[];
  settings: SiteSettings;
  onUpdateCommentStatus: (
    commentId: string,
    status: 'approved' | 'pending' | 'spam'
  ) => Promise<boolean> | boolean;
  onDeleteComment: (commentId: string) => void;
}

interface FetchMeta {
  page: number;
  limit: number;
  total: number;
  totalPages: number;
  hasMore: boolean;
}

type ModerationTab = 'pending' | 'spam' | 'approved';

interface DiscussionState {
  activeTab: ModerationTab;
  pageItems: Comment[];
  meta: FetchMeta | null;
  counts: Record<ModerationTab, number>;
  loading: boolean;
  pageError: boolean;
  currentPage: number;
  searchQuery: string;
  searchInput: string;
  isDeleting: string | null;
  updatingStatusId: string | null;
  deleteConfirmComment: Comment | null;
}

type DiscussionAction =
  | { type: 'setTab'; tab: ModerationTab }
  | { type: 'setCounts'; counts: Record<ModerationTab, number> }
  | { type: 'loadPage'; page: number }
  | { type: 'setPage'; pageItems: Comment[]; meta: FetchMeta; currentPage: number }
  | { type: 'failPage' }
  | { type: 'setSearchInput'; searchInput: string }
  | { type: 'setSearchQuery'; searchQuery: string }
  | { type: 'clearSearch' }
  | { type: 'setDeleting'; commentId: string | null }
  | { type: 'setUpdatingStatus'; commentId: string | null }
  | { type: 'setDeleteConfirm'; comment: Comment | null };

const itemsPerPage = 20;

const emptyMeta: FetchMeta = {
  page: 1,
  limit: itemsPerPage,
  total: 0,
  totalPages: 1,
  hasMore: false,
};

const emptyCounts: Record<ModerationTab, number> = {
  pending: 0,
  approved: 0,
  spam: 0,
};

const initialState: DiscussionState = {
  activeTab: 'pending',
  pageItems: [],
  meta: null,
  counts: emptyCounts,
  loading: true,
  pageError: false,
  currentPage: 1,
  searchQuery: '',
  searchInput: '',
  isDeleting: null,
  updatingStatusId: null,
  deleteConfirmComment: null,
};

const getCommentStatus = (comment: Comment): ModerationTab => {
  if (comment.status === 'pending' || comment.status === 'spam' || comment.status === 'approved') {
    return comment.status;
  }

  return 'approved';
};

const getStatusLabel = (status: ModerationTab) => {
  if (status === 'pending') return 'Pending';
  if (status === 'spam') return 'Spam';
  return 'Approved';
};

const getStatusBadgeClass = (status: ModerationTab) => {
  if (status === 'pending') {
    return 'bg-amber-100 text-amber-700 dark:bg-amber-900/30 dark:text-amber-300';
  }

  if (status === 'spam') {
    return 'bg-slate-200 text-slate-700 dark:bg-admin-hover dark:text-slate-200';
  }

  return 'bg-green-100 text-green-700 dark:bg-green-900/30 dark:text-green-300';
};

const getActiveTabLabel = (activeTab: ModerationTab) =>
  activeTab === 'pending'
    ? 'Pending Approval'
    : activeTab === 'approved'
      ? 'Approved'
      : 'Spam / Banned';

const discussionReducer = (state: DiscussionState, action: DiscussionAction): DiscussionState => {
  switch (action.type) {
    case 'setTab':
      return state.activeTab === action.tab
        ? state
        : {
            ...state,
            activeTab: action.tab,
            meta: null,
            currentPage: 1,
            loading: true,
            pageError: false,
          };
    case 'setCounts':
      return { ...state, counts: action.counts };
    case 'loadPage':
      return { ...state, currentPage: action.page, loading: true, pageError: false };
    case 'setPage':
      return {
        ...state,
        pageItems: action.pageItems,
        meta: action.meta,
        currentPage: action.currentPage,
        loading: false,
      };
    case 'failPage':
      return { ...state, loading: false, pageError: true };
    case 'setSearchInput':
      return { ...state, searchInput: action.searchInput };
    case 'setSearchQuery':
      return state.searchQuery === action.searchQuery
        ? state
        : {
            ...state,
            searchQuery: action.searchQuery,
            meta: null,
            currentPage: 1,
            loading: true,
            pageError: false,
          };
    case 'clearSearch':
      return state.searchQuery
        ? {
            ...state,
            searchInput: '',
            searchQuery: '',
            meta: null,
            currentPage: 1,
            loading: true,
            pageError: false,
          }
        : { ...state, searchInput: '' };
    case 'setDeleting':
      return { ...state, isDeleting: action.commentId };
    case 'setUpdatingStatus':
      return { ...state, updatingStatusId: action.commentId };
    case 'setDeleteConfirm':
      return { ...state, deleteConfirmComment: action.comment };
    default:
      return state;
  }
};

interface HeaderProps {
  searchQuery: string;
  summary: string | null;
  onClearSearch: () => void;
}

const DiscussionHeader: React.FC<HeaderProps> = ({ searchQuery, summary, onClearSearch }) => (
  <div className="flex items-center justify-between">
    <div className="flex flex-col gap-2">
      <div>
        <h2 className="text-2xl font-bold text-slate-800 dark:text-white">Discussion Moderation</h2>
        {summary && <p className="text-sm text-slate-500">{summary}</p>}
      </div>
      {searchQuery && (
        <div className="flex items-center gap-2 text-sm">
          <span className="text-slate-500 dark:text-slate-400">Filters:</span>
          <button
            onClick={onClearSearch}
            className="flex items-center gap-1 rounded-full bg-purple-100 px-2 py-0.5 text-purple-700 transition-colors hover:bg-purple-200 dark:bg-purple-900/30 dark:text-purple-300 dark:hover:bg-purple-900/50"
          >
            <Search size={12} />
            <span>Search: "{searchQuery}"</span>
            <span className="font-bold">x</span>
          </button>
        </div>
      )}
    </div>
  </div>
);

interface SearchBarProps {
  searchInput: string;
  searchQuery: string;
  onSearchInputChange: (value: string) => void;
  onClearSearch: () => void;
}

const DiscussionSearchBar: React.FC<SearchBarProps> = ({
  searchInput,
  searchQuery,
  onSearchInputChange,
  onClearSearch,
}) => (
  <div className="flex gap-2">
    <div className="relative max-w-md flex-1">
      <Search size={16} className="absolute left-3 top-1/2 -translate-y-1/2 text-slate-400" />
      <input
        id="discussionmanager-293"
        name="discussionmanager293"
        aria-label="Search comments"
        type="text"
        value={searchInput}
        onChange={(e) => onSearchInputChange(e.target.value)}
        placeholder="Search comments across all statuses..."
        className="w-full rounded-lg border border-slate-200 bg-white py-2 pl-9 pr-4 text-sm text-slate-900 placeholder-slate-400 focus:border-primary-500 focus:outline-hidden focus:ring-2 focus:ring-primary-500/20 dark:border-admin-border dark:bg-admin-panel dark:text-white"
      />
    </div>
    {(searchInput || searchQuery) && (
      <button
        type="button"
        onClick={onClearSearch}
        className="px-3 py-2 text-sm text-slate-500 hover:text-slate-700 dark:hover:text-slate-300"
      >
        Clear
      </button>
    )}
  </div>
);

interface TabsProps {
  activeTab: ModerationTab;
  counts: Record<ModerationTab, number>;
  isSearchMode: boolean;
  onTabChange: (tab: ModerationTab) => void;
}

const DiscussionTabs: React.FC<TabsProps> = ({ activeTab, counts, isSearchMode, onTabChange }) => {
  const tabs: Array<{ id: ModerationTab; label: string; countClass: string }> = [
    {
      id: 'pending',
      label: 'Pending Approval',
      countClass: 'bg-amber-100 text-amber-600 dark:bg-amber-900/30',
    },
    {
      id: 'approved',
      label: 'Approved',
      countClass: 'bg-green-100 text-green-600 dark:bg-green-900/30',
    },
    {
      id: 'spam',
      label: 'Spam / Banned',
      countClass: 'bg-slate-100 text-slate-500 dark:bg-admin-hover',
    },
  ];

  return (
    <div className="flex overflow-x-auto border-b border-slate-200 dark:border-admin-border">
      {tabs.map((tab) => (
        <button
          key={tab.id}
          onClick={() => {
            if (!isSearchMode) onTabChange(tab.id);
          }}
          disabled={isSearchMode}
          className={`flex min-h-11 shrink-0 items-center gap-2 whitespace-nowrap border-b-2 px-4 py-3 text-sm font-medium transition-colors sm:px-6 ${isSearchMode ? 'cursor-default border-transparent text-slate-500' : activeTab === tab.id ? 'border-primary-600 text-primary-600' : 'border-transparent text-slate-500 hover:text-slate-700'}`}
        >
          {tab.label}
          {!isSearchMode && counts[tab.id] > 0 && (
            <span className={`rounded-full px-2 py-0.5 text-[10px] font-bold ${tab.countClass}`}>
              {counts[tab.id]}
            </span>
          )}
        </button>
      ))}
    </div>
  );
};

interface CommentRowProps {
  comment: Comment;
  settings: SiteSettings;
  isDeleting: string | null;
  updatingStatusId: string | null;
  getPostTitle: (postId: string) => string;
  onStatusChange: (commentId: string, status: ModerationTab) => void;
  onDeleteClick: (comment: Comment) => void;
}

const CommentRow: React.FC<CommentRowProps> = ({
  comment,
  settings,
  isDeleting,
  updatingStatusId,
  getPostTitle,
  onStatusChange,
  onDeleteClick,
}) => {
  const commentStatus = getCommentStatus(comment);
  const isUpdatingStatus = updatingStatusId === comment.id;
  const postTitle = comment.post?.title || getPostTitle(comment.postId);
  const postHref =
    comment.post?.isPublic === true ? normalizeSiteUrl(getPermalink(comment.post, settings)) : '#';

  return (
    <div className="flex gap-3 p-4 sm:gap-4 sm:p-6">
      <div className="shrink-0">
        <div className="flex h-10 w-10 items-center justify-center overflow-hidden rounded-full bg-slate-100 dark:bg-admin-hover">
          <SafeImage
            src={comment.userAvatar}
            alt={comment.username}
            className="h-full w-full object-cover"
            fallback={
              <Gravatar
                email={comment.username}
                alt={comment.username}
                md5={comment.emailHash}
                size={80}
                default="identicon"
                className="h-full w-full object-cover"
              />
            }
          />
        </div>
      </div>
      <div className="grow">
        <div className="mb-2 flex flex-col items-start justify-between gap-3 sm:flex-row sm:items-center sm:gap-4">
          <div className="flex flex-wrap items-center gap-2">
            <span className="font-bold text-slate-900 dark:text-white">{comment.username}</span>
            <span className="text-xs text-slate-500">
              {new Date(comment.createdAt).toLocaleDateString()}
            </span>
            <span
              className={`inline-flex items-center rounded-full px-2 py-0.5 text-[11px] font-semibold ${getStatusBadgeClass(commentStatus)}`}
            >
              {getStatusLabel(commentStatus)}
            </span>
          </div>
          <div className="flex flex-wrap items-center gap-2">
            {isUpdatingStatus ? (
              <span
                className="flex h-9 w-9 items-center justify-center text-primary-600"
                aria-label="Updating comment status"
                title="Updating status"
              >
                <Loader2 size={18} className="animate-spin" />
              </span>
            ) : commentStatus === 'pending' ? (
              <>
                <button
                  onClick={() => onStatusChange(comment.id, 'approved')}
                  className="rounded-lg p-2 text-green-600 transition-colors hover:bg-green-50"
                  title="Approve"
                >
                  <Check size={18} />
                </button>
                <button
                  onClick={() => onStatusChange(comment.id, 'spam')}
                  className="rounded-lg p-2 text-amber-700 transition-colors hover:bg-amber-200 hover:text-amber-950 focus-visible:bg-amber-200 focus-visible:text-amber-950 dark:text-amber-400 dark:hover:bg-amber-900/40 dark:hover:text-amber-200 dark:focus-visible:bg-amber-900/40 dark:focus-visible:text-amber-200"
                  title="Mark as Spam"
                >
                  <AlertTriangle size={18} />
                </button>
              </>
            ) : commentStatus === 'approved' ? (
              <button
                onClick={() => onStatusChange(comment.id, 'spam')}
                className="rounded-lg p-2 text-amber-700 transition-colors hover:bg-amber-200 hover:text-amber-950 focus-visible:bg-amber-200 focus-visible:text-amber-950 dark:text-amber-400 dark:hover:bg-amber-900/40 dark:hover:text-amber-200 dark:focus-visible:bg-amber-900/40 dark:focus-visible:text-amber-200"
                title="Mark as Spam"
              >
                <AlertTriangle size={18} />
              </button>
            ) : (
              <button
                onClick={() => onStatusChange(comment.id, 'approved')}
                className="rounded-lg p-2 text-green-600 transition-colors hover:bg-green-50"
                title="Approve"
              >
                <Check size={18} />
              </button>
            )}
            <button
              onClick={() => onDeleteClick(comment)}
              disabled={isDeleting === comment.id}
              className={`admin-action-delete rounded-lg p-2 transition-colors ${isDeleting === comment.id ? 'cursor-wait opacity-50' : 'text-red-500 hover:bg-red-50'}`}
              title="Delete"
            >
              {isDeleting === comment.id ? (
                <Loader2 size={18} className="animate-spin" />
              ) : (
                <Trash2 size={18} />
              )}
            </button>
          </div>
        </div>
        <p className="text-slate-600 dark:text-slate-300">{comment.content}</p>
        <div className="mt-2 flex items-center gap-1 text-xs text-slate-400">
          <span>From:</span>
          {postHref !== '#' ? (
            <a
              href={postHref}
              target="_blank"
              rel="noopener noreferrer"
              aria-label={`View article: ${postTitle} (opens in a new tab)`}
              title="View article (opens in a new tab)"
              className="inline-flex min-h-8 min-w-0 items-center gap-1 rounded font-medium text-primary-600 hover:underline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary-500 dark:text-primary-400"
            >
              <span>{postTitle}</span>
              <ExternalLink size={12} aria-hidden="true" />
            </a>
          ) : (
            <span className="font-medium" title="Article is not publicly available">
              {postTitle}
            </span>
          )}
        </div>
      </div>
    </div>
  );
};

interface CommentsPanelProps {
  loading: boolean;
  pageError: boolean;
  settings: SiteSettings;
  pageItems: Comment[];
  currentPage: number;
  meta: FetchMeta;
  isDeleting: string | null;
  updatingStatusId: string | null;
  searchQuery: string;
  activeTabLabel: string;
  getPostTitle: (postId: string) => string;
  onPageChange: (page: number) => void;
  onRetry: () => void;
  onStatusChange: (commentId: string, status: ModerationTab) => void;
  onDeleteClick: (comment: Comment) => void;
}

const CommentsPanel: React.FC<CommentsPanelProps> = ({
  loading,
  pageError,
  settings,
  pageItems,
  currentPage,
  meta,
  isDeleting,
  updatingStatusId,
  searchQuery,
  activeTabLabel,
  getPostTitle,
  onPageChange,
  onRetry,
  onStatusChange,
  onDeleteClick,
}) => {
  if (pageError) {
    return (
      <div className="rounded-xl border border-slate-200 bg-white p-6 text-center dark:border-admin-border dark:bg-admin-panel">
        <p role="alert" className="text-sm text-slate-600 dark:text-slate-300">
          {searchQuery ? 'Could not load search results.' : 'Could not load comments.'}
        </p>
        <button
          type="button"
          onClick={onRetry}
          className="mt-3 min-h-11 rounded-lg border border-slate-200 px-3 text-sm font-medium dark:border-admin-border"
        >
          Try again
        </button>
      </div>
    );
  }

  if (loading) {
    return (
      <div className="flex items-center justify-center rounded-xl border border-slate-200 bg-white py-12 shadow-xs dark:border-admin-border dark:bg-admin-panel">
        <Loader2 size={20} className="animate-spin text-primary-600" />
        <span className="ml-3 text-sm text-slate-500 dark:text-slate-400">Loading...</span>
      </div>
    );
  }

  return (
    <div className="bg-white dark:bg-admin-panel rounded-xl shadow-xs border border-slate-200 dark:border-admin-border overflow-hidden">
      {pageItems.length > 0 ? (
        <>
          <div className="divide-y divide-slate-100 dark:divide-admin-border">
            {pageItems.map((comment) => (
              <CommentRow
                key={comment.id}
                comment={comment}
                settings={settings}
                isDeleting={isDeleting}
                updatingStatusId={updatingStatusId}
                getPostTitle={getPostTitle}
                onStatusChange={onStatusChange}
                onDeleteClick={onDeleteClick}
              />
            ))}
          </div>

          <div className="px-6 pb-6">
            <SmartPagination
              currentPage={currentPage}
              totalPages={meta.totalPages}
              onPageChange={onPageChange}
              itemsPerPage={itemsPerPage}
              totalItems={meta.total}
            />
          </div>
        </>
      ) : (
        <div className="p-12 text-center">
          <div className="mx-auto mb-4 flex h-16 w-16 items-center justify-center rounded-full bg-slate-100 dark:bg-admin-hover">
            <MessageSquare size={32} className="text-slate-400" />
          </div>
          <h3 className="mb-2 text-lg font-bold text-slate-900 dark:text-white">
            No comments found
          </h3>
          <p className="text-slate-500">
            {searchQuery
              ? 'No comments matched this search across Pending, Approved, or Spam.'
              : `There are no comments in ${activeTabLabel}.`}
          </p>
        </div>
      )}
    </div>
  );
};

interface DeleteModalProps {
  comment: Comment;
  getPostTitle: (postId: string) => string;
  onCancel: () => void;
  onConfirm: () => void;
}

const DeleteCommentModal: React.FC<DeleteModalProps> = ({
  comment,
  getPostTitle,
  onCancel,
  onConfirm,
}) => (
  <AdminModal isOpen onClose={onCancel} ariaLabel="Delete comment" className="w-full max-w-md">
    <div className="w-full rounded-2xl bg-white p-4 shadow-2xl dark:bg-admin-canvas sm:p-6">
      <div className="mb-4 flex items-start gap-3">
        <div className="rounded-full bg-red-100 p-2 text-red-600 dark:bg-red-900/30 dark:text-red-300">
          <AlertTriangle size={18} />
        </div>
        <div>
          <h3 className="text-lg font-semibold text-slate-900 dark:text-white">
            Delete this comment?
          </h3>
          <p className="mt-1 text-sm text-slate-500 dark:text-slate-400">
            This will permanently remove the comment from{' '}
            <span className="font-medium text-slate-700 dark:text-slate-200">
              {comment.username}
            </span>{' '}
            on{' '}
            <span className="font-medium">
              {comment.post?.title || getPostTitle(comment.postId)}
            </span>
            .
          </p>
        </div>
      </div>

      <div className="rounded-xl bg-slate-50 p-4 text-sm text-slate-600 dark:bg-admin-panel dark:text-slate-300">
        {comment.content}
      </div>

      <div className="mt-6 flex flex-col-reverse justify-end gap-3 sm:flex-row">
        <button
          type="button"
          onClick={onCancel}
          className="min-h-11 w-full rounded-lg px-4 py-2 text-sm text-slate-500 transition-colors hover:text-slate-700 dark:text-slate-400 dark:hover:text-slate-200 sm:w-auto"
        >
          Cancel
        </button>
        <button
          type="button"
          onClick={onConfirm}
          className="min-h-11 w-full rounded-lg bg-red-600 px-4 py-2 text-sm font-medium text-white transition-colors hover:bg-red-700 sm:w-auto"
        >
          Delete Comment
        </button>
      </div>
    </div>
  </AdminModal>
);

const DiscussionManager: React.FC<DiscussionManagerProps> = ({
  comments: _comments,
  posts,
  settings,
  onUpdateCommentStatus,
  onDeleteComment,
}) => {
  const [state, dispatch] = useReducer(discussionReducer, initialState);
  const commentsRequestId = useRef(0);
  const countsRequestId = useRef(0);
  const statusUpdateInFlight = useRef(false);
  const {
    activeTab,
    pageItems,
    meta,
    counts,
    loading,
    pageError,
    currentPage,
    searchQuery,
    searchInput,
    isDeleting,
    updatingStatusId,
    deleteConfirmComment,
  } = state;
  const isSearchMode = searchQuery !== '';

  const fetchCounts = useCallback(async () => {
    const requestId = ++countsRequestId.current;
    try {
      const tabs: ModerationTab[] = ['pending', 'approved', 'spam'];
      const entries = await Promise.all(
        tabs.map(async (status) => {
          const params = new URLSearchParams({
            flat: 'true',
            page: '1',
            limit: '1',
          });
          params.set('status', status);

          const res = await vonFetch(`${API.getComments}?${params.toString()}`);
          if (!res.ok) {
            throw new Error(`Failed to fetch ${status} count`);
          }

          const data = await res.json();
          return [status, Number(data?.meta?.total || 0)] as const;
        })
      );

      if (requestId === countsRequestId.current) {
        dispatch({
          type: 'setCounts',
          counts: entries.reduce(
            (acc, [status, total]) => {
              acc[status] = total;
              return acc;
            },
            { ...emptyCounts }
          ),
        });
      }
    } catch (error) {
      console.warn('Failed to fetch comment counts:', error);
    }
  }, []);

  const fetchCommentsPage = useCallback(
    async (page: number, filters?: { search?: string }) => {
      const requestId = ++commentsRequestId.current;
      dispatch({ type: 'loadPage', page });

      const params = new URLSearchParams({
        flat: 'true',
        page: String(page),
        limit: String(itemsPerPage),
      });
      if (!filters?.search) params.set('status', activeTab);
      if (filters?.search) params.set('search', filters.search);

      try {
        const res = await vonFetch(`${API.getComments}?${params.toString()}`);
        if (!res.ok) {
          throw new Error('Failed to fetch comments');
        }

        const data = await res.json();
        if (requestId !== commentsRequestId.current) return;
        const total: unknown = data?.meta?.total;
        if (
          data?.success !== true ||
          !Array.isArray(data.comments) ||
          typeof total !== 'number' ||
          !Number.isSafeInteger(total) ||
          total < 0
        ) {
          throw new Error('Invalid comments response');
        }

        const resolvedPage = Number(data?.meta?.page || page);
        dispatch({
          type: 'setPage',
          pageItems: data.comments,
          meta: {
            page: resolvedPage,
            limit: Number(data?.meta?.limit || itemsPerPage),
            total,
            totalPages: Math.max(1, Number(data?.meta?.totalPages || 1)),
            hasMore: Boolean(data?.meta?.hasMore),
          },
          currentPage: resolvedPage,
        });
      } catch (error) {
        if (requestId === commentsRequestId.current) {
          console.warn('Failed to fetch comments page:', error);
          dispatch({ type: 'failPage' });
        }
      }
    },
    [activeTab]
  );

  const refreshComments = useCallback(async () => {
    await Promise.all([
      searchQuery ? undefined : fetchCounts(),
      fetchCommentsPage(currentPage, { search: searchQuery || undefined }),
    ]);
  }, [currentPage, fetchCommentsPage, fetchCounts, searchQuery]);
  const latestRefreshComments = useRef(refreshComments);
  useLayoutEffect(() => {
    latestRefreshComments.current = refreshComments;
  }, [refreshComments]);

  useEffect(() => {
    const trimmedQuery = searchInput.trim();
    const timeoutId = window.setTimeout(() => {
      dispatch({ type: 'setSearchQuery', searchQuery: trimmedQuery });
    }, 250);

    return () => window.clearTimeout(timeoutId);
  }, [searchInput]);

  useEffect(() => {
    if (!searchQuery) void fetchCounts();
  }, [fetchCounts, searchQuery]);

  useEffect(() => {
    void fetchCommentsPage(1, { search: searchQuery || undefined });
  }, [activeTab, fetchCommentsPage, searchQuery]);

  useEffect(
    () => () => {
      commentsRequestId.current += 1;
      countsRequestId.current += 1;
    },
    []
  );

  const clearSearch = () => {
    dispatch({ type: 'clearSearch' });
  };

  const handlePageChange = (page: number) => {
    if (!meta || page < 1 || page > meta.totalPages) {
      return;
    }

    void fetchCommentsPage(page, { search: searchQuery || undefined });
  };

  const handleDelete = async (commentId: string) => {
    dispatch({ type: 'setDeleting', commentId });
    try {
      await Promise.resolve(onDeleteComment(commentId));
      await latestRefreshComments.current();
    } finally {
      dispatch({ type: 'setDeleting', commentId: null });
    }
  };

  const confirmDelete = async () => {
    if (!deleteConfirmComment) {
      return;
    }

    const commentId = deleteConfirmComment.id;
    dispatch({ type: 'setDeleteConfirm', comment: null });
    await handleDelete(commentId);
  };

  const handleStatusChange = async (commentId: string, status: ModerationTab) => {
    if (statusUpdateInFlight.current) {
      return;
    }

    statusUpdateInFlight.current = true;
    dispatch({ type: 'setUpdatingStatus', commentId });
    try {
      const success = await Promise.resolve(onUpdateCommentStatus(commentId, status));
      if (success) {
        await latestRefreshComments.current();
      }
    } finally {
      statusUpdateInFlight.current = false;
      dispatch({ type: 'setUpdatingStatus', commentId: null });
    }
  };

  const getPostTitle = (postId: string): string => {
    const post = posts.find((p) => p.id === postId || p.id === `post-${postId}`);
    return post?.title || `Post #${postId}`;
  };

  const searchTotal = meta?.total;
  const countSummary = isSearchMode
    ? pageError
      ? null
      : searchTotal === undefined
        ? 'Searching comments and discussions…'
        : `${searchTotal} ${searchTotal === 1 ? 'match' : 'matches'}`
    : `Manage user comments and discussions (${counts.pending + counts.approved + counts.spam} total).`;
  const activeTabLabel = getActiveTabLabel(activeTab);

  return (
    <div className="space-y-6">
      <DiscussionHeader
        searchQuery={searchQuery}
        summary={countSummary}
        onClearSearch={clearSearch}
      />

      <DiscussionSearchBar
        searchInput={searchInput}
        searchQuery={searchQuery}
        onSearchInputChange={(value) => dispatch({ type: 'setSearchInput', searchInput: value })}
        onClearSearch={clearSearch}
      />

      {isSearchMode && (
        <div className="rounded-lg border border-slate-200 bg-slate-50 px-4 py-3 text-sm text-slate-600 dark:border-admin-border dark:bg-admin-panel/60 dark:text-slate-300">
          Searching all statuses for{' '}
          <span className="font-semibold text-slate-900 dark:text-white">"{searchQuery}"</span>
        </div>
      )}

      <DiscussionTabs
        activeTab={activeTab}
        counts={counts}
        isSearchMode={isSearchMode}
        onTabChange={(tab) => dispatch({ type: 'setTab', tab })}
      />

      {isSearchMode && (
        <p className="text-sm text-slate-500 dark:text-slate-400">
          Search mode shows one combined result list. Clear the search to jump back into a single
          moderation queue.
        </p>
      )}

      <CommentsPanel
        settings={settings}
        loading={loading}
        pageError={pageError}
        pageItems={pageItems}
        currentPage={currentPage}
        meta={meta ?? emptyMeta}
        isDeleting={isDeleting}
        updatingStatusId={updatingStatusId}
        searchQuery={searchQuery}
        activeTabLabel={activeTabLabel}
        getPostTitle={getPostTitle}
        onPageChange={handlePageChange}
        onRetry={() => void fetchCommentsPage(currentPage, { search: searchQuery || undefined })}
        onStatusChange={(commentId, status) => void handleStatusChange(commentId, status)}
        onDeleteClick={(comment) => dispatch({ type: 'setDeleteConfirm', comment })}
      />

      {deleteConfirmComment && (
        <DeleteCommentModal
          comment={deleteConfirmComment}
          getPostTitle={getPostTitle}
          onCancel={() => dispatch({ type: 'setDeleteConfirm', comment: null })}
          onConfirm={() => void confirmDelete()}
        />
      )}
    </div>
  );
};

export default DiscussionManager;
