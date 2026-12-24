import { createContext, useContext } from 'react';

/** True inside ThemeSkeleton, where images show their frame instead of loading a file. */
export const SkeletonContext = createContext(false);
export const useIsSkeleton = () => useContext(SkeletonContext);
