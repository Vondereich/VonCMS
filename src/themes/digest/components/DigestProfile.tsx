import React, { useState } from 'react';
import { Post, User, SiteSettings } from '../../../types';
import { useProfileEditor } from '../../../hooks/useProfileEditor';
import PasswordRequirements from '../../../components/PasswordRequirements';
import { NEW_PASSWORD_PLACEHOLDER } from '../../../utils/passwordRequirements';
import { Edit2, Save, MessageSquare, ThumbsUp } from 'lucide-react';

// Theme SDK
import { LoadMoreButton, useProfileActivity, formatDate } from '../../shared';
import { getProfileDisplayRole, isOwnUserProfile } from '../../../utils/profileUtils';
import { getColors } from '../digestTheme';
import DigestAvatar from './DigestAvatar';
import DigestCard from './DigestCard';

// ===== PROFILE COMPONENT =====
const DigestProfile: React.FC<{
  targetUser: User;
  currentUser?: User | null;
  posts: Post[];
  comments: import('../../../types').Comment[];
  colors: ReturnType<typeof getColors>;
  settings: SiteSettings;
  onViewPost: (id: string) => void;
  onBack: () => void;
  onNavigateAdmin?: () => void;
  onUpdateUser?: (user: Partial<User>) => void;
  postsPerPage?: number;
}> = ({
  targetUser,
  currentUser,
  posts: _posts,
  comments: _comments,
  colors,
  settings,
  onViewPost,
  onUpdateUser,
  postsPerPage = 6,
}) => {
  const isOwnProfile = isOwnUserProfile(currentUser, targetUser);
  const {
    isEditing,
    setIsEditing,
    editDisplayName,
    setEditDisplayName,
    editBio,
    setEditBio,
    editAvatar,
    setEditAvatar,
    showPasswordFields,
    setShowPasswordFields,
    currentPassword,
    setCurrentPassword,
    newPassword,
    setNewPassword,
    confirmNewPassword,
    setConfirmNewPassword,
    displayUser: localDisplayUser,
    handleSaveProfile,
  } = useProfileEditor({
    targetUser,
    currentUser: currentUser ?? null,
    isOwner: isOwnProfile,
    onUpdateUser,
    keepOpenUntilSaved: true,
  });

  const [activeTab, setActiveTab] = useState<'articles' | 'comments'>('articles');
  const {
    articlePosts,
    articleTotal,
    articleHasMore,
    articlesLoading,
    articlesError,
    commentItems,
    commentTotal,
    commentHasMore,
    commentsLoading,
    commentsError,
    loadMoreArticles,
    loadMoreComments,
  } = useProfileActivity(targetUser, postsPerPage);

  return (
    <div className="max-w-4xl mx-auto relative">
      {/* Edit Modal */}
      {isEditing && (
        <div className="fixed inset-0 z-100 flex items-center justify-center bg-black/50 backdrop-blur-xs p-4 animate-fade-in">
          <div
            className="w-full max-w-lg bg-white dark:bg-slate-900 border rounded-xl shadow-2xl overflow-hidden"
            style={{ borderColor: colors.border }}
          >
            <div className="p-6 border-b" style={{ borderColor: colors.border }}>
              <h3
                className="text-xl font-bold flex items-center gap-2"
                style={{ color: colors.text }}
              >
                <Edit2 size={20} /> Edit Profile
              </h3>
            </div>
            <div className="p-6 space-y-4 max-h-[70vh] overflow-y-auto">
              <div>
                <span
                  className="block text-xs font-bold uppercase tracking-wider mb-2"
                  style={{ color: colors.textSecondary }}
                >
                  Display name / Pen name
                </span>
                <input
                  aria-label="Display name / Pen name"
                  id="layout-display-name"
                  name="layoutDisplayName"
                  type="text"
                  value={editDisplayName}
                  onChange={(e) => setEditDisplayName(e.target.value)}
                  className="w-full px-4 py-3 rounded-lg border focus:ring-2 outline-hidden transition-all"
                  style={{
                    background: colors.surface,
                    borderColor: colors.border,
                    color: colors.text,
                    border: `1px solid ${colors.border}`,
                  }}
                  placeholder="Public author name"
                />
              </div>
              <div>
                <span
                  className="block text-xs font-bold uppercase tracking-wider mb-2"
                  style={{ color: colors.textSecondary }}
                >
                  Avatar URL
                </span>
                <input
                  aria-label="Avatar URL"
                  id="layout-783"
                  name="layout783"
                  type="text"
                  value={editAvatar}
                  onChange={(e) => setEditAvatar(e.target.value)}
                  className="w-full px-4 py-3 rounded-lg border focus:ring-2 outline-hidden transition-all"
                  style={{
                    background: colors.surface,
                    borderColor: colors.border,
                    color: colors.text,
                    border: `1px solid ${colors.border}`,
                  }}
                  placeholder="https://..."
                />
              </div>
              <div>
                <span
                  className="block text-xs font-bold uppercase tracking-wider mb-2"
                  style={{ color: colors.textSecondary }}
                >
                  Bio
                </span>
                <textarea
                  id="layout-804"
                  name="layout804"
                  aria-label="Bio"
                  value={editBio}
                  onChange={(e) => setEditBio(e.target.value)}
                  rows={4}
                  className="w-full px-4 py-3 rounded-lg border focus:ring-2 outline-hidden transition-all resize-none"
                  style={{
                    background: colors.surface,
                    borderColor: colors.border,
                    color: colors.text,
                    border: `1px solid ${colors.border}`,
                  }}
                  placeholder="Tell us about yourself..."
                />
              </div>

              {/* Password Change Section */}
              <div className="pt-4 border-t" style={{ borderColor: colors.border }}>
                <button
                  type="button"
                  onClick={() => setShowPasswordFields(!showPasswordFields)}
                  className="text-xs font-bold uppercase tracking-wider flex items-center gap-2 hover:opacity-80"
                  style={{ color: colors.accent }}
                >
                  {showPasswordFields ? 'Cancel Password Change' : 'Change Password'}
                </button>

                {showPasswordFields && (
                  <div className="mt-4 space-y-4 animate-fade-in p-4 rounded-lg bg-gray-50 dark:bg-slate-950/50">
                    <div>
                      <span
                        className="block text-xs font-bold uppercase tracking-wider mb-1"
                        style={{ color: colors.textSecondary }}
                      >
                        Current Password
                      </span>
                      <input
                        aria-label="Current Password"
                        id="layout-839"
                        name="layout839"
                        type="password"
                        value={currentPassword}
                        onChange={(e) => setCurrentPassword(e.target.value)}
                        className="w-full px-3 py-2 rounded-sm border focus:ring-1 outline-hidden"
                        style={{
                          background: colors.surface,
                          borderColor: colors.border,
                          color: colors.text,
                        }}
                      />
                    </div>
                    <div>
                      <span
                        className="block text-xs font-bold uppercase tracking-wider mb-1"
                        style={{ color: colors.textSecondary }}
                      >
                        New Password
                      </span>
                      <input
                        id="layout-858"
                        name="layout858"
                        aria-label="New Password"
                        type="password"
                        value={newPassword}
                        onChange={(e) => setNewPassword(e.target.value)}
                        placeholder={NEW_PASSWORD_PLACEHOLDER}
                        className="w-full px-3 py-2 rounded-sm border focus:ring-1 outline-hidden"
                        style={{
                          background: colors.surface,
                          borderColor: colors.border,
                          color: colors.text,
                        }}
                      />
                      <PasswordRequirements password={newPassword} />
                    </div>
                    <div>
                      <span
                        className="block text-xs font-bold uppercase tracking-wider mb-1"
                        style={{ color: colors.textSecondary }}
                      >
                        Confirm Password
                      </span>
                      <input
                        aria-label="Confirm Password"
                        id="layout-878"
                        name="layout878"
                        type="password"
                        value={confirmNewPassword}
                        onChange={(e) => setConfirmNewPassword(e.target.value)}
                        className="w-full px-3 py-2 rounded-sm border focus:ring-1 outline-hidden"
                        style={{
                          background: colors.surface,
                          borderColor: colors.border,
                          color: colors.text,
                        }}
                      />
                    </div>
                  </div>
                )}
              </div>
            </div>
            <div
              className="p-4 bg-gray-50 dark:bg-slate-950/50 flex justify-end gap-3 border-t"
              style={{ borderColor: colors.border }}
            >
              <button
                onClick={() => setIsEditing(false)}
                className="px-5 py-2 hover:bg-gray-200 dark:hover:bg-slate-800 rounded-lg font-semibold transition-colors"
                style={{ color: colors.textSecondary }}
              >
                Cancel
              </button>
              <button
                onClick={handleSaveProfile}
                className="px-6 py-2 rounded-lg font-bold text-white shadow-lg flex items-center gap-2 hover:opacity-90 transition-opacity"
                style={{ background: colors.accent }}
              >
                <Save size={16} /> Save Changes
              </button>
            </div>
          </div>
        </div>
      )}

      {/* Profile Header */}
      <div className="text-center mb-12 relative group">
        <div className="relative inline-block">
          <DigestAvatar
            url={localDisplayUser.avatar}
            name={localDisplayUser.display_name || localDisplayUser.username}
            email={localDisplayUser.email}
            size="w-24 h-24"
            className="mx-auto mb-4 relative z-10"
          />
          {isOwnProfile && (
            <button
              onClick={() => setIsEditing(true)}
              className="absolute bottom-4 -right-2 p-2 bg-white dark:bg-slate-800 rounded-full shadow-lg border hover:scale-110 transition-transform z-20"
              style={{ borderColor: colors.border }}
              title="Edit Profile"
            >
              <Edit2 size={14} style={{ color: colors.text }} />
            </button>
          )}
        </div>
        <h1
          className="text-2xl sm:text-3xl md:text-4xl font-black mb-2"
          style={{ color: colors.text }}
        >
          {localDisplayUser.display_name || localDisplayUser.username}
        </h1>
        {localDisplayUser.display_name && (
          <p className="text-sm mb-2" style={{ color: colors.textMuted }}>
            @{localDisplayUser.username}
          </p>
        )}
        <p
          className="text-sm font-medium uppercase tracking-wider mb-4"
          style={{
            color:
              getProfileDisplayRole(currentUser, localDisplayUser) === 'Super Admin'
                ? '#ef4444'
                : colors.accent,
          }}
        >
          {getProfileDisplayRole(currentUser, localDisplayUser)}
        </p>
        {localDisplayUser.bio && (
          <p className="max-w-xl mx-auto" style={{ color: colors.textSecondary }}>
            {localDisplayUser.bio}
          </p>
        )}

        {/* User Stats */}
        <div
          className="flex justify-center items-center gap-8 mt-8 pt-8 border-t max-w-lg mx-auto"
          style={{ borderColor: colors.border }}
        >
          <div className="text-center">
            <span className="block text-xl font-bold" style={{ color: colors.text }}>
              {articleTotal}
            </span>
            <span className="text-xs uppercase tracking-wider" style={{ color: colors.textMuted }}>
              Articles
            </span>
          </div>
          <div className="w-px h-8" style={{ background: colors.border }}></div>
          <div className="text-center">
            <span className="block text-xl font-bold" style={{ color: colors.text }}>
              {commentTotal}
            </span>
            <span className="text-xs uppercase tracking-wider" style={{ color: colors.textMuted }}>
              Comments
            </span>
          </div>
        </div>
      </div>

      {/* Tabs */}
      <div className="flex gap-6 border-b mb-8" style={{ borderColor: colors.border }}>
        <button
          onClick={() => setActiveTab('articles')}
          className={`pb-4 text-sm font-bold uppercase tracking-wider transition-all relative ${activeTab === 'articles' ? '' : 'opacity-60 hover:opacity-100'}`}
          style={{ color: activeTab === 'articles' ? colors.accent : colors.textSecondary }}
        >
          Articles ({articleTotal})
          {activeTab === 'articles' && (
            <span
              className="absolute bottom-0 left-0 w-full h-0.5 rounded-full"
              style={{ background: colors.accent }}
            />
          )}
        </button>
        <button
          onClick={() => setActiveTab('comments')}
          className={`pb-4 text-sm font-bold uppercase tracking-wider transition-all relative ${activeTab === 'comments' ? '' : 'opacity-60 hover:opacity-100'}`}
          style={{ color: activeTab === 'comments' ? colors.accent : colors.textSecondary }}
        >
          Discussion ({commentTotal})
          {activeTab === 'comments' && (
            <span
              className="absolute bottom-0 left-0 w-full h-0.5 rounded-full"
              style={{ background: colors.accent }}
            />
          )}
        </button>
      </div>

      {/* Tab Content */}
      <div className="min-h-90">
        {activeTab === 'articles' ? (
          <>
            {articlesLoading && articlePosts.length === 0 ? (
              <div className="grid grid-cols-1 md:grid-cols-2 gap-6 min-h-90">
                {Array.from({ length: 4 }).map((_, index) => (
                  <div
                    key={`digest-article-skeleton-${index}`}
                    className="animate-pulse rounded-xl border p-5"
                    style={{ background: colors.surface, borderColor: colors.border }}
                  >
                    <div
                      className="mb-4 h-40 rounded-lg"
                      style={{ background: colors.surfaceAlt }}
                    />
                    <div className="space-y-3">
                      <div
                        className="h-4 w-3/4 rounded-sm"
                        style={{ background: colors.surfaceAlt }}
                      />
                      <div
                        className="h-4 w-1/2 rounded-sm"
                        style={{ background: colors.surfaceAlt }}
                      />
                      <div
                        className="h-3 w-1/3 rounded-sm"
                        style={{ background: colors.surfaceAlt }}
                      />
                    </div>
                  </div>
                ))}
              </div>
            ) : articlePosts.length > 0 ? (
              <div className="grid grid-cols-1 md:grid-cols-2 gap-6 min-h-90">
                {articlePosts.map((post) => (
                  <DigestCard
                    key={post.id}
                    article={post}
                    colors={colors}
                    settings={settings}
                    onClick={onViewPost}
                    authorEmail={targetUser.email}
                    authorAvatar={targetUser.avatar}
                  />
                ))}
              </div>
            ) : (
              <p className="text-center py-12 min-h-90" style={{ color: colors.textMuted }}>
                No articles yet.
              </p>
            )}
          </>
        ) : (
          <>
            {commentsLoading && commentItems.length === 0 ? (
              <div className="space-y-4 min-h-90">
                {Array.from({ length: 3 }).map((_, index) => (
                  <div
                    key={`digest-comment-skeleton-${index}`}
                    className="animate-pulse rounded-xl border p-5"
                    style={{ background: colors.surface, borderColor: colors.border }}
                  >
                    <div
                      className="mb-3 h-4 w-4/5 rounded-sm"
                      style={{ background: colors.surfaceAlt }}
                    />
                    <div
                      className="mb-5 h-4 w-2/3 rounded-sm"
                      style={{ background: colors.surfaceAlt }}
                    />
                    <div
                      className="h-3 w-1/3 rounded-sm"
                      style={{ background: colors.surfaceAlt }}
                    />
                  </div>
                ))}
              </div>
            ) : commentItems.length > 0 ? (
              <div className="space-y-4 min-h-90">
                {commentItems.map((comment) => (
                  <div
                    key={comment.id}
                    className="p-5 rounded-xl border transition-all hover:shadow-lg"
                    style={{ background: colors.surface, borderColor: colors.border }}
                  >
                    <p className="mb-3 italic" style={{ color: colors.text }}>
                      "{comment.content}"
                    </p>
                    <div
                      className="flex items-center gap-3 text-xs"
                      style={{ color: colors.textMuted }}
                    >
                      <span className="flex items-center gap-1">
                        <MessageSquare size={12} />{' '}
                        {formatDate(comment.createdAt, settings.timeZone, settings.dateFormat)}
                      </span>
                      <span>&bull;</span>
                      <span className="flex items-center gap-1" style={{ color: colors.accent }}>
                        <ThumbsUp size={12} /> {comment.likes || 0} likes
                      </span>
                    </div>
                  </div>
                ))}
              </div>
            ) : (
              <p className="text-center py-12 min-h-90" style={{ color: colors.textMuted }}>
                No discussion activity yet.
              </p>
            )}
          </>
        )}

        {/* Load More */}
        <LoadMoreButton
          loading={activeTab === 'articles' ? articlesLoading : commentsLoading}
          hasMore={activeTab === 'articles' ? articleHasMore : commentHasMore}
          error={activeTab === 'articles' ? articlesError : commentsError}
          onLoadMore={activeTab === 'articles' ? loadMoreArticles : loadMoreComments}
          label="Load More"
          style={{ background: colors.accent }}
        />
      </div>
    </div>
  );
};

export default DigestProfile;
