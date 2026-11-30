/**
 * VonCMS Users Hook
 * Handles user management operations
 */
import { useState, useCallback } from 'react';
import { User } from '../types';
import { API } from '../config/site.config';
import { vonFetch } from '../utils/api';
import { getAuthHeader } from '../config/auth.config';
import toast from 'react-hot-toast';
import { getSavedProfileUpdates } from '../utils/profileUtils';
import { invalidatePublicProfileCache } from './usePublicProfile';

export function useUsers(
  currentUser: User | null = null,
  onUpdateCurrentUser?: (updates: Partial<User>) => void
) {
  const [users, setUsers] = useState<User[]>([]);

  // Load users from API
  const loadUsers = useCallback(async () => {
    try {
      const res = await vonFetch(`${API.getUsers}?limit=100`);
      if (res.ok) {
        const data = await res.json();
        const userList = Array.isArray(data) ? data : Array.isArray(data?.users) ? data.users : [];
        setUsers(userList);
      }
    } catch (e) {
      console.warn('Failed to load users', e);
    }
  }, []);

  // Add new user
  const handleAddUser = useCallback(async (newUser: User): Promise<boolean> => {
    // Optimistic Update
    const optimisticNewUser = { ...newUser };
    delete optimisticNewUser.password;
    setUsers((prev) => [...prev, optimisticNewUser]);

    let saved = false;
    try {
      const res = await vonFetch(API.saveUser, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ ...newUser, id: undefined }),
      });
      const data = await res.json().catch(() => ({}));
      if (res.ok) {
        if (data.id) {
          // Replace the temporary ID with the canonical password-free server record.
          setUsers((prev) =>
            prev.map((u) =>
              u.id === optimisticNewUser.id
                ? {
                    ...u,
                    ...(data.user && typeof data.user === 'object' ? data.user : {}),
                    id: data.id,
                  }
                : u
            )
          );
        }
        saved = true;
      } else {
        console.error('Failed to save user:', data.message || data.error || res.statusText);
      }
    } catch (e) {
      console.error('Failed to save user', e);
    }

    if (!saved) {
      toast.error('Failed to save user to server.');
      // Rollback optimistic add
      setUsers((prev) => prev.filter((u) => u.id !== optimisticNewUser.id));
      return false;
    }
    toast.success('User created successfully.');
    return true;
  }, []);

  // Delete user
  const handleDeleteUser = useCallback(
    async (userId: string) => {
      // Find user first for potential rollback
      const userToDelete = users.find((u) => u.id === userId);
      if (!userToDelete) return;

      // Optimistic Delete
      setUsers((prev) => prev.filter((u) => u.id !== userId));

      const del = async (url: string) => {
        return vonFetch(url, {
          method: 'POST',
          headers: {
            'Content-Type': 'application/json',
            ...(getAuthHeader() ? { Authorization: getAuthHeader() } : {}),
          },
          body: JSON.stringify({ id: userId }),
        });
      };

      let deleted = false;
      try {
        const res = await del(API.deleteUser);
        if (res.ok) {
          deleted = true;
        } else {
          const data = await res.json().catch(() => ({}));
          console.error('Failed to delete user:', data.message || data.error || res.statusText);
        }
      } catch (e) {
        console.error('Failed to delete user', e);
      }

      if (!deleted) {
        toast.error('Failed to delete user on server.');
        // FUNCTIONAL ROLLBACK: Re-add the user to the Correct state (preserves other concurrent changes)
        setUsers((prev) => [...prev, userToDelete]);
        return false;
      }
      invalidatePublicProfileCache(userToDelete.username);
      toast.success('User deleted successfully.');
      return true;
    },
    [users]
  );

  // Update user in list
  const handleUpdateUserInList = useCallback(
    async (updatedUser: User) => {
      const previousUser = users.find((u) => u.id === updatedUser.id);
      const optimisticUser = { ...updatedUser };
      delete optimisticUser.password;
      setUsers((prev) => prev.map((u) => (u.id === updatedUser.id ? optimisticUser : u)));

      try {
        const res = await vonFetch(API.saveUser, {
          method: 'POST',
          headers: { 'Content-Type': 'application/json' },
          body: JSON.stringify(updatedUser),
        });
        const data = await res.json();
        if (!res.ok || !data.success) {
          if (previousUser) {
            setUsers((prev) => prev.map((u) => (u.id === previousUser.id ? previousUser : u)));
          }
          console.error('Failed to update user:', data.message || data.error || res.statusText);
          toast.error(data.message || data.error || 'Failed to update user.');
          return false;
        }
        const canonicalUser: User =
          data.user && typeof data.user === 'object' && !Array.isArray(data.user)
            ? { ...(previousUser || optimisticUser), ...data.user }
            : previousUser && data.unchanged
              ? previousUser
              : optimisticUser;
        if (data.unchanged || (data.user && typeof data.user === 'object')) {
          setUsers((prev) => prev.map((u) => (u.id === updatedUser.id ? canonicalUser : u)));
        }
        if (currentUser && String(canonicalUser.id) === String(currentUser.id)) {
          onUpdateCurrentUser?.({
            id: currentUser.id,
            username: canonicalUser.username,
            email: canonicalUser.email,
            ...getSavedProfileUpdates(canonicalUser, {
              display_name: canonicalUser.display_name || '',
              bio: canonicalUser.bio || '',
              avatar: canonicalUser.avatar || '',
            }),
          });
        }
        if (data.unchanged) {
          toast(data.message || 'No changes detected.');
        } else {
          toast.success(data.message || 'User updated successfully.');
        }
        return true;
      } catch (e) {
        if (previousUser) {
          setUsers((prev) => prev.map((u) => (u.id === previousUser.id ? previousUser : u)));
        }
        console.error('Failed to update user:', e);
        toast.error('Failed to update user.');
        return false;
      }
    },
    [users, currentUser, onUpdateCurrentUser]
  );

  return {
    users,
    setUsers,
    loadUsers,
    handleAddUser,
    handleDeleteUser,
    handleUpdateUserInList,
  };
}
