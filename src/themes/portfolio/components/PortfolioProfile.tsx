import { hasPasswordSpecialCharacter } from '../../../utils/security';
import React, { useState, useEffect } from 'react';
import Gravatar from '../../../components/Gravatar';
import toast from 'react-hot-toast';
import { Post, User, Comment, SiteSettings } from '../../../types';
import type { ProfileUpdatePayload } from '../../../hooks/useProfileEditor';
import { Edit2, Save, X, Camera } from 'lucide-react';
import { getPublicHomeHref } from '../../../utils/siteUtils';
import { handleCrawlableLinkClick } from '../../../utils/linkEvents';
import { SafeImage } from '../../../components/SafeImage';

// Theme SDK
import { LoadMoreButton, useProfileActivity, formatDate } from '../../shared';
import { API } from '../../../config/site.config';
import { vonFetch } from '../../../utils/api';
import {
  getProfileDisplayRole,
  isOwnUserProfile,
  getSavedProfileUpdates,
  redirectAfterProfilePasswordChange,
} from '../../../utils/profileUtils';
import { PortfolioColors } from '../portfolioTheme';
import ProjectCard from './ProjectCard';

// ===== PORTFOLIO PROFILE COMPONENT =====
const PortfolioProfile = ({
  profileUser,
  currentUser,
  projects: _projects,
  comments: _comments,
  colors,
  settings,
  onPostClick,
  onBack,
  onUpdateUser,
}: {
  profileUser: User;
  currentUser: User | null;
  projects: Post[];
  comments: Comment[];
  colors: PortfolioColors;
  settings: SiteSettings;
  onPostClick: (id: string) => void;
  onBack: () => void;
  onUpdateUser?: (user: Partial<User>) => void;
}) => {
  const [isEditing, setIsEditing] = useState(false);
  const [editDisplayName, setEditDisplayName] = useState<string>(profileUser.display_name || '');
  const [editBio, setEditBio] = useState<string>(profileUser.bio || '');
  const [editAvatar, setEditAvatar] = useState<string>(profileUser.avatar || '');
  const [localUser, setLocalUser] = useState(profileUser);

  // Password Change State
  const [showPasswordFields, setShowPasswordFields] = useState(false);
  const [currentPassword, setCurrentPassword] = useState('');
  const [newPassword, setNewPassword] = useState('');
  const [confirmNewPassword, setConfirmNewPassword] = useState('');
  const profileSavePending = React.useRef(false);
  const latestProfileDraft = React.useRef({
    display_name: editDisplayName,
    bio: editBio,
    avatar: editAvatar,
  });
  latestProfileDraft.current = { display_name: editDisplayName, bio: editBio, avatar: editAvatar };

  useEffect(() => {
    setLocalUser(profileUser);
    setEditDisplayName(profileUser.display_name || '');
    setEditBio(profileUser.bio || '');
    setEditAvatar(profileUser.avatar || '');
  }, [profileUser]);

  const handleSave = async () => {
    if (profileSavePending.current) return;
    profileSavePending.current = true;
    try {
      // Validate Password Change
      if (showPasswordFields) {
        if (!currentPassword) {
          toast.error('Current password is required');
          return;
        }
        if (
          newPassword &&
          (newPassword.length < 8 ||
            !/[A-Z]/.test(newPassword) ||
            !/[0-9]/.test(newPassword) ||
            !hasPasswordSpecialCharacter(newPassword))
        ) {
          toast.error('Password too weak (8+ chars, Upper, Number, Symbol)');
          return;
        }
        if (newPassword !== confirmNewPassword) {
          toast.error('Passwords do not match');
          return;
        }
      }

      const updated = {
        ...localUser,
        display_name: editDisplayName,
        bio: editBio,
        avatar: editAvatar,
      };

      const payload: ProfileUpdatePayload = {
        id: currentUser?.id,
        display_name: editDisplayName,
        bio: editBio,
        avatar: editAvatar,
      };

      if (showPasswordFields && newPassword) {
        payload.current_password = currentPassword;
        payload.new_password = newPassword;
      }

      const response = await vonFetch(API.updateProfile, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify(payload),
      });

      const data = await response.json();

      if (response.ok && data.success) {
        if (redirectAfterProfilePasswordChange(payload.new_password)) return;
        const savedUpdates = getSavedProfileUpdates(data.user, {
          display_name: editDisplayName,
          bio: editBio,
          avatar: editAvatar,
        });
        setLocalUser({ ...updated, ...savedUpdates });
        setEditDisplayName((current) =>
          current === editDisplayName ? savedUpdates.display_name : current
        );
        setEditBio((current) => (current === editBio ? savedUpdates.bio : current));
        setEditAvatar((current) => (current === editAvatar ? savedUpdates.avatar : current));
        if (
          latestProfileDraft.current.display_name === editDisplayName &&
          latestProfileDraft.current.bio === editBio &&
          latestProfileDraft.current.avatar === editAvatar
        )
          setIsEditing(false);
        if (onUpdateUser && currentUser) onUpdateUser({ ...savedUpdates, id: currentUser.id });
        toast.success(data.message || 'Profile updated');

        // Clear passwords
        setCurrentPassword('');
        setNewPassword('');
        setConfirmNewPassword('');
        setShowPasswordFields(false);
      } else {
        toast.error(data.error || 'Failed to save');
      }
    } catch {
      toast.error('Failed to save');
    } finally {
      profileSavePending.current = false;
    }
  };

  // Pagination State
  const postsPerPage = settings.postsPerPage || 6;
  const [activeTab, setActiveTab] = useState<'projects' | 'comments'>('projects');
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
  } = useProfileActivity(profileUser, postsPerPage);

  return (
    <div className="flex-1 py-24 px-6 min-h-screen">
      {/* Edit Modal */}
      {isEditing && (
        <div className="fixed inset-0 z-100 flex items-center justify-center bg-black/80 backdrop-blur-xs p-4 animate-fade-in">
          <div className="w-full max-w-lg bg-white dark:bg-zinc-900 border border-gray-200 dark:border-zinc-800 rounded-3xl shadow-2xl overflow-hidden relative">
            <button
              onClick={() => setIsEditing(false)}
              className="absolute top-4 right-4 p-2 rounded-full hover:bg-gray-100 dark:hover:bg-zinc-800 transition-colors"
            >
              <X size={20} className="text-gray-500" />
            </button>

            <div className="p-8">
              <h3
                className="text-2xl font-bold mb-6 flex items-center gap-3"
                style={{ color: colors.text }}
              >
                <Edit2 className="text-purple-500" /> Edit Profile
              </h3>

              <div className="space-y-6">
                <div>
                  <span
                    className="block text-xs font-bold uppercase tracking-widest mb-2 opacity-60"
                    style={{ color: colors.text }}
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
                    className="w-full bg-gray-50 dark:bg-zinc-950 border border-gray-200 dark:border-zinc-800 rounded-xl px-4 py-3 outline-hidden focus:ring-2 focus:ring-purple-500 transition-all"
                    style={{ color: colors.text }}
                    placeholder="Public author name"
                  />
                </div>
                <div>
                  <span
                    className="block text-xs font-bold uppercase tracking-widest mb-2 opacity-60"
                    style={{ color: colors.text }}
                  >
                    Avatar Image
                  </span>
                  <div className="relative">
                    <input
                      aria-label="Avatar Image"
                      id="layout-1398"
                      name="layout1398"
                      type="text"
                      value={editAvatar}
                      onChange={(e) => setEditAvatar(e.target.value)}
                      className="w-full bg-gray-50 dark:bg-zinc-950 border border-gray-200 dark:border-zinc-800 rounded-xl px-4 py-3 outline-hidden focus:ring-2 focus:ring-purple-500 transition-all"
                      style={{ color: colors.text }}
                      placeholder="https://..."
                    />
                    <div className="absolute right-3 top-3 text-gray-400 pointer-events-none">
                      <Camera size={18} />
                    </div>
                  </div>
                </div>

                <div>
                  <span
                    className="block text-xs font-bold uppercase tracking-widest mb-2 opacity-60"
                    style={{ color: colors.text }}
                  >
                    Bio / Intro
                  </span>
                  <textarea
                    id="layout-1419"
                    name="layout1419"
                    aria-label="Bio / Intro"
                    value={editBio}
                    onChange={(e) => setEditBio(e.target.value)}
                    rows={4}
                    className="w-full bg-gray-50 dark:bg-zinc-950 border border-gray-200 dark:border-zinc-800 rounded-xl px-4 py-3 outline-hidden focus:ring-2 focus:ring-purple-500 transition-all resize-none"
                    style={{ color: colors.text }}
                    placeholder="Write a short bio..."
                  />
                </div>

                {/* Password Change Section */}
                <div className="pt-4 border-t border-gray-100 dark:border-zinc-800">
                  <button
                    type="button"
                    onClick={() => setShowPasswordFields(!showPasswordFields)}
                    className="text-sm font-bold flex items-center gap-2 hover:opacity-80 transition-opacity"
                    style={{ color: colors.accent }}
                  >
                    {showPasswordFields ? 'Cancel Password Change' : 'Change Password'}
                  </button>

                  {showPasswordFields && (
                    <div className="mt-4 space-y-4 p-4 rounded-xl bg-gray-50 dark:bg-zinc-950 border border-gray-100 dark:border-zinc-800 animate-fade-in">
                      <div>
                        <span
                          className="block text-xs font-bold uppercase tracking-widest mb-1 opacity-60"
                          style={{ color: colors.text }}
                        >
                          Current Password
                        </span>
                        <input
                          aria-label="Current Password"
                          id="layout-1449"
                          name="layout1449"
                          type="password"
                          className="w-full bg-white dark:bg-zinc-900 border border-gray-200 dark:border-zinc-800 rounded-lg px-4 py-2 outline-hidden focus:ring-2 focus:ring-purple-500 transition-all font-sans"
                          style={{ color: colors.text }}
                          value={currentPassword}
                          onChange={(e) => setCurrentPassword(e.target.value)}
                        />
                      </div>
                      <div>
                        <span
                          className="block text-xs font-bold uppercase tracking-widest mb-1 opacity-60"
                          style={{ color: colors.text }}
                        >
                          New Password (min 8 chars)
                        </span>
                        <input
                          id="8-chars-upper-number-symbol"
                          name="8CharsUpperNumberSymbol"
                          aria-label="8+ chars, Upper, Number, Symbol"
                          type="password"
                          className="w-full bg-white dark:bg-zinc-900 border border-gray-200 dark:border-zinc-800 rounded-lg px-4 py-2 outline-hidden focus:ring-2 focus:ring-purple-500 transition-all font-sans"
                          placeholder="8+ chars, Upper, Number, Symbol"
                          style={{ color: colors.text }}
                          value={newPassword}
                          onChange={(e) => setNewPassword(e.target.value)}
                        />
                      </div>
                      <div>
                        <span
                          className="block text-xs font-bold uppercase tracking-widest mb-1 opacity-60"
                          style={{ color: colors.text }}
                        >
                          Confirm Password
                        </span>
                        <input
                          id="layout-1480"
                          name="layout1480"
                          aria-label="Confirm Password"
                          type="password"
                          className="w-full bg-white dark:bg-zinc-900 border border-gray-200 dark:border-zinc-800 rounded-lg px-4 py-2 outline-hidden focus:ring-2 focus:ring-purple-500 transition-all font-sans"
                          style={{ color: colors.text }}
                          value={confirmNewPassword}
                          onChange={(e) => setConfirmNewPassword(e.target.value)}
                        />
                      </div>
                    </div>
                  )}
                </div>
              </div>

              <div className="mt-8 flex justify-end gap-4">
                <button
                  onClick={() => setIsEditing(false)}
                  className="px-6 py-2 rounded-full font-medium transition-colors hover:bg-gray-100 dark:hover:bg-zinc-800"
                  style={{ color: colors.textSecondary }}
                >
                  Cancel
                </button>
                <button
                  onClick={handleSave}
                  className="px-8 py-2 rounded-full font-bold text-white bg-purple-600 hover:bg-purple-500 shadow-lg shadow-purple-500/20 transition-all transform hover:scale-105 active:scale-95 flex items-center gap-2"
                >
                  <Save size={18} /> Save Changes
                </button>
              </div>
            </div>
          </div>
        </div>
      )}

      <div className="max-w-4xl mx-auto">
        {/* Back Button */}
        <a
          href={getPublicHomeHref()}
          onClick={(event) => handleCrawlableLinkClick(event, onBack)}
          className="flex items-center gap-2 mb-8 text-sm font-medium transition-opacity hover:opacity-70"
          style={{ color: colors.textSecondary }}
        >
          <svg className="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
            <path
              strokeLinecap="round"
              strokeLinejoin="round"
              strokeWidth={2}
              d="M15 19l-7-7 7-7"
            />
          </svg>
          Back to Portfolio
        </a>

        {/* Profile Card */}
        <div
          className="text-center p-8 rounded-3xl mb-12 relative group"
          style={{
            background: colors.bgSecondary,
            border: `1px solid ${colors.cardBorder}`,
            boxShadow: colors.cardShadow,
          }}
        >
          <div className="relative inline-block">
            <div className="relative">
              <SafeImage
                src={localUser.avatar}
                alt={localUser.display_name || localUser.username}
                className="w-32 h-32 rounded-full object-cover mx-auto mb-6 ring-4 ring-purple-500/30"
                fallback={
                  <Gravatar
                    email={localUser.email || localUser.username}
                    alt={localUser.display_name || localUser.username}
                    size={120}
                    className="rounded-full mx-auto mb-6 ring-4 ring-purple-500/30"
                  />
                }
              />
            </div>

            {isOwnUserProfile(currentUser, localUser) && (
              <button
                onClick={() => setIsEditing(true)}
                className="absolute bottom-6 right-0 bg-white dark:bg-zinc-800 p-2 rounded-full shadow-lg border border-gray-100 dark:border-zinc-700 hover:scale-110 transition-transform text-purple-600 z-10"
                title="Edit Profile"
              >
                <Edit2 size={16} />
              </button>
            )}
          </div>

          <h1
            className="text-2xl sm:text-3xl md:text-4xl font-bold mb-2"
            style={{ color: colors.text }}
          >
            {localUser.display_name || localUser.username}
          </h1>
          {localUser.display_name && (
            <p className="text-sm mb-2" style={{ color: colors.textSecondary }}>
              @{localUser.username}
            </p>
          )}
          <span
            className="inline-block px-4 py-1 rounded-full text-sm font-medium mb-4"
            style={
              getProfileDisplayRole(currentUser, localUser, 'Creator') === 'Super Admin'
                ? { background: 'rgba(239, 68, 68, 0.12)', color: '#ef4444' }
                : { background: colors.accentLight, color: colors.accent }
            }
          >
            {getProfileDisplayRole(currentUser, localUser, 'Creator')}
          </span>
          {localUser.bio && (
            <p className="max-w-lg mx-auto text-lg" style={{ color: colors.textSecondary }}>
              {localUser.bio}
            </p>
          )}

          {/* Stats Row */}
          <div
            className="grid grid-cols-3 gap-4 max-w-md mx-auto mt-8 pt-6 border-t"
            style={{ borderColor: colors.cardBorder }}
          >
            <div className="text-center">
              <span className="block text-2xl font-bold" style={{ color: colors.text }}>
                {articleTotal}
              </span>
              <span
                className="text-xs uppercase tracking-wider font-medium"
                style={{ color: colors.textSecondary }}
              >
                Projects
              </span>
            </div>
            <div
              className="text-center border-l border-r"
              style={{ borderColor: colors.cardBorder }}
            >
              <span className="block text-2xl font-bold" style={{ color: colors.text }}>
                {commentTotal}
              </span>
              <span
                className="text-xs uppercase tracking-wider font-medium"
                style={{ color: colors.textSecondary }}
              >
                Comments
              </span>
            </div>
          </div>
        </div>

        {/* Tabs */}
        <div className="flex gap-6 mb-8 border-b" style={{ borderColor: colors.cardBorder }}>
          <button
            onClick={() => setActiveTab('projects')}
            className={`pb-4 text-sm font-bold uppercase tracking-wider transition-all relative ${activeTab === 'projects' ? '' : 'opacity-60 hover:opacity-100'}`}
            style={{ color: activeTab === 'projects' ? colors.accent : colors.textSecondary }}
          >
            Projects ({articleTotal})
            {activeTab === 'projects' && (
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

        {activeTab === 'projects' ? (
          <>
            {articlePosts.length > 0 ? (
              <>
                <div className="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-6">
                  {articlePosts.map((project: Post, index: number) => (
                    <ProjectCard
                      key={project.id}
                      project={project}
                      colors={colors}
                      settings={settings}
                      siteSettings={settings}
                      index={index}
                      onClick={onPostClick}
                      imageMode="gridThreeMd"
                      titleHoverColor={colors.profileTitleHover}
                    />
                  ))}
                </div>

                {/* Load More Button */}
                <div className="mt-12 mb-8">
                  <LoadMoreButton
                    loading={articlesLoading}
                    hasMore={articleHasMore && activeTab === 'projects'}
                    error={articlesError}
                    onLoadMore={loadMoreArticles}
                    label="Load More Projects"
                    style={{
                      background: colors.bgSecondary,
                      color: colors.text,
                      border: `1px solid ${colors.cardBorder}`,
                      borderRadius: '9999px',
                    }}
                  />
                </div>
              </>
            ) : (
              <div
                className="text-center py-16 rounded-2xl"
                style={{ background: colors.bgTertiary }}
              >
                <span className="text-4xl mb-4 block">📁</span>
                <p style={{ color: colors.textSecondary }}>No projects yet</p>
              </div>
            )}
          </>
        ) : (
          <div className="max-w-2xl mx-auto">
            <div className="space-y-4">
              {commentItems.length > 0 ? (
                commentItems.map((comment) => (
                  <div
                    key={comment.id}
                    className="p-6 rounded-2xl border transition-all hover:shadow-lg relative group"
                    style={{ background: colors.bgSecondary, borderColor: colors.cardBorder }}
                  >
                    <p className="mb-4 italic text-lg" style={{ color: colors.text }}>
                      "{comment.content}"
                    </p>
                    <div
                      className="flex items-center gap-3 text-xs font-bold uppercase tracking-wider"
                      style={{ color: colors.textSecondary }}
                    >
                      <span>
                        {formatDate(comment.createdAt, settings.timeZone, settings.dateFormat)}
                      </span>
                      <span className="w-1 h-1 rounded-full bg-current opacity-50"></span>
                      <span style={{ color: colors.accent }}>{comment.likes || 0} Likes</span>
                    </div>
                  </div>
                ))
              ) : (
                <div
                  className="text-center py-16 rounded-2xl"
                  style={{ background: colors.bgTertiary }}
                >
                  <span className="text-4xl mb-4 block">💬</span>
                  <p style={{ color: colors.textSecondary }}>
                    {commentsLoading ? 'Loading discussion...' : 'No discussion yet'}
                  </p>
                </div>
              )}
            </div>
            <div className="mt-12 mb-8">
              <LoadMoreButton
                loading={commentsLoading}
                hasMore={commentHasMore}
                error={commentsError}
                onLoadMore={loadMoreComments}
                label="Load More Discussion"
                style={{
                  background: colors.bgSecondary,
                  color: colors.text,
                  border: `1px solid ${colors.cardBorder}`,
                  borderRadius: '9999px',
                }}
              />
            </div>
          </div>
        )}
      </div>
    </div>
  );
};

export default PortfolioProfile;
