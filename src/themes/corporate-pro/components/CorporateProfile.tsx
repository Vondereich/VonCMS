import { hasPasswordSpecialCharacter } from '../../../utils/security';
import React, { useState } from 'react';
import Gravatar from '../../../components/Gravatar';
import toast from 'react-hot-toast';
import { Post, User, SiteSettings } from '../../../types';
import type { ProfileUpdatePayload } from '../../../hooks/useProfileEditor';
import { X, Edit2 } from 'lucide-react';
import { getPermalink } from '../../../utils/siteUtils';
import { handleCrawlableLinkClick } from '../../../utils/linkEvents';
import ThemeImage from '../../shared/ThemeImage';
import { SafeImage } from '../../../components/SafeImage';

// Theme SDK
import {
  LoadMoreButton,
  useProfileActivity,
  decodeEntities,
  getResponsiveImageAttributes,
  formatDate,
  getPostPublishTimestamp,
} from '../../shared';
import { API } from '../../../config/site.config';
import { vonFetch } from '../../../utils/api';
import {
  getProfileDisplayRole,
  isOwnUserProfile,
  getSavedProfileUpdates,
  redirectAfterProfilePasswordChange,
} from '../../../utils/profileUtils';

// ===== CORPORATE PROFILE COMPONENT =====
const CorporateProfile: React.FC<{
  targetUser: User;
  currentUser: User | null;
  posts: Post[];
  settings: SiteSettings;
  onUpdateUser?: (user: Partial<User>) => void;
  onPostClick: (id: string) => void;
}> = ({ targetUser, currentUser, posts: _posts, settings, onUpdateUser, onPostClick }) => {
  const [isEditing, setIsEditing] = useState(false);
  const [editDisplayName, setEditDisplayName] = useState(targetUser.display_name || '');
  const [editBio, setEditBio] = useState(targetUser.bio || '');
  const [editAvatar, setEditAvatar] = useState(targetUser.avatar || '');
  const [displayUser, setDisplayUser] = useState(targetUser);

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

  const isOwnProfile = isOwnUserProfile(currentUser, targetUser);

  // Sync state
  React.useEffect(() => {
    setDisplayUser(targetUser);
    setEditDisplayName(targetUser.display_name || '');
    setEditBio(targetUser.bio || '');
    setEditAvatar(targetUser.avatar || '');
  }, [targetUser]);

  const handleSaveProfile = async () => {
    if (profileSavePending.current) return;
    profileSavePending.current = true;
    try {
      // Validate Password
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

      const updatedUser = {
        ...displayUser,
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
        setDisplayUser({ ...updatedUser, ...savedUpdates });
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
        if (onUpdateUser && isOwnProfile && currentUser) {
          onUpdateUser({ ...savedUpdates, id: currentUser.id });
        }
        toast.success('Profile saved successfully');

        // Clear sensitive
        setCurrentPassword('');
        setNewPassword('');
        setConfirmNewPassword('');
        setShowPasswordFields(false);
      } else {
        toast.error(data.error || 'Save failed');
      }
    } catch {
      toast.error('Connection error');
    } finally {
      profileSavePending.current = false;
    }
  };

  const {
    articlePosts,
    articleTotal,
    articleHasMore,
    articlesLoading,
    articlesError,
    commentTotal,
    loadMoreArticles,
  } = useProfileActivity(targetUser, 6);

  return (
    <div className="bg-slate-50 dark:bg-neutral-900 min-h-screen">
      <div className="bg-white dark:bg-neutral-950 border-b border-slate-200 dark:border-neutral-800">
        <div className="max-w-4xl mx-auto px-5 pt-24 md:pt-28 pb-12 text-center md:text-left md:flex items-start gap-8">
          <div className="relative group mx-auto md:mx-0 w-32 h-32 shrink-0">
            <SafeImage
              src={displayUser.avatar}
              alt={displayUser.display_name || displayUser.username}
              className="w-32 h-32 rounded-full object-cover border-4 border-white dark:border-neutral-800 shadow-lg bg-slate-200"
              fallback={
                <div className="w-32 h-32 rounded-full overflow-hidden border-4 border-white dark:border-neutral-800 shadow-lg bg-slate-200">
                  <Gravatar
                    email={displayUser.email || displayUser.username}
                    alt={displayUser.display_name || displayUser.username}
                    size={200}
                    className="w-full h-full object-cover"
                    default="identicon"
                  />
                </div>
              }
            />
            {isOwnProfile && (
              <button
                onClick={() => setIsEditing(true)}
                className="absolute bottom-0 right-0 p-2 bg-(--corporate-accent) text-(--corporate-on-accent) rounded-full hover:bg-(--corporate-accent-strong) transition shadow-md"
              >
                <Edit2 size={16} />
              </button>
            )}
          </div>
          <div className="mt-4 md:mt-2 grow min-w-0">
            <h1 className="text-2xl sm:text-3xl md:text-4xl font-bold text-slate-900 dark:text-white mb-2 wrap-anywhere">
              {displayUser.display_name || displayUser.username}
            </h1>
            {displayUser.display_name && (
              <p className="text-sm text-slate-500 dark:text-neutral-400 mb-2 wrap-anywhere">
                @{displayUser.username}
              </p>
            )}
            <span
              className={`inline-block px-3 py-1 rounded-full text-xs font-bold uppercase tracking-wide mb-4 ${
                getProfileDisplayRole(currentUser, displayUser) === 'Super Admin'
                  ? 'bg-red-100 text-red-700 dark:bg-red-950/40 dark:text-red-300'
                  : 'bg-slate-100 text-slate-600 dark:bg-neutral-800 dark:text-neutral-300'
              }`}
            >
              {getProfileDisplayRole(currentUser, displayUser)}
            </span>
            <div className="prose prose-slate dark:prose-invert max-w-none">
              <p>{displayUser.bio || 'No biography provided.'}</p>
            </div>
          </div>
        </div>
      </div>

      {/* Edit Modal */}
      {isEditing && (
        <div className="fixed inset-0 z-50 flex items-center justify-center bg-black/50 backdrop-blur-xs p-4 animate-fade-in">
          <div className="bg-white dark:bg-neutral-900 w-full max-w-lg rounded-xl shadow-2xl overflow-hidden animate-slide-up">
            <div className="p-6 border-b border-slate-100 dark:border-neutral-800 flex justify-between items-center bg-white dark:bg-neutral-900">
              <h3 className="font-bold text-lg text-slate-900 dark:text-white">Edit Profile</h3>
              <button
                onClick={() => setIsEditing(false)}
                className="text-slate-400 hover:text-slate-600 dark:hover:text-neutral-200"
              >
                <X size={20} />
              </button>
            </div>
            <div className="p-6 space-y-4 max-h-[70vh] overflow-y-auto bg-white dark:bg-neutral-900">
              <div>
                <span className="block text-sm font-bold mb-1 text-slate-700 dark:text-neutral-300">
                  Display name / Pen name
                </span>
                <input
                  aria-label="Display name / Pen name"
                  id="layout-display-name"
                  name="layoutDisplayName"
                  className="w-full px-3 py-2 border rounded-sm bg-white dark:bg-neutral-800 dark:border-neutral-700 text-slate-900 dark:text-white focus:outline-hidden focus:ring-2 focus:ring-(--corporate-accent)"
                  value={editDisplayName}
                  onChange={(e) => setEditDisplayName(e.target.value)}
                  placeholder="Public author name"
                />
              </div>
              <div>
                <span className="block text-sm font-bold mb-1 text-slate-700 dark:text-neutral-300">
                  Avatar URL
                </span>
                <input
                  aria-label="Avatar URL"
                  id="layout-229"
                  name="layout229"
                  className="w-full px-3 py-2 border rounded-sm bg-white dark:bg-neutral-800 dark:border-neutral-700 text-slate-900 dark:text-white focus:outline-hidden focus:ring-2 focus:ring-(--corporate-accent)"
                  value={editAvatar}
                  onChange={(e) => setEditAvatar(e.target.value)}
                  placeholder="https://..."
                />
              </div>
              <div>
                <span className="block text-sm font-bold mb-1 text-slate-700 dark:text-neutral-300">
                  Bio
                </span>
                <textarea
                  id="layout-240"
                  name="layout240"
                  aria-label="Bio"
                  className="w-full px-3 py-2 border rounded-sm bg-white dark:bg-neutral-800 dark:border-neutral-700 text-slate-900 dark:text-white focus:outline-hidden focus:ring-2 focus:ring-(--corporate-accent)"
                  rows={3}
                  value={editBio}
                  onChange={(e) => setEditBio(e.target.value)}
                  placeholder="Your bio..."
                />
              </div>

              <div className="pt-4 border-t border-slate-100 dark:border-neutral-800">
                <button
                  onClick={() => setShowPasswordFields(!showPasswordFields)}
                  className="text-sm font-bold text-(--corporate-link) dark:text-(--corporate-accent-light) hover:underline flex items-center gap-2"
                >
                  <Edit2 size={14} />
                  {showPasswordFields ? 'Cancel Password Change' : 'Change Password'}
                </button>
                {showPasswordFields && (
                  <div className="mt-4 space-y-3 bg-slate-50 dark:bg-neutral-950 p-4 rounded-lg border border-slate-200 dark:border-neutral-800">
                    <div>
                      <span className="block text-xs font-bold text-slate-500 dark:text-neutral-400 uppercase mb-1">
                        Current Password
                      </span>
                      <input
                        aria-label="Current Password"
                        id="layout-263"
                        name="layout263"
                        type="password"
                        className="w-full px-3 py-2 border rounded-sm bg-white dark:bg-neutral-900 dark:border-neutral-700 text-slate-900 dark:text-white focus:ring-2 focus:ring-(--corporate-accent) outline-hidden"
                        value={currentPassword}
                        onChange={(e) => setCurrentPassword(e.target.value)}
                      />
                    </div>
                    <div>
                      <span className="block text-xs font-bold text-slate-500 dark:text-neutral-400 uppercase mb-1">
                        New Password
                      </span>
                      <input
                        id="8-chars-upper-number-symbol"
                        name="8CharsUpperNumberSymbol"
                        aria-label="8+ chars, Upper, Number, Symbol"
                        type="password"
                        placeholder="8+ chars, Upper, Number, Symbol"
                        className="w-full px-3 py-2 border rounded-sm bg-white dark:bg-neutral-900 dark:border-neutral-700 text-slate-900 dark:text-white focus:ring-2 focus:ring-(--corporate-accent) outline-hidden"
                        value={newPassword}
                        onChange={(e) => setNewPassword(e.target.value)}
                      />
                    </div>
                    <div>
                      <span className="block text-xs font-bold text-slate-500 dark:text-neutral-400 uppercase mb-1">
                        Confirm Password
                      </span>
                      <input
                        id="layout-286"
                        name="layout286"
                        aria-label="Confirm Password"
                        type="password"
                        className="w-full px-3 py-2 border rounded-sm bg-white dark:bg-neutral-900 dark:border-neutral-700 text-slate-900 dark:text-white focus:ring-2 focus:ring-(--corporate-accent) outline-hidden"
                        value={confirmNewPassword}
                        onChange={(e) => setConfirmNewPassword(e.target.value)}
                      />
                    </div>
                  </div>
                )}
              </div>
            </div>
            <div className="p-4 border-t border-slate-100 dark:border-neutral-800 flex justify-end gap-2 bg-slate-50 dark:bg-neutral-950">
              <button
                onClick={() => setIsEditing(false)}
                className="px-4 py-2 text-slate-600 dark:text-neutral-400 hover:bg-slate-200 dark:hover:bg-neutral-800 rounded-sm transition-colors"
              >
                Cancel
              </button>
              <button
                onClick={handleSaveProfile}
                className="px-4 py-2 bg-(--corporate-accent) hover:bg-(--corporate-accent-strong) text-(--corporate-on-accent) rounded-sm shadow-lg transition-colors font-bold"
              >
                Save Changes
              </button>
            </div>
          </div>
        </div>
      )}

      <div className="max-w-4xl mx-auto px-5 py-12">
        <h3 className="text-xl font-bold mb-8 pb-4 border-b border-slate-200 dark:border-neutral-800 text-slate-900 dark:text-white">
          Published Articles
        </h3>
        <div className="grid md:grid-cols-2 gap-6 min-h-80">
          {articlesLoading && articlePosts.length === 0 ? (
            Array.from({ length: 4 }).map((_, index) => (
              <div key={`corporate-profile-skeleton-${index}`} className="animate-pulse flex gap-4">
                <div className="w-24 h-24 bg-slate-200 dark:bg-neutral-800 rounded-lg shrink-0" />
                <div className="flex-1 space-y-3 py-2">
                  <div className="h-4 rounded-sm bg-slate-200 dark:bg-neutral-800" />
                  <div className="h-4 w-2/3 rounded-sm bg-slate-200 dark:bg-neutral-800" />
                  <div className="h-3 w-1/3 rounded-sm bg-slate-200 dark:bg-neutral-800" />
                </div>
              </div>
            ))
          ) : articlePosts.length > 0 ? (
            articlePosts.map((post) => (
              <a
                key={post.id}
                href={getPermalink(post, settings)}
                onClick={(event) => handleCrawlableLinkClick(event, () => onPostClick(post.id))}
                className="cursor-pointer group flex gap-4"
              >
                <div className="relative w-24 h-24 bg-slate-200 dark:bg-neutral-800 rounded-lg overflow-hidden shrink-0">
                  <ThemeImage
                    {...getResponsiveImageAttributes(
                      post,
                      'thumbnail96',
                      'https://via.placeholder.com/150'
                    )}
                    alt={decodeEntities(post.title)}
                    loading="lazy"
                    className="w-full h-full object-cover group-hover:scale-110 transition"
                  />
                </div>
                <div>
                  <h4 className="font-bold group-hover:text-(--corporate-link) transition line-clamp-2 text-slate-900 dark:text-white wrap-anywhere">
                    {decodeEntities(post.title)}
                  </h4>
                  <span className="text-xs text-slate-500">
                    {formatDate(
                      getPostPublishTimestamp(post),
                      settings.timeZone,
                      settings.dateFormat
                    )}
                  </span>
                </div>
              </a>
            ))
          ) : (
            <p className="text-slate-500 dark:text-neutral-400 italic">No articles published.</p>
          )}
        </div>
        <p className="mt-4 text-xs text-slate-500 dark:text-neutral-400">
          Articles: {articleTotal} · Comments: {commentTotal}
        </p>

        {/* Load More for Profile */}
        <div className="mt-8">
          <LoadMoreButton
            loading={articlesLoading}
            hasMore={articleHasMore}
            error={articlesError}
            onLoadMore={loadMoreArticles}
            label="Load More Articles"
          />
        </div>
      </div>
    </div>
  );
};

export default CorporateProfile;
