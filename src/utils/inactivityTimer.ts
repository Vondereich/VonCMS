/** Shared by every open tab, so work in one keeps the same signed-in session alive in the others. */
const LAST_ACTIVITY_KEY = 'von_last_activity';
const SHARE_INTERVAL_MS = 5000;

const readSharedActivity = (now: number): number => {
  try {
    const value = Number(localStorage.getItem(LAST_ACTIVITY_KEY));
    // A clock moved backwards must not keep a session open.
    return Number.isFinite(value) && value <= now ? value : 0;
  } catch {
    return 0;
  }
};

/** Calls onExpire once no tab has seen activity for the whole timeout. */
export const createInactivityTimer = (timeoutMs: number, onExpire: () => void) => {
  let lastActivity = 0;
  let lastShared = 0;
  let timeoutId: ReturnType<typeof setTimeout> | undefined;

  const touch = () => {
    lastActivity = Date.now();
    if (Math.abs(lastActivity - lastShared) < SHARE_INTERVAL_MS) return;
    lastShared = lastActivity;
    try {
      localStorage.setItem(LAST_ACTIVITY_KEY, String(lastActivity));
    } catch {
      // Storage can be blocked; this tab still keeps its own time.
    }
  };

  const check = () => {
    const now = Date.now();
    const remaining = Math.max(lastActivity, readSharedActivity(now)) + timeoutMs - now;
    if (remaining <= 0) {
      onExpire();
      return;
    }
    timeoutId = setTimeout(check, remaining);
  };

  touch();
  timeoutId = setTimeout(check, timeoutMs);

  return { touch, stop: () => clearTimeout(timeoutId) };
};
