import { hasPasswordSpecialCharacter } from '../../../../utils/security';
import React, { useCallback, useEffect, useRef, useState } from 'react';
import Gravatar from '../../../../components/Gravatar';
import { SafeImage } from '../../../../components/SafeImage';
import toast from 'react-hot-toast';
import { User, UserRole } from '../../../../types';
import { API, BASE_PATH } from '../../../../config/site.config';
import { vonFetch } from '../../../../utils/api';
import { getUserDisplayRole } from '../../../../utils/profileUtils';
import {
  Plus,
  Trash2,
  Pencil,
  X,
  AlertTriangle,
  Shield,
  User as UserIcon,
  Search,
  Loader2,
} from 'lucide-react';
import SmartPagination from '../../../../components/SmartPagination';
import AdminModal from '../../../../components/admin/AdminModal';
import { useSearchParams } from 'react-router';
import PersonalAiKey from './PersonalAiKey';

interface UserManagerProps {
  users: User[];
  onAddUser: (u: User) => Promise<boolean | void> | boolean | void;
  onDeleteUser: (id: string) => Promise<boolean | void> | boolean | void;
  onUpdateUser?: (u: User) => Promise<boolean | void> | boolean | void;
  currentUser: User | null;
  onUpdateOwnAccount?: (updates: Partial<User>) => void;
}

interface FetchMeta {
  page: number;
  limit: number;
  total: number;
  totalPages: number;
  hasMore: boolean;
}

const itemsPerPage = 20;

const UserManagerView: React.FC<
  UserManagerProps & { selfOnly: boolean; onToggleScope?: () => void }
