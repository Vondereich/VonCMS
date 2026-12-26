import type { Page, Post } from '../../types';
import { htmlToPlainText } from '../../utils/security';
import { canAutoSaveEditorDraft } from './editorAutosaveUtils';

export const AUTOSAVE_INTERVAL_MS = 60000;
export const SAVE_CONFLICT_MESSAGE =
  'Content was updated elsewhere. Reload the editor before saving again.';

export type SaveStatus = 'idle' | 'manual-saving' | 'auto-saving' | 'saved' | 'error';

type ContentItem = Post | Page;

const buildEditorDraftSnapshot = (
  item: ContentItem | null,
  content: string,
  addToMenu: boolean
) => {
  if (!item) return null;

  return {
    title: item.title || '',
    content,
    excerpt: item.excerpt || '',
    image: 'image' in item ? item.image || '' : '',
    status: item.status || 'draft',
    category: item.category || '',
    metaDescription: item.metaDescription || '',
    keywords: item.keywords || '',
    slug: item.slug || '',
    scheduledAt:
      'scheduledAt' in item
        ? (item.scheduledAt ?? item.scheduled_at ?? '')
        : 'scheduled_at' in item
          ? item.scheduled_at || ''
          : '',
    addToMenu,
  };
};

export const hasUnsavedEditorChanges = (
  currentItem: ContentItem | null,
  initialItem: ContentItem | null,
  currentContent: string,
  addToMenu: boolean,
  initialAddToMenu: boolean
) => {
  const currentSnapshot = buildEditorDraftSnapshot(currentItem, currentContent, addToMenu);
  const initialSnapshot = buildEditorDraftSnapshot(
    initialItem,
    initialItem?.content || '',
    initialAddToMenu
  );
  return JSON.stringify(currentSnapshot) !== JSON.stringify(initialSnapshot);
};

export const hasUnsavedEditorContentChanges = (
  currentItem: ContentItem | null,
  initialItem: ContentItem | null,
  currentContent: string
) => {
  if (!currentItem || !initialItem) return Boolean(currentItem);

  const currentSnapshot = buildEditorDraftSnapshot(currentItem, currentContent, false);
  const initialSnapshot = buildEditorDraftSnapshot(initialItem, initialItem.content || '', false);
  if (!currentSnapshot || !initialSnapshot) return currentSnapshot !== initialSnapshot;

  const {
    status: _currentStatus,
    scheduledAt: _currentSchedule,
    ...currentFields
  } = currentSnapshot;
  const {
    status: _initialStatus,
    scheduledAt: _initialSchedule,
    ...initialFields
  } = initialSnapshot;
  return JSON.stringify(currentFields) !== JSON.stringify(initialFields);
};

export const formatAutoSaveCountdown = (seconds: number) => {
  const safeSeconds = Math.max(0, seconds);
  const minutes = Math.floor(safeSeconds / 60);
  const remainingSeconds = safeSeconds % 60;
  return `${minutes}:${String(remainingSeconds).padStart(2, '0')}`;
};

export const isEffectivelyEmpty = (html: string | undefined) => {
  if (!html) return true;
  return htmlToPlainText(html) === '';
};

export const normalizeScheduledInputValue = (value?: string) => {
  if (!value) return '';
  const normalized = value.includes('T') ? value : value.replace(' ', 'T');
  return normalized.slice(0, 16);
};

export const PAST_SCHEDULE_MESSAGE = 'Scheduled publication must be set to a future date and time.';

const siteScheduleClock = (now: Date, timeZone?: string): string => {
  try {
    const parts = new Intl.DateTimeFormat('en-CA', {
      year: 'numeric',
      month: '2-digit',
      day: '2-digit',
      hour: '2-digit',
      minute: '2-digit',
      second: '2-digit',
      hourCycle: 'h23',
      timeZone: timeZone || 'UTC',
    }).formatToParts(now);
    const part = (type: Intl.DateTimeFormatPartTypes) =>
      parts.find((entry) => entry.type === type)?.value;
    return `${part('year')}-${part('month')}-${part('day')}T${part('hour')}:${part('minute')}:${part('second')}`;
  } catch {
    return now.toISOString().slice(0, 19);
  }
};

export const minimumScheduleInput = (timeZone?: string, now = new Date()): string => {
  const localClock = new Date(`${siteScheduleClock(now, timeZone)}Z`);
  const nextMinute = new Date((Math.floor(localClock.getTime() / 60000) + 1) * 60000);
  return nextMinute.toISOString().slice(0, 16);
};

