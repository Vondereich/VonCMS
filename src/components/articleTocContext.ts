import { createContext } from 'react';

/**
 * Set around a single post while the owner has the automatic contents box on. After Back or
 * Forward the browser returns to where the reader was, so a #target in the address is left alone.
 */
export const ArticleTocContext = createContext<false | 'visit' | 'return'>(false);