> = ({
  users: _users,
  onAddUser,
  onDeleteUser,
  onUpdateUser,
  currentUser,
  onUpdateOwnAccount,
  selfOnly,
  onToggleScope,
}) => {
  const [isFormOpen, setIsFormOpen] = useState(false);
  const [newUser, setNewUser] = useState({
    username: '',
    display_name: '',
    email: '',
    role: 'Writer' as UserRole,
    password: '',
    avatar: '',
  });
  const [passwordError, setPasswordError] = useState<string | null>(null);

  // Password validation function
  const validatePassword = (password: string): string | null => {
    if (
      password.length < 8 ||
      !/[A-Z]/.test(password) ||
      !/[0-9]/.test(password) ||
      !hasPasswordSpecialCharacter(password)
    ) {
      return 'Password must be at least 8 characters with uppercase, number, and special character';
    }
    return null;
  };

  // Edit Modal State
  const [editingUser, setEditingUser] = useState<User | null>(null);
  const [editForm, setEditForm] = useState({
    username: '',
    display_name: '',
    email: '',
    role: 'Writer' as UserRole,
    password: '',
    avatar: '',
  });
  const [editPasswordError, setEditPasswordError] = useState<string | null>(null);
  const [currentPassword, setCurrentPassword] = useState('');

  // Delete Confirm State
  const [deleteConfirmUser, setDeleteConfirmUser] = useState<User | null>(null);

  // Pagination State
  const [currentPage, setCurrentPage] = useState(1);
  const [pageUsers, setPageUsers] = useState<User[]>([]);
  const [meta, setMeta] = useState<FetchMeta>({
    page: 1,
    limit: itemsPerPage,
    total: 0,
    totalPages: 1,
    hasMore: false,
  });
  const [loading, setLoading] = useState(true);
  const [loadError, setLoadError] = useState('');
  const [searchQuery, setSearchQuery] = useState('');
  const [searchInput, setSearchInput] = useState('');
  const usersRequestId = useRef(0);
  const mounted = useRef(true);
  const currentUserRole = String(currentUser?.role || '').toLowerCase();
  const currentUserId = String(currentUser?.id || '');
  const isPrimaryAdminActor = currentUserId === '1' || currentUserRole === 'root';
  const isProtectedAdminUser = (user: User | null) =>
    String(user?.id || '') === '1' ||
    ['admin', 'root'].includes(String(user?.role || '').toLowerCase());
  const getEditRestrictionMessage = (user: User) =>
    currentUserId !== String(user.id) && !isPrimaryAdminActor && isProtectedAdminUser(user)
      ? 'System owner permission is required to edit this protected account'
      : '';
  const isDeleteBlocked = (user: User) =>
    currentUserId === String(user.id) || (!isPrimaryAdminActor && isProtectedAdminUser(user));
  const getDeleteRestrictionMessage = (user: User) =>
    currentUserId === String(user.id)
      ? 'You cannot delete yourself'
      : String(user.id) === '1'
        ? 'The Super Admin account cannot be deleted'
        : 'System owner permission is required to delete this protected account';
  const isRoleChangeBlocked = (user: User | null) =>
    currentUserId === String(user?.id || '') ||
    (!isPrimaryAdminActor && isProtectedAdminUser(user)) ||
    String(user?.role || '').toLowerCase() === 'root';

  const [isSubmitting, setIsSubmitting] = useState(false);
  const userMutationInFlight = useRef(false);
  const [updatingUserId, setUpdatingUserId] = useState<string | null>(null);

  const fetchUsersPage = useCallback(
    async (page: number, filters?: { search?: string }) => {
      const requestId = ++usersRequestId.current;
      setLoading(true);
      setLoadError('');

      const params = new URLSearchParams({
        page: String(page),
        limit: String(itemsPerPage),
      });
      if (filters?.search) params.set('search', filters.search);

      try {
        const res = await vonFetch(
          selfOnly ? API.ownAccount : `${API.getUsers}?${params.toString()}`
        );
        if (!res.ok) {
          throw new Error('Failed to fetch users');
        }

        const data = await res.json();
        if (requestId !== usersRequestId.current) return;
        if (selfOnly) {
          if (!data.success || !data.user || String(data.user.id) !== currentUserId)
            throw Error('Own account could not be verified.');
          setPageUsers([data.user]);
          setMeta({ page: 1, limit: 1, total: 1, totalPages: 1, hasMore: false });
          setCurrentPage(1);
          return;
        }

        const resolvedPage = Number(data?.meta?.page || page);
        setPageUsers(Array.isArray(data?.users) ? data.users : []);
        setMeta({
          page: resolvedPage,
          limit: Number(data?.meta?.limit || itemsPerPage),
          total: Number(data?.meta?.total || 0),
          totalPages: Math.max(1, Number(data?.meta?.totalPages || 1)),
          hasMore: Boolean(data?.meta?.hasMore),
        });
        setCurrentPage(resolvedPage);
      } catch (error) {
        if (requestId === usersRequestId.current) {
          console.warn('Failed to fetch users:', error);
          if (selfOnly) setLoadError('Your account could not be loaded. Retry before editing.');
          setPageUsers([]);
          setMeta({
            page: 1,
            limit: itemsPerPage,
            total: 0,
            totalPages: 1,
            hasMore: false,
          });
          setCurrentPage(1);
        }
      } finally {
        if (requestId === usersRequestId.current) {
          setLoading(false);
        }
      }
    },
    [selfOnly, currentUserId]
  );

  useEffect(() => {
    void fetchUsersPage(1, { search: searchQuery || undefined });
  }, [fetchUsersPage, searchQuery]);

  useEffect(() => {
    mounted.current = true;
    return () => {
      mounted.current = false;
      usersRequestId.current += 1;
    };
  }, []);

  const handlePageChange = (page: number) => {
    if (page < 1 || page > meta.totalPages) {
      return;
    }

    void fetchUsersPage(page, { search: searchQuery || undefined });
  };

  const handleSearch = (e: React.FormEvent) => {
    e.preventDefault();
    setSearchQuery(searchInput.trim());
  };

  const clearSearch = () => {
    setSearchInput('');
    setSearchQuery('');
  };

  const handleSubmit = async (e: React.FormEvent) => {
    e.preventDefault();
    if (selfOnly) return;

    // Validate password
    const pwdError = validatePassword(newUser.password);
    if (pwdError) {
      setPasswordError(pwdError);
      return;
    }

    if (isSubmitting) return;
    setIsSubmitting(true);

    try {
      const success = await onAddUser({
        id: Date.now().toString(),
        ...newUser,
      });

      if (success !== false) {
        setIsFormOpen(false);
        setNewUser({
          username: '',
          display_name: '',
          email: '',
          role: 'Writer',
          password: '',
          avatar: '',
        });
        setPasswordError(null);
        await fetchUsersPage(1, { search: searchQuery || undefined });
      }
    } catch (e) {
      console.error(e);
    } finally {
      setIsSubmitting(false);
    }
  };

  const openEditModal = (user: User) => {
    if (selfOnly && String(user.id) !== currentUserId) return;
    const restrictionMessage = getEditRestrictionMessage(user);
    if (restrictionMessage) {
      toast.error(restrictionMessage);
      return;
    }

    setEditingUser(user);
    setCurrentPassword('');
    setEditForm({
      username: user.username,
      display_name: user.display_name || '',
      email: user.email,
      role: user.role,
      password: '',
      avatar: user.avatar || '',
    });
  };

  const handleEditSubmit = async (e: React.FormEvent) => {
    e.preventDefault();
    if (selfOnly) {
      if (!editingUser || String(editingUser.id) !== currentUserId || userMutationInFlight.current)
        return;
      const invalidPassword = editForm.password ? validatePassword(editForm.password) : null;
      if (invalidPassword || (editForm.password && !currentPassword)) {
        setEditPasswordError(invalidPassword || 'Current password is required.');
        return;
      }
      userMutationInFlight.current = true;
      setUpdatingUserId(currentUserId);
      try {
        const response = await vonFetch(API.updateProfile, {
          method: 'POST',
          headers: { 'Content-Type': 'application/json' },
          body: JSON.stringify({
            id: currentUserId,
            ownAccount: true,
            expectedUserId: currentUserId,
            display_name: editForm.display_name,
            avatar: editForm.avatar,
            bio: editingUser.bio || '',
            ...(editForm.password
              ? { current_password: currentPassword, new_password: editForm.password }
              : {}),
          }),
        });
        const data = await response.json();
        if (!mounted.current) return;
        if (!response.ok || data.success !== true) {
          toast.error(data.error || 'Account changes were not saved.');
          return;
        }
        if (editForm.password) {
          // Password-bound sessions are deliberately revoked by the server.
          window.location.assign(`${BASE_PATH}login?reason=password-updated`);
          return;
        }
        onUpdateOwnAccount?.({
          id: currentUserId,
          display_name: data.user?.display_name ?? editForm.display_name,
          avatar: data.user?.avatar ?? editForm.avatar,
          bio: data.user?.bio ?? editingUser.bio,
        });
        await fetchUsersPage(1);
        if (!mounted.current) return;
        setEditingUser(null);
        setCurrentPassword('');
        setEditPasswordError(null);
        toast.success('Your account was updated.');
      } catch {
        if (mounted.current) toast.error('Account changes were not confirmed. Please retry.');
      } finally {
        userMutationInFlight.current = false;
        if (mounted.current) setUpdatingUserId(null);
      }
      return;
    }

    // Validate password if provided
    if (editForm.password) {
      const pwdError = validatePassword(editForm.password);
      if (pwdError) {
        setEditPasswordError(pwdError);
        return;
      }
    }

    if (editingUser && onUpdateUser) {
      const hasChanges =
        editForm.username !== editingUser.username ||
        editForm.display_name !== (editingUser.display_name || '') ||
        editForm.email !== editingUser.email ||
        editForm.role !== editingUser.role ||
        editForm.avatar !== (editingUser.avatar || '') ||
        editForm.password !== '';

      if (!hasChanges) {
        toast('No changes detected.');
        return;
      }

      if (userMutationInFlight.current) {
        return;
      }
      userMutationInFlight.current = true;
      setUpdatingUserId(String(editingUser.id));

      try {
        const updateData: User = {
          ...editingUser,
          username: editForm.username,
          display_name: editForm.display_name,
          email: editForm.email,
          role: editForm.role,
          avatar: editForm.avatar,
        };
        if (editForm.password) {
          updateData.password = editForm.password;
        }
        const success = await onUpdateUser(updateData);
        if (success === false) {
          return;
        }
        await fetchUsersPage(currentPage, { search: searchQuery || undefined });
        setEditingUser(null);
        setEditPasswordError(null);
      } finally {
        userMutationInFlight.current = false;
        setUpdatingUserId(null);
      }
    }
  };

  const handleApproveEmail = async (user: User) => {
    if (selfOnly || !onUpdateUser || !isPrimaryAdminActor || !user.has_pending_verification) {
      return;
    }

    if (userMutationInFlight.current) {
      return;
    }
    userMutationInFlight.current = true;
    setUpdatingUserId(String(user.id));
    try {
      const success = await onUpdateUser({
        ...user,
        approve_email: true,
      });
      if (success === false) {
        return;
      }
      await fetchUsersPage(currentPage, { search: searchQuery || undefined });
    } finally {
      userMutationInFlight.current = false;
      setUpdatingUserId(null);
    }
  };

  const confirmDelete = async () => {
    if (selfOnly) return;
    if (deleteConfirmUser) {
      if (isDeleteBlocked(deleteConfirmUser)) {
        toast.error(getDeleteRestrictionMessage(deleteConfirmUser));
        setDeleteConfirmUser(null);
        return;
      }
      const success = await onDeleteUser(deleteConfirmUser.id);
      if (success !== false) {
        await fetchUsersPage(currentPage, { search: searchQuery || undefined });
      }
      setDeleteConfirmUser(null);
    }
  };

  const renderUserActions = (user: User, mobile = false) => (
    <div
      className={`flex flex-wrap items-center gap-2 ${mobile ? 'justify-start' : 'justify-end'}`}
    >
      {!selfOnly && isPrimaryAdminActor && user.has_pending_verification && (
        <button
          type="button"
          onClick={() => handleApproveEmail(user)}
          disabled={updatingUserId !== null}
          className="min-h-11 rounded-lg px-3 py-2 text-sm text-emerald-600 hover:bg-emerald-50 disabled:cursor-wait disabled:opacity-50 dark:hover:bg-emerald-900/30"
          title="Approve Email"
        >
          {updatingUserId === String(user.id) ? 'Approving...' : 'Approve Email'}
        </button>
      )}
      <button
        type="button"
        onClick={() => openEditModal(user)}
        className={`flex min-h-11 items-center gap-1 rounded-lg px-3 py-2 text-sm ${
          getEditRestrictionMessage(user)
            ? 'cursor-not-allowed bg-slate-100 text-slate-400 dark:bg-admin-hover dark:text-gray-400'
            : 'admin-action-edit text-blue-600 hover:bg-blue-50 dark:hover:bg-admin-hover-strong/30 dark:text-gray-200'
        }`}
        title={getEditRestrictionMessage(user) || 'Edit User'}
      >
        <Pencil size={14} />
        Edit
      </button>
      {selfOnly ? null : isDeleteBlocked(user) ? (
        <button
          type="button"
          onClick={() => toast.error(getDeleteRestrictionMessage(user))}
          className="flex min-h-11 cursor-not-allowed items-center gap-1 rounded-lg border border-slate-200 bg-slate-100 px-3 py-2 text-xs font-medium text-slate-400 dark:border-admin-border-strong dark:bg-admin-hover dark:text-gray-400"
          title={getDeleteRestrictionMessage(user)}
        >
          {currentUserId === String(user.id) ? <UserIcon size={12} /> : <Shield size={12} />}
          {currentUserId === String(user.id) ? 'Yourself' : 'Protected'}
        </button>
      ) : (
        <button
          type="button"
          onClick={() => setDeleteConfirmUser(user)}
          className="admin-action-delete flex min-h-11 items-center gap-1 rounded-lg px-3 py-2 text-sm text-red-600 hover:bg-red-50 dark:hover:bg-red-900/30"
          title="Delete User"
        >
          <Trash2 size={14} />
          Delete
        </button>
      )}
    </div>
  );

  return (
    <div className="space-y-6 animate-fade-in">
      <div className="flex flex-col justify-between gap-4 sm:flex-row sm:items-center">
        <div className="flex flex-col gap-2">
          <h2 className="text-2xl font-bold text-slate-800 dark:text-white">
            {selfOnly ? 'Your Account' : 'User Management'}
          </h2>
          <p className="text-slate-500 text-sm dark:text-gray-400">
            {selfOnly
              ? 'Manage your own account and private AI key.'
              : 'Add moderators or writers to help manage the site (' + meta.total + ' total).'}
          </p>
          {searchQuery && (
            <div className="flex items-center gap-2 text-sm">
              <span className="text-slate-500 dark:text-gray-400">Filters:</span>
              <button
                onClick={clearSearch}
                className="flex items-center gap-1 rounded-full bg-purple-100 px-2 py-0.5 text-purple-700 transition-colors hover:bg-purple-200 dark:bg-purple-900/30 dark:text-purple-300 dark:hover:bg-purple-900/50"
              >
                <Search size={12} />
                <span>Search: "{searchQuery}"</span>
                <span className="font-bold">×</span>
              </button>
            </div>
          )}
        </div>
        <div className="flex flex-wrap gap-3">
          {onToggleScope && (
            <button
              type="button"
              onClick={onToggleScope}
              className="min-h-11 rounded-lg border border-slate-300 px-4 py-2 text-sm text-slate-700 dark:border-admin-border dark:text-slate-300"
            >
              {selfOnly ? 'Manage Users' : 'My Account'}
            </button>
          )}
          {!selfOnly && (
            <button
              type="button"
              onClick={() => setIsFormOpen(true)}
              className="flex min-h-11 w-full items-center justify-center gap-2 rounded-lg bg-blue-600 px-4 py-2 text-white shadow-lg shadow-blue-500/30 transition-colors hover:bg-blue-700 sm:w-auto dark:bg-admin-hover dark:shadow-none dark:hover:bg-admin-hover-strong"
            >
              <Plus size={18} />
              <span>Add User</span>
            </button>
          )}
        </div>
      </div>

      {selfOnly && loadError && (
        <div role="alert" className="text-sm text-red-600 dark:text-red-400">
          {loadError}{' '}
          <button type="button" className="underline" onClick={() => void fetchUsersPage(1)}>
            Retry
          </button>
        </div>
      )}
      {!selfOnly && (
        <form onSubmit={handleSearch} className="flex gap-2">
          <div className="relative flex-1 max-w-md">
            <Search
              size={16}
              className="absolute left-3 top-1/2 -translate-y-1/2 text-slate-400 dark:text-gray-400"
            />
            <input
              aria-label="Add User"
              id="usermanager-310"
              name="usermanager310"
              type="text"
              value={searchInput}
              onChange={(e) => setSearchInput(e.target.value)}
              placeholder="Search users..."
              className="w-full rounded-lg border border-slate-200 bg-white py-2 pl-9 pr-4 text-sm text-slate-900 placeholder-slate-400 focus:border-primary-500 focus:outline-hidden focus:ring-2 focus:ring-primary-500/20 dark:border-admin-border dark:bg-admin-panel dark:text-white"
            />
          </div>
          <button
            type="submit"
            className="rounded-lg bg-slate-100 px-4 py-2 text-sm text-slate-700 transition-colors hover:bg-slate-200 dark:bg-admin-hover dark:text-slate-300 dark:hover:bg-admin-hover-strong"
          >
            Search
          </button>
          {searchQuery && (
            <button
              type="button"
              onClick={clearSearch}
              className="px-3 py-2 text-sm text-slate-500 hover:text-slate-700 dark:hover:text-slate-300 dark:text-gray-400"
            >
              Clear
            </button>
          )}
        </form>
      )}

      {/* Add New User Form */}
      {!selfOnly && isFormOpen && (
        <div className="bg-slate-50 dark:bg-admin-canvas border border-slate-200 dark:border-white/10 p-6 rounded-xl animate-fade-in">
          <h3 className="font-bold mb-4 text-slate-800 dark:text-white">Register New User</h3>
          <form onSubmit={handleSubmit} className="grid grid-cols-1 md:grid-cols-2 gap-4">
            <input
              id="username"
              name="username"
              aria-label="Username"
              required
              type="text"
              placeholder="Username"
              className="p-2.5 rounded-lg border border-slate-300 dark:border-admin-border bg-white dark:bg-admin-panel dark:text-white"
              value={newUser.username}
              onChange={(e) => setNewUser({ ...newUser, username: e.target.value })}
            />
            <input
              aria-label="Display name / Pen name"
              id="display-name-pen-name"
              name="displayNamePenName"
              type="text"
              placeholder="Display name / Pen name"
              className="p-2.5 rounded-lg border border-slate-300 dark:border-admin-border bg-white dark:bg-admin-panel dark:text-white"
              value={newUser.display_name}
              onChange={(e) => setNewUser({ ...newUser, display_name: e.target.value })}
            />
            <input
              aria-label="Email"
              id="email"
              name="email"
              required
              type="email"
              placeholder="Email"
              className="p-2.5 rounded-lg border border-slate-300 dark:border-admin-border bg-white dark:bg-admin-panel dark:text-white"
              value={newUser.email}
              onChange={(e) => setNewUser({ ...newUser, email: e.target.value })}
            />
            <input
              id="password-8-chars-a-z-0-9"
              name="password8CharsAZ09"
              aria-label="Password (8+ chars, A-Z, 0-9, !@#)"
              required
              type="password"
              placeholder="Password (8+ chars, A-Z, 0-9, !@#)"
              className={`p-2.5 rounded-lg border ${passwordError ? 'border-red-500' : 'border-slate-300 dark:border-admin-border'} bg-white dark:bg-admin-panel dark:text-white`}
              value={newUser.password}
              onChange={(e) => {
                setNewUser({ ...newUser, password: e.target.value });
                setPasswordError(validatePassword(e.target.value));
              }}
            />
            {passwordError && <p className="text-red-500 text-xs md:col-span-2">{passwordError}</p>}
            <input
              aria-label="Avatar URL (Optional)"
              id="avatar-url-optional"
              name="avatarUrlOptional"
              type="text"
              placeholder="Avatar URL (Optional)"
              className="p-2.5 rounded-lg border border-slate-300 dark:border-admin-border bg-white dark:bg-admin-panel dark:text-white"
              value={newUser.avatar}
              onChange={(e) => setNewUser({ ...newUser, avatar: e.target.value })}
            />
            <select
              id="usermanager-375"
              name="usermanager375"
              aria-label="Selection"
              className="p-2.5 rounded-lg border border-slate-300 dark:border-admin-border bg-white dark:bg-admin-panel dark:text-white"
              value={newUser.role}
              onChange={(e) => setNewUser({ ...newUser, role: e.target.value as UserRole })}
            >
              <option value="Member">Member</option>
              <option value="Writer">Writer</option>
              <option value="Moderator">Moderator</option>
              {isPrimaryAdminActor && <option value="Admin">Admin</option>}
            </select>
            <div className="md:col-span-2 flex justify-end gap-2 mt-2">
              <button
                type="button"
                onClick={() => setIsFormOpen(false)}
                disabled={isSubmitting}
                className="px-4 py-2 text-slate-600 dark:text-slate-300 hover:bg-slate-200 dark:hover:bg-admin-hover rounded-lg disabled:opacity-50"
              >
                Cancel
              </button>
              <button
                type="submit"
                disabled={isSubmitting}
                className="px-4 py-2 bg-blue-600 text-white rounded-lg hover:bg-blue-700 transition-colors shadow-lg shadow-blue-500/30 disabled:opacity-50 flex items-center gap-2 dark:bg-admin-hover dark:hover:bg-admin-hover-strong dark:shadow-none"
              >
                {isSubmitting && (
                  <div className="w-4 h-4 border-2 border-white border-t-transparent rounded-full animate-spin"></div>
                )}
                {isSubmitting ? 'Saving...' : 'Save User'}
              </button>
            </div>
          </form>
        </div>
      )}

      {/* Edit User Modal - Portal to body to bypass stacking context */}
      {editingUser && (
        <AdminModal
          isOpen
          onClose={() => setEditingUser(null)}
          ariaLabel="Edit user"
          className="w-full max-w-5xl"
        >
          <div className="flex max-h-[calc(100dvh-1.5rem)] w-full flex-col overflow-hidden rounded-2xl bg-white shadow-2xl dark:bg-admin-panel sm:max-h-[90dvh]">
            <div className="flex shrink-0 items-center justify-between gap-4 border-b border-slate-200 bg-slate-50 px-4 py-4 dark:border-admin-border dark:bg-admin-inset sm:px-6">
              <div className="flex min-w-0 items-center gap-3">
                <span className="hidden h-11 w-11 shrink-0 items-center justify-center rounded-xl bg-blue-50 text-blue-600 dark:bg-admin-hover-strong/40 dark:text-blue-300 sm:flex">
                  <UserIcon size={22} />
                </span>
                <div className="min-w-0">
                  <h3 className="text-lg font-bold text-slate-800 dark:text-white">Edit User</h3>
                  <p className="mt-1 text-xs text-slate-500 dark:text-gray-400">
                    Profile details and account access
                  </p>
                </div>
              </div>
              <button
                type="button"
                onClick={() => setEditingUser(null)}
                className="flex h-11 w-11 items-center justify-center rounded-full text-slate-400 hover:bg-slate-100 hover:text-slate-600 dark:hover:bg-admin-hover dark:hover:text-slate-300 dark:text-gray-400"
                aria-label="Close user editor"
              >
                <X size={20} />
              </button>
            </div>
            <form
              onSubmit={handleEditSubmit}
              className="flex min-h-0 flex-1 flex-col overflow-hidden"
            >
              <div className="min-h-0 flex-1 space-y-6 overflow-y-auto p-4 sm:p-6">
                <div className="flex min-w-0 items-center gap-4">
                  <div className="h-14 w-14 shrink-0 overflow-hidden rounded-full border-2 border-slate-100 bg-slate-200 dark:border-admin-border-strong dark:bg-admin-hover">
                    <SafeImage
                      src={editForm.avatar}
                      alt={editForm.username}
                      className="w-full h-full object-cover"
                      fallback={
                        <Gravatar
                          email={editForm.email || editForm.username}
                          alt={editForm.display_name || editForm.username}
                          size={100}
                          className="w-full h-full object-cover"
                          default="identicon"
                        />
                      }
                    />
                  </div>
                  <div className="min-w-0">
                    <p className="truncate font-semibold text-slate-800 dark:text-white">
                      {editForm.display_name || editForm.username}
                    </p>
                    <p className="mt-1 truncate text-xs text-slate-500 dark:text-gray-400">
                      @{editForm.username}
                    </p>
                  </div>
                </div>
                <section aria-label="User profile details">
                  <h4 className="mb-4 flex items-center gap-2 text-xs font-semibold uppercase tracking-wider text-slate-500 dark:text-gray-400">
                    <UserIcon size={15} className="text-blue-600 dark:text-blue-300" /> Profile
                  </h4>
                  <div className="grid min-w-0 grid-cols-1 gap-5 sm:grid-cols-2 sm:gap-x-6">
                    <div className="min-w-0">
                      <label
                        htmlFor="usermanager-455"
                        className="mb-2 block text-sm font-medium text-slate-700 dark:text-slate-300"
                      >
                        Username
                      </label>
                      <input
                        aria-label="Username"
                        id="usermanager-455"
                        name="usermanager455"
                        type="text"
                        disabled={selfOnly}
                        className="min-h-11 w-full min-w-0 rounded-xl border border-slate-300 bg-white px-3 py-2.5 text-base text-slate-900 dark:border-admin-border-strong dark:bg-admin-inset dark:text-white sm:text-sm"
                        value={editForm.username}
                        onChange={(e) => setEditForm({ ...editForm, username: e.target.value })}
                      />
                    </div>
                    <div className="min-w-0">
                      <label
                        htmlFor="edit-display-name-pen-name"
                        className="mb-2 block text-sm font-medium text-slate-700 dark:text-slate-300"
                      >
                        Display name / Pen name
                      </label>
                      <input
                        aria-label="Display name / Pen name"
                        id="edit-display-name-pen-name"
                        name="editDisplayNamePenName"
                        type="text"
                        placeholder="Optional public byline"
                        className="min-h-11 w-full min-w-0 rounded-xl border border-slate-300 bg-white px-3 py-2.5 text-base text-slate-900 dark:border-admin-border-strong dark:bg-admin-inset dark:text-white sm:text-sm"
                        value={editForm.display_name}
                        onChange={(e) => setEditForm({ ...editForm, display_name: e.target.value })}
                      />
                    </div>
                    <div className="min-w-0">
                      <label
                        htmlFor="usermanager-466"
                        className="mb-2 block text-sm font-medium text-slate-700 dark:text-slate-300"
                      >
                        Email
                      </label>
                      <input
                        id="usermanager-466"
                        name="usermanager466"
                        aria-label="Email"
                        type="email"
                        disabled={selfOnly}
                        className="min-h-11 w-full min-w-0 rounded-xl border border-slate-300 bg-white px-3 py-2.5 text-base text-slate-900 dark:border-admin-border-strong dark:bg-admin-inset dark:text-white sm:text-sm"
                        value={editForm.email}
                        onChange={(e) => setEditForm({ ...editForm, email: e.target.value })}
                      />
                    </div>
                    <div className="min-w-0">
                      <label
                        htmlFor="https"
                        className="mb-2 block text-sm font-medium text-slate-700 dark:text-slate-300"
                      >
                        Avatar URL
                      </label>
                      <input
                        id="https"
                        name="https"
                        aria-label="https://..."
                        type="text"
                        placeholder="https://..."
                        className="min-h-11 w-full min-w-0 rounded-xl border border-slate-300 bg-white px-3 py-2.5 text-base text-slate-900 dark:border-admin-border-strong dark:bg-admin-inset dark:text-white sm:text-sm"
                        value={editForm.avatar}
                        onChange={(e) => setEditForm({ ...editForm, avatar: e.target.value })}
                      />
                    </div>
                  </div>
                </section>
                <section
                  aria-label="User account access"
                  className="border-t border-slate-200 pt-5 dark:border-admin-border"
                >
                  <h4 className="mb-4 flex items-center gap-2 text-xs font-semibold uppercase tracking-wider text-slate-500 dark:text-gray-400">
                    <Shield size={15} className="text-blue-600 dark:text-blue-300" /> Account access
                  </h4>
                  <div className="grid min-w-0 grid-cols-1 gap-5 sm:grid-cols-2 sm:gap-x-6">
                    {!selfOnly && (
                      <div className="min-w-0">
                        <label
                          htmlFor="edit-user-role"
                          className="mb-2 block text-sm font-medium text-slate-700 dark:text-slate-300"
                        >
                          Role
                        </label>
                        <select
                          id="edit-user-role"
                          name="editUserRole"
                          aria-label="Role"
                          className={`min-h-11 w-full min-w-0 rounded-xl border border-slate-300 bg-white px-3 py-2.5 text-base text-slate-900 dark:border-admin-border-strong dark:bg-admin-inset dark:text-white sm:text-sm ${
                            isRoleChangeBlocked(editingUser) ? 'opacity-50 cursor-not-allowed' : ''
                          }`}
                          value={editForm.role}
                          onChange={(e) =>
                            setEditForm({ ...editForm, role: e.target.value as UserRole })
                          }
                          disabled={isRoleChangeBlocked(editingUser)}
                          title={
                            currentUser?.id == editingUser?.id
                              ? 'You cannot change your own role'
                              : String(editingUser?.role || '').toLowerCase() === 'root'
                                ? 'Root role cannot be changed here'
                                : !isPrimaryAdminActor && isProtectedAdminUser(editingUser)
                                  ? 'System owner permission is required to change this protected role'
                                  : ''
                          }
                        >
                          <option value="Member">Member</option>
                          <option value="Writer">Writer</option>
                          <option value="Moderator">Moderator</option>
                          {(isPrimaryAdminActor || editForm.role === 'Admin') && (
                            <option value="Admin">Admin</option>
                          )}
                        </select>
                      </div>
                    )}
                    <div className="min-w-0">
                      <label
                        htmlFor="8-chars-a-z-0-9"
                        className="mb-2 block text-sm font-medium text-slate-700 dark:text-slate-300"
                      >
                        New Password
                      </label>
                      <input
                        id="8-chars-a-z-0-9"
                        name="8CharsAZ09"
                        aria-label="8+ chars, A-Z, 0-9, !@#"
                        type="password"
                        placeholder="8+ chars, A-Z, 0-9, !@#"
                        className={`min-h-11 w-full min-w-0 rounded-xl border px-3 py-2.5 text-base text-slate-900 ${editPasswordError ? 'border-red-500' : 'border-slate-300 dark:border-admin-border-strong'} bg-white dark:bg-admin-inset dark:text-white sm:text-sm`}
                        value={editForm.password}
                        onChange={(e) => {
                          setEditForm({ ...editForm, password: e.target.value });
                          if (e.target.value)
                            setEditPasswordError(validatePassword(e.target.value));
                          else setEditPasswordError(null);
                        }}
                      />
                      <p className="mt-2 text-xs text-slate-500 dark:text-gray-400">
                        Leave blank to keep the current password.
                      </p>
                      {editPasswordError && (
                        <p className="text-red-500 text-xs mt-1">{editPasswordError}</p>
                      )}
                      {selfOnly && (
                        <div className="mt-4">
                          <label
                            htmlFor="own-current-password"
                            className="mb-2 block text-sm font-medium text-slate-700 dark:text-slate-300"
                          >
                            Current password
                          </label>
                          <input
                            id="own-current-password"
                            type="password"
                            autoComplete="current-password"
                            value={currentPassword}
                            onChange={(event) => setCurrentPassword(event.target.value)}
                            className="min-h-11 w-full rounded-xl border border-slate-300 bg-white px-3 py-2.5 text-slate-900 dark:border-admin-border-strong dark:bg-admin-inset dark:text-white"
                          />
                        </div>
                      )}
                    </div>
                  </div>
                </section>
                {String(editingUser.id) === currentUserId && (
                  <PersonalAiKey key={currentUserId} userId={currentUserId} />
                )}
              </div>
              <div className="admin-safe-bottom flex shrink-0 items-center justify-between gap-4 border-t border-slate-200 bg-slate-50 px-4 py-4 dark:border-admin-border dark:bg-admin-inset sm:px-6">
                <p className="hidden text-xs text-slate-500 dark:text-gray-400 sm:block">
                  Review changes before saving.
                </p>
                <div className="flex w-full items-center justify-end gap-3 sm:w-auto">
                  <button
                    type="button"
                    onClick={() => setEditingUser(null)}
                    className="min-h-11 flex-1 rounded-xl border border-slate-300 bg-white px-4 py-2 text-sm font-medium text-slate-600 hover:bg-slate-100 dark:border-admin-border-strong dark:bg-admin-hover dark:text-slate-300 dark:hover:bg-admin-inset sm:flex-none"
                  >
                    Cancel
                  </button>
                  <button
                    type="submit"
                    disabled={updatingUserId !== null}
                    className="min-h-11 flex-1 whitespace-nowrap rounded-xl bg-blue-600 px-4 py-2 text-sm font-semibold text-white transition-colors hover:bg-blue-700 disabled:cursor-wait disabled:opacity-50 sm:flex-none dark:bg-admin-hover dark:hover:bg-admin-hover-strong"
                  >
                    {updatingUserId === String(editingUser.id) ? 'Saving...' : 'Save Changes'}
                  </button>
                </div>
              </div>
            </form>
          </div>
        </AdminModal>
      )}

      {/* Delete Confirm Modal - Portal to body */}
      {deleteConfirmUser && (
        <AdminModal
          isOpen
          onClose={() => setDeleteConfirmUser(null)}
          ariaLabel="Delete user"
          className="w-full max-w-sm"
        >
          <div className="w-full rounded-2xl bg-white p-4 text-center shadow-2xl dark:bg-admin-panel sm:p-6">
            <div className="w-16 h-16 rounded-full bg-red-100 dark:bg-red-900/30 flex items-center justify-center mx-auto mb-4">
              <AlertTriangle className="text-red-500" size={32} />
            </div>
            <h3 className="text-lg font-bold text-slate-800 dark:text-white mb-2">Delete User?</h3>
            <p className="text-slate-500 dark:text-gray-400 mb-6">
              Are you sure you want to delete{' '}
              <strong className="text-slate-800 dark:text-white">
                {deleteConfirmUser.username}
              </strong>
              ? This action cannot be undone. Posts and pages are kept with this user's author
              credit, without a profile link.
            </p>
            <div className="flex flex-col-reverse justify-center gap-3 sm:flex-row">
              <button
                onClick={() => setDeleteConfirmUser(null)}
                className="min-h-11 w-full px-4 py-2 text-slate-600 dark:text-slate-300 hover:bg-slate-100 dark:hover:bg-admin-hover rounded-lg sm:w-auto"
              >
                Cancel
              </button>
              <button
                onClick={confirmDelete}
                className="min-h-11 w-full px-4 py-2 bg-red-600 text-white rounded-lg hover:bg-red-700 sm:w-auto"
              >
                Delete
              </button>
            </div>
          </div>
        </AdminModal>
      )}

      {/* Users Table */}
      <div className="bg-white dark:bg-admin-panel rounded-xl shadow-xs border border-slate-200 dark:border-admin-border overflow-hidden">
        {loading ? (
          <div className="flex items-center justify-center py-12">
            <Loader2 size={20} className="animate-spin text-primary-600" />
            <span className="ml-3 text-sm text-slate-500 dark:text-gray-400">Loading...</span>
          </div>
        ) : pageUsers.length > 0 ? (
          <>
            <div className="divide-y divide-slate-100 dark:divide-admin-border sm:hidden">
              {pageUsers.map((user) => (
                <article key={user.id} className="space-y-3 p-4">
                  <div className="flex items-start gap-3">
                    <div className="h-12 w-12 shrink-0 overflow-hidden rounded-full border border-slate-300 bg-slate-200 dark:border-admin-border-strong dark:bg-admin-hover">
                      <SafeImage
                        src={user.avatar}
                        alt={user.username}
                        className="h-full w-full object-cover"
                        fallback={
                          <Gravatar
                            email={user.email || user.username}
                            alt={user.display_name || user.username}
                            size={100}
                            className="h-full w-full object-cover"
                            default="identicon"
                          />
                        }
                      />
                    </div>
                    <div className="min-w-0 flex-1">
                      <div className="flex flex-wrap items-center gap-2">
                        <h3 className="truncate font-semibold text-slate-900 dark:text-white">
                          {user.display_name || user.username}
                        </h3>
                        <span
                          className={`inline-flex rounded-full px-2.5 py-0.5 text-xs font-bold ${
                            String(user.id) === '1'
                              ? 'bg-red-100 text-red-700 dark:bg-red-900/30 dark:text-red-400'
                              : user.role === 'Admin'
                                ? 'bg-purple-100 text-purple-700 dark:bg-purple-900/30 dark:text-purple-400'
                                : user.role === 'Moderator'
                                  ? 'bg-blue-100 text-blue-700 dark:bg-blue-900/30 dark:text-blue-400'
                                  : user.role === 'Member'
                                    ? 'bg-slate-100 text-slate-700 dark:bg-admin-canvas/30 dark:text-slate-400'
                                    : 'bg-green-100 text-green-700 dark:bg-green-900/30 dark:text-green-400'
                          }`}
                        >
                          {getUserDisplayRole(user)}
                        </span>
                      </div>
                      {user.display_name && (
                        <p className="truncate text-xs text-slate-400 dark:text-gray-400">
                          @{user.username}
                        </p>
                      )}
                      <p className="break-all text-xs text-slate-500 dark:text-gray-400">
                        {user.email}
                      </p>
                      {user.has_pending_verification && (
                        <span className="mt-1 inline-flex rounded-full bg-amber-100 px-2 py-0.5 text-[11px] font-bold text-amber-700 dark:bg-amber-500/10 dark:text-amber-300">
                          Email pending
                        </span>
                      )}
                    </div>
                  </div>
                  {renderUserActions(user, true)}
                </article>
              ))}
            </div>
            <div className="hidden overflow-x-auto sm:block">
              <table className="w-full min-w-180 text-left">
                <thead className="bg-slate-50 dark:bg-admin-canvas/50 text-xs uppercase text-slate-500 font-medium dark:text-gray-400">
                  <tr>
                    <th className="px-6 py-4">Profile</th>
                    <th className="px-6 py-4">User</th>
                    <th className="px-6 py-4">Role</th>
                    <th className="px-6 py-4 text-right">Actions</th>
                  </tr>
                </thead>
                <tbody className="divide-y divide-slate-100 dark:divide-admin-border">
                  {pageUsers.map((user) => (
                    <tr
                      key={user.id}
                      className="hover:bg-(--admin-table-row-hover) dark:hover:bg-admin-hover/50"
                    >
                      <td className="px-6 py-4 w-16">
                        <div className="w-10 h-10 rounded-full bg-slate-200 dark:bg-admin-hover overflow-hidden border border-slate-300 dark:border-admin-border-strong">
                          <SafeImage
                            src={user.avatar}
                            alt={user.username}
                            className="w-full h-full object-cover"
                            fallback={
                              <Gravatar
                                email={user.email || user.username}
                                alt={user.display_name || user.username}
                                size={100}
                                className="w-full h-full object-cover"
                                default="identicon"
                              />
                            }
                          />
                        </div>
                      </td>
                      <td className="px-6 py-4">
                        <div className="font-medium text-slate-900 dark:text-white">
                          {user.display_name || user.username}
                        </div>
                        {user.display_name && (
                          <div className="text-xs text-slate-400 dark:text-gray-400">
                            @{user.username}
                          </div>
                        )}
                        <div className="text-xs text-slate-500 dark:text-gray-400">
                          {user.email}
                        </div>
                        {user.has_pending_verification && (
                          <div className="mt-1 inline-flex rounded-full bg-amber-100 px-2 py-0.5 text-[11px] font-bold text-amber-700 dark:bg-amber-500/10 dark:text-amber-300">
                            Email pending
                          </div>
                        )}
                      </td>
                      <td className="px-6 py-4">
                        <span
                          className={`inline-flex px-2.5 py-0.5 rounded-full text-xs font-bold
                                        ${
                                          String(user.id) === '1'
                                            ? 'bg-red-100 text-red-700 dark:bg-red-900/30 dark:text-red-400'
                                            : user.role === 'Admin'
                                              ? 'bg-purple-100 text-purple-700 dark:bg-purple-900/30 dark:text-purple-400'
                                              : user.role === 'Moderator'
                                                ? 'bg-blue-100 text-blue-700 dark:bg-blue-900/30 dark:text-blue-400'
                                                : user.role === 'Member'
                                                  ? 'bg-slate-100 text-slate-700 dark:bg-admin-canvas/30 dark:text-slate-400'
                                                  : 'bg-green-100 text-green-700 dark:bg-green-900/30 dark:text-green-400'
                                        }`}
                        >
                          {getUserDisplayRole(user)}
                        </span>
                      </td>
                      <td className="px-6 py-4 text-right">{renderUserActions(user)}</td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
          </>
        ) : (
          <div className="p-12 text-center">
            <div className="mx-auto mb-4 flex h-16 w-16 items-center justify-center rounded-full bg-slate-100 dark:bg-admin-hover">
              <UserIcon size={32} className="text-slate-400 dark:text-gray-400" />
            </div>
            <h3 className="mb-2 text-lg font-bold text-slate-900 dark:text-white">
              No users found
            </h3>
            <p className="text-slate-500 dark:text-gray-400">
              {searchQuery ? 'No users matched this search.' : 'No users are available to display.'}
            </p>
          </div>
        )}
      </div>

      {/* Smart Pagination Controls */}
      {!selfOnly && (
        <SmartPagination
          currentPage={currentPage}
          totalPages={meta.totalPages}
          onPageChange={handlePageChange}
          itemsPerPage={itemsPerPage}
          totalItems={meta.total}
        />
      )}
    </div>
  );
};

const UserManager: React.FC<UserManagerProps> = (props) => {
  const [search, setSearch] = useSearchParams();
  const role = String(props.currentUser?.role || '').toLowerCase();
  const canManage = role === 'root' || role === 'admin';
  const selfOnly = !canManage || search.get('account') === 'me';
  return (
    <UserManagerView
      key={`${props.currentUser?.id}:${role}:${selfOnly}`}
      {...props}
      selfOnly={selfOnly}
      onToggleScope={canManage ? () => setSearch(selfOnly ? {} : { account: 'me' }) : undefined}
    />
  );
};

export default UserManager;
