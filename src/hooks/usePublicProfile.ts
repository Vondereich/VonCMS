import { useState, useEffect, useMemo, useRef } from 'react';
import { User } from '../types';
import { API } from '../config/site.config';
import { vonFetch } from '../utils/api';

interface AdminProfile {
  name?: string;
}

const normalizePublicUser = (data: {
  username: string;
  display_name?: string;
  avatar?: string;
  bio?: string;
}): User => ({
  id: `public:${data.username}`,
  username: data.username,
  display_name: data.display_name || '',
  email: '',
  role: 'Member',
  bio: data.bio || '',
  avatar: data.avatar || '',
});

const publicProfileCache = new Map<string, User>();
export const invalidatePublicProfileCache = (username: string): void => {
  publicProfileCache.delete(username.trim());
};

export const updatePublicProfileCache = (username: string | undefined, updates: Partial<User>) => {
  const key = String(username || '').trim();
  if (!key) return;

  const existing = publicProfileCache.get(key);
  publicProfileCache.set(key, {
    ...(existing || {
      id: updates.id ? String(updates.id) : `public:${key}`,
      username: key,
      email: '',
      role: 'Member',
      bio: '',
      avatar: '',
    }),
    ...updates,
    username: updates.username || existing?.username || key,
    email: existing?.email || '',
    role: existing?.role || 'Member',
  } as User);
};

/**
 * Hook to resolve and fetch public user profiles.
 * Centralizes profile resolution logic used across all themes.
 *
 * Resolution priority:
 * 1. Find in allUsers array
 * 2. Use the fetched or cached profile for this username
 * 3. Fetch from the public API if unresolved
 */
export const usePublicProfile = (
  selectedProfile: string | undefined | null,
  allUsers: User[],
  // Preserve the hook signature for themes using the existing theme SDK.
  _legacySettingsProfile?: AdminProfile
) => {
  const [fetchedProfile, setFetchedProfile] = useState<User | null>(() =>
    selectedProfile ? publicProfileCache.get(selectedProfile) || null : null
  );
  const [isLoading, setIsLoading] = useState(false);
  const [settledUsername, setSettledUsername] = useState<string | null>(() =>
    selectedProfile && publicProfileCache.has(selectedProfile) ? selectedProfile : null
  );
  const hasSettled = settledUsername !== null && settledUsername === selectedProfile;
  const cachedProfile = selectedProfile ? publicProfileCache.get(selectedProfile) : undefined;
  const requestIdRef = useRef(0);

  // Fetch from public API if not found in allUsers
  useEffect(() => {
    if (!selectedProfile) {
      requestIdRef.current += 1;
      setFetchedProfile(null);
      setSettledUsername(null);
      setIsLoading(false);
      return;
    }
    const existsInUsers = allUsers.find((u) => u.username === selectedProfile);
    if (existsInUsers) {
      requestIdRef.current += 1;
      setFetchedProfile(null);
      setSettledUsername(selectedProfile);
      setIsLoading(false);
      return;
    }

    const cachedProfile = publicProfileCache.get(selectedProfile);
    if (cachedProfile) {
      requestIdRef.current += 1;
      setFetchedProfile(cachedProfile);
      setSettledUsername(selectedProfile);
      setIsLoading(false);
      return;
    }

    // Not found in allUsers - fetch from public API
    const requestId = ++requestIdRef.current;
    const abortController = new AbortController();
    setIsLoading(true);
    setFetchedProfile(null);
    setSettledUsername(null);

    vonFetch(`${API.getPublicProfile}?username=${encodeURIComponent(selectedProfile)}`, {
      signal: abortController.signal,
    })
      .then((res) => (res.ok ? res.json() : null))
      .then((data) => {
        if (requestId !== requestIdRef.current) return;
        const user = data?.user;
        if (
          data?.success &&
          typeof user?.username === 'string' &&
          user.username.toLowerCase() === selectedProfile.toLowerCase()
        ) {
          const nextProfile = normalizePublicUser(user);
          publicProfileCache.set(selectedProfile, nextProfile);
          setFetchedProfile(nextProfile);
        } else {
          setFetchedProfile(null);
        }
        setSettledUsername(selectedProfile);
      })
      .catch((err) => {
        if ((err as Error)?.name === 'AbortError') return;
        if (requestId !== requestIdRef.current) return;
        setFetchedProfile(null);
        setSettledUsername(selectedProfile);
      })
      .finally(() => {
        if (requestId === requestIdRef.current) {
          setIsLoading(false);
        }
      });

    return () => {
      requestIdRef.current += 1;
      abortController.abort();
    };
  }, [selectedProfile, allUsers]);

  // Resolve target profile with priority
  const targetProfile = useMemo(() => {
    if (!selectedProfile) return null;

    // 1. Check allUsers
    const fromUsers = allUsers.find((u) => u.username === selectedProfile);
    if (fromUsers) return fromUsers;

    // 2. Check fetched profile
    return (hasSettled ? fetchedProfile : null) ?? cachedProfile ?? null;
  }, [selectedProfile, allUsers, fetchedProfile, cachedProfile, hasSettled]);

  const isPendingProfileFetch = useMemo(() => {
    if (!selectedProfile || targetProfile) return false;
    return !hasSettled;
  }, [selectedProfile, targetProfile, hasSettled]);

  return {
    targetProfile,
    fetchedProfile: hasSettled ? fetchedProfile : null,
    isLoading: isLoading || isPendingProfileFetch,
  };
};

export default usePublicProfile;
