import { Post, Page, User, Comment, SiteSettings } from '../types';

export interface ThemeLayoutProps {
  posts: Post[];
  pages?: Page[];
  user: User | null;
  isAuthLoading?: boolean;
  comments: Comment[];
  allUsers: User[];
  settings: SiteSettings;

  // Actions
  onAddComment: (postId: string, content: string) => void;
  onLikeComment: (commentId: string) => boolean | Promise<boolean>;
  onReplyComment: (commentId: string, content: string) => void;
  onLoadMoreComments?: () => Promise<void>;
  hasMoreComments?: boolean;
  commentsLoading?: boolean;
  commentsError?: string | null;
  onNavigateAdmin: () => void;
  onLogin: () => void;
  onLogout: () => void;
  onUpdateUser?: (user: Partial<User>) => void;

  // State
  isDarkMode: boolean;
  toggleDarkMode: () => void;

  // Navigation State
  isRoutePending?: boolean;
  isPostRoutePending?: boolean;
  /** Card data already known for the article being opened, for its loading header. */
  pendingPost?: Post | null;
  currentView: 'home' | 'single-post' | 'page' | 'profile' | 'category';
  selectedPost: Post | null;
  selectedPage?: Page | null;
  selectedProfile: string | null;

  // Navigation Actions
  onPostClick: (postId: string) => void;
  onPageClick?: (slug: string) => void;
  onViewProfile: (username: string) => void;
  onBackToHome: () => void;

  // Category Navigation
  selectedCategory?: string | null;
  onCategoryClick?: (category: string) => void;
  onClearSearch?: () => void;
  publicSearchQuery?: string;
  onPublicSearchChange?: (query: string) => void;
}