export const isFutureSchedule = (value: string, timeZone?: string, now = new Date()): boolean => {
  const normalized = value.trim().replace(' ', 'T');
  if (!/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}(?::\d{2})?$/.test(normalized)) return false;
  const withSeconds = normalized.length === 16 ? `${normalized}:00` : normalized;
  return withSeconds > siteScheduleClock(now, timeZone);
};

export const formatScheduledTarget = (value?: string) => {
  if (!value) return '';
  const normalized = value.includes('T') ? value : value.replace(' ', 'T');
  const parsed = new Date(normalized);
  if (Number.isNaN(parsed.getTime())) {
    return value;
  }
  return parsed.toLocaleString();
};

export const buildAutoSaveCandidate = (
  currentItem: ContentItem | null,
  currentInitial: ContentItem | null,
  currentContent: string
) => {
  const currentTitle = (currentItem?.title || '').trim();
  const initialTitle = (currentInitial?.title || '').trim();
  const initialContent = currentInitial?.content || '';
  const currentItemWithLiveContent = currentItem
    ? ({ ...currentItem, content: currentContent } as ContentItem)
    : currentItem;

  return {
    currentItem: currentItemWithLiveContent,
    isChanged: currentContent !== initialContent || currentTitle !== initialTitle,
    hasMeaningfulData: currentTitle !== '' || !isEffectivelyEmpty(currentContent),
    canAutoSave: canAutoSaveEditorDraft(currentItem?.status, currentTitle),
  };
};

export const normalizeScheduledAtForSave = <T extends ContentItem>(item: T, status: string) => {
  const itemToSave = { ...item, status } as T;
  const itemWithSchedule = item as T & { scheduledAt?: string };
  if (status === 'scheduled' && itemWithSchedule.scheduledAt) {
    // Keep the author's local selected time; do not shift it through UTC conversion.
    (itemToSave as T & { scheduledAt?: string }).scheduledAt =
      itemWithSchedule.scheduledAt.includes('T')
        ? itemWithSchedule.scheduledAt.replace('T', ' ')
        : itemWithSchedule.scheduledAt;
  }
  return itemToSave;
};

export const buildSavedSnapshot = (
  itemToSave: ContentItem,
  savedData: import('../../types').ContentSaveResult | null | undefined
): ContentItem => {
  return savedData && savedData.id
    ? ({
        ...itemToSave,
        ...savedData,
        id: String(savedData.id),
        updatedAt: savedData.updatedAt || savedData.updated_at || itemToSave.updatedAt,
        updated_at: savedData.updated_at || savedData.updatedAt || itemToSave.updated_at || '',
      } as ContentItem)
    : itemToSave;
};

// Preserve fields edited after the request; server IDs and version metadata stay authoritative.
export const mergeSavedEditorChanges = (
  submitted: ContentItem,
  saved: ContentItem,
  current: ContentItem | null,
  liveContent: string
): ContentItem => {
  if (!current) return saved;
  const latest = { ...current, content: liveContent };
  const merged = { ...saved };
  const latestFields = latest as unknown as Record<string, unknown>;
  const submittedFields = submitted as unknown as Record<string, unknown>;
  const fields = [
    'title',
    'content',
    'excerpt',
    'image',
    'category',
    'metaDescription',
    'keywords',
    'slug',
    'status',
    'scheduledAt',
    'scheduled_at',
  ] as const;
  for (const field of fields) {
    if (latestFields[field] !== submittedFields[field]) {
      (merged as unknown as Record<string, unknown>)[field] = latestFields[field];
    }
  }
  return merged;
};

export const buildSaveStatusLabel = (
  saveStatus: SaveStatus,
  lastSaved: Date | null,
  autoSaveCountdown: number,
  saveError = ''
) => {
  if (saveStatus === 'manual-saving') return 'Saving changes...';
  if (saveStatus === 'auto-saving') return 'Autosaving draft...';
  if (saveStatus === 'error')
    return saveError ? `Save failed: ${saveError}` : 'Save failed. Try again.';

  const countdownLabel = `Autosave in ${formatAutoSaveCountdown(autoSaveCountdown)}`;
  return lastSaved
    ? `Last saved: ${lastSaved.toLocaleTimeString()} | ${countdownLabel}`
    : countdownLabel;
};

export const getSaveStatusClassName = (saveStatus: SaveStatus) => {
  if (saveStatus === 'error') return 'text-xs text-red-500 dark:text-red-400';
  if (saveStatus === 'manual-saving' || saveStatus === 'auto-saving') {
    return 'text-xs text-blue-500 dark:text-blue-400';
  }
  return 'text-xs text-slate-400';
};
