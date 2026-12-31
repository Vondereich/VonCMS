import React, { useCallback, useState } from 'react';
import { MediaOffloadSettings, type R2Storage } from './MediaOffloadSettings';
import { cdnAddressChanged } from '../cdnAddress';
import { MediaStorageGuide, type StorageChoice } from './MediaStorageGuide';
import toast from 'react-hot-toast';
import { SiteSettings, MediaConfig } from '../../../../../types';
import { API } from '../../../../../config/site.config';
import { vonFetch, getErrorMessage } from '../../../../../utils/api';
import {
  Image,
  HardDrive,
  Zap,
  Wrench,
  Trash2,
  RefreshCw,
  Grid,
  List as ListIcon,
  CheckCircle,
  AlertCircle,
  Search,
} from 'lucide-react';

interface MediaSettingsProps {
  settings: SiteSettings;
  /** The CDN address in use now; `settings` holds the unsaved draft. */
  savedCdnUrl?: string;
  onChange: import('../../../../../types').SettingsFieldChange<SiteSettings>;
}

interface MediaCleanupEntry {
  path: string;
  size: number;
  sizeFormatted?: string;
  modified: string;
}

type MediaToolId = 'sync' | 'rebuild' | 'files' | 'sizes' | 'entries';

const mediaToolAction =
  'flex items-center gap-2 rounded-lg bg-blue-600 px-4 py-2 text-sm font-medium text-white transition-colors hover:bg-blue-700 disabled:cursor-not-allowed disabled:opacity-70';

const mediaWarningAction =
  'flex items-center gap-2 rounded-lg bg-amber-100 px-4 py-2 text-sm font-medium text-amber-950 transition-colors hover:bg-amber-200 focus-visible:bg-amber-200 disabled:cursor-not-allowed disabled:opacity-70 dark:bg-amber-950/60 dark:text-amber-200 dark:hover:bg-amber-900/50 dark:focus-visible:bg-amber-900/50';

const countOf = (count: number, one: string, many = `${one}s`) =>
  `${count} ${count === 1 ? one : many}`;

const formatMediaToolSize = (bytes?: number) => {
  const safeBytes = Number(bytes || 0);
  if (safeBytes >= 1048576) {
    return `${(safeBytes / 1048576).toFixed(2)} MB`;
  }
  return `${(safeBytes / 1024).toFixed(2)} KB`;
};

interface MediaToolResult {
  tool: MediaToolId;
  type: string;
  message: string;
  stats?: {
    processed?: number;
    skipped?: number;
    external?: number;
    skippedVariants?: number;
    errors?: number;
    count?: number;
    keptCount?: number;
    sourceCount?: number;
    deleted?: number;
    scanned?: number;
    deletedCount?: number;
    failedCount?: number;
    isExecuted?: boolean;
    totalSizeFormatted?: string;
    deletedSizeFormatted?: string;
  };
  previewToken?: string | null;
  orphaned?: MediaCleanupEntry[];
  failedPaths?: string[];
  running?: boolean;
}

/** The outcome of a tool in the words used on the screen. */
const describeToolResult = ({ type, message, stats, running }: MediaToolResult) => {
  const count = stats?.count ?? 0;
  const kept = stats?.keptCount ? ` Kept because your site links to them: ${stats.keptCount}.` : '';
  const summary =
    {
      sync: `${countOf(stats?.processed ?? 0, 'image')} added to the Gallery. Already there: ${stats?.skipped ?? 0}.`,
      rebuild: `${countOf(stats?.processed ?? 0, 'image')} rebuilt${running ? ' so far' : ''}. Skipped: ${stats?.external ?? 0} on other websites, ${stats?.skipped ?? 0} unchanged.`,
      'cleanup-variant-rows': `${countOf(stats?.deleted ?? 0, 'duplicate entry', 'duplicate entries')} removed. No file was deleted.`,
      cleanup: stats?.isExecuted
        ? `${countOf(stats.deletedCount ?? 0, 'file')} deleted (${stats.deletedSizeFormatted ?? '0 KB'} freed).`
        : count > 0
          ? `${countOf(count, 'file')} found (${stats?.totalSizeFormatted ?? ''}). Nothing has been deleted.`
          : 'No extra files found.',
      'variants-preview':
        count > 0
          ? `${countOf(count, 'small copy', 'small copies')} found (${stats?.totalSizeFormatted ?? ''}). Nothing has been deleted.${kept}`
          : kept
            ? `No small copies to delete.${kept}`
            : 'No small copies found.',
      'variants-purge': `${countOf(stats?.deletedCount ?? 0, 'small copy', 'small copies')} deleted (${stats?.deletedSizeFormatted ?? '0 KB'} freed). Your original images are untouched.${kept}`,
    }[type] ?? message;
  const problems = stats?.errors || stats?.failedCount || 0;
  return {
    summary,
    problem: problems > 0 ? `${countOf(problems, 'item')} could not be processed.` : '',
  };
};

const describeStorage = (r2: R2Storage, cdnUrl?: string) => {
  switch (r2) {
    case 'loading':
      return 'Checking where new images are stored...';
    case 'on':
      return 'New images are stored on this server and in Cloudflare R2, and shown from R2.';
    case 'only':
      return 'New images are moved to Cloudflare R2 and shown from there. If R2 does not accept an image, it stays on this server.';
    case 'off':
    case 'unconfirmed':
      return cdnUrl
        ? 'New images are stored on this server and shown from your CDN.'
        : 'New images are stored on this server and shown from it.';
    default:
      return 'New images are uploaded to this server. If Cloudflare R2 is on, they are also sent there.';
  }
};

export const MediaSettings: React.FC<MediaSettingsProps> = ({
  settings,
  savedCdnUrl = '',
  onChange,
}) => {
  const [activeTab, setActiveTab] = useState<
    'optimization' | 'sizes' | 'storage' | 'performance' | 'tools' | 'gallery'
  >('optimization');

  // Tools state
  const [isScanning, setIsScanning] = useState(false);
  const [isSyncingMedia, setIsSyncingMedia] = useState(false);
  const [isCleaningVariantRows, setIsCleaningVariantRows] = useState(false);
  const [isRebuildingVariants, setIsRebuildingVariants] = useState(false);
  const [isManagingVariants, setIsManagingVariants] = useState(false);
  const [toolResult, setToolResult] = useState<MediaToolResult | null>(null);
  const canManageR2 = settings._canManageSecrets === true;
  const [r2Storage, setR2Storage] = useState<R2Storage>('loading');
  const [storageChoice, setStorageChoice] = useState<StorageChoice | null>(null);
  const [previousCdnUrl, setPreviousCdnUrl] = useState('');
  const [storageTouched, setStorageTouched] = useState(false);
  const media: MediaConfig = {
    optimization: settings.media?.optimization || {
      enabled: false,
      compressionLevel: 'medium',
      convertToWebP: false,
      maxWidth: 1920,
      maxHeight: 1080,
    },
    storage: settings.media?.storage || { location: 'local', folderStructure: 'year_month' },
    performance: settings.media?.performance || { lazyLoadImages: true, lazyLoadIframes: true },
    defaultView: settings.media?.defaultView,
  };

  const updateMedia = <
    S extends Exclude<keyof MediaConfig, 'defaultView'>,
    K extends keyof MediaConfig[S],
  >(
    section: S,
    key: K,
    value: MediaConfig[S][K]
  ) => {
    const updatedMedia = {
      ...media,
      [section]: {
        ...media[section],
        [key]: value,
      },
    };
    onChange('media', updatedMedia);
  };

  const draftCdnUrl = media.storage.cdnUrl || '';
  const cdnUnsaved = cdnAddressChanged(savedCdnUrl, draftCdnUrl);
  // Reopening the screen with an unsaved CDN change shows that change, not R2.
  const chosen = !storageTouched && cdnUnsaved ? null : storageChoice;
  // Otherwise the CDN address decides between server and CDN, also after Cancel restores it.
  const shownStorage: StorageChoice =
    chosen === 'cdn' || chosen === 'r2' ? chosen : draftCdnUrl ? 'cdn' : 'server';
  const r2InUse = canManageR2 && (r2Storage === 'on' || r2Storage === 'only');
  const showR2 =
    r2InUse || shownStorage === 'r2' || r2Storage === 'unconfirmed' || r2Storage === 'unknown';

  const handleR2StorageChange = useCallback((storage: R2Storage) => {
    setR2Storage(storage);
    if (storage === 'on' || storage === 'only' || storage === 'unconfirmed') {
      setStorageChoice((choice) => choice ?? 'r2');
    }
  }, []);

  const chooseStorage = (choice: StorageChoice) => {
    setStorageChoice(choice);
    setStorageTouched(true);
    if (draftCdnUrl) setPreviousCdnUrl(draftCdnUrl);
    // The CDN field is hidden for R2, so that choice must not carry an unsaved CDN change.
    const cdnUrl = {
      server: '',
      cdn: draftCdnUrl || previousCdnUrl || savedCdnUrl,
      r2: savedCdnUrl,
    }[choice];
    if (cdnUrl !== draftCdnUrl) updateMedia('storage', 'cdnUrl', cdnUrl);
  };

  const showToolResult = (result: MediaToolResult) => {
    setToolResult(result);
    const { summary, problem } = describeToolResult(result);
    if (problem) toast.error(`${summary} ${problem}`);
    else toast.success(summary);
  };

  const handleRebuildResponsiveVariants = async () => {
    setIsRebuildingVariants(true);
    setToolResult(null);
    try {
      // The server works in short parts, so a large site does not run into a time limit.
      const total = { processed: 0, skipped: 0, external: 0, errors: 0 };
      const failedPaths: string[] = [];
      let after = 0;
      let data;
      do {
        const formData = new FormData();
        formData.append('action', 'rebuild_responsive_variants');
        formData.append('after', String(after));
        const res = await vonFetch(API.mediaTools, {
          method: 'POST',
          body: formData,
        });
        data = await res.json();
        if (!data.success) break;
        for (const key of Object.keys(total) as (keyof typeof total)[]) {
          total[key] += data.stats?.[key] ?? 0;
        }
        for (const path of Array.isArray(data.failed) ? data.failed : []) {
          if (!failedPaths.includes(path)) failedPaths.push(path);
        }
        const next = Number(data.next);
        after = next > after ? next : 0;
        if (after) {
          setToolResult({
            tool: 'rebuild',
            type: 'rebuild',
            message: data.message,
            stats: { ...total },
            failedPaths: [...failedPaths],
            running: true,
          });
        }
      } while (after);
      if (data.success) {
        showToolResult({
          tool: 'rebuild',
          type: 'rebuild',
          message: data.message,
          stats: total,
          failedPaths,
        });
      } else {
        toast.error(data.error || 'Could not rebuild the image sizes');
        setToolResult({
          tool: 'rebuild',
          type: 'error',
          message: data.error || 'Could not rebuild the image sizes',
        });
      }
    } catch (err) {
      toast.error('Error: ' + getErrorMessage(err, 'Unknown error'));
      setToolResult({
        tool: 'rebuild',
        type: 'error',
        message: getErrorMessage(err, 'Unknown error'),
      });
    } finally {
      setIsRebuildingVariants(false);
    }
  };
  const handleSyncMedia = async () => {
    setIsSyncingMedia(true);
    setToolResult(null);
    try {
      const res = await vonFetch(API.syncMedia, {
        method: 'POST',
      });
      const data = await res.json();
      if (data.success) {
        showToolResult({
          tool: 'sync',
          type: 'sync',
          message: data.message || 'Media sync completed',
          stats: {
            processed: data.synced ?? 0,
            skipped: data.skipped ?? 0,
            skippedVariants: data.skippedVariants ?? 0,
            errors: Array.isArray(data.errors) ? data.errors.length : 0,
          },
        });
      } else {
        toast.error(data.error || 'Could not look for images');
        setToolResult({
          tool: 'sync',
          type: 'error',
          message: data.error || 'Could not look for images',
        });
      }
    } catch (err) {
      toast.error('Error: ' + getErrorMessage(err, 'Unknown error'));
      setToolResult({
        tool: 'sync',
        type: 'error',
        message: getErrorMessage(err, 'Unknown error'),
      });
    } finally {
      setIsSyncingMedia(false);
    }
  };
  const handlePreviewResponsiveVariants = async () => {
    setIsManagingVariants(true);
    setToolResult(null);
    try {
      const formData = new FormData();
      formData.append('action', 'preview_responsive_variants');
      const res = await vonFetch(API.mediaTools, {
        method: 'POST',
        body: formData,
      });
      const data = await res.json();
      if (data.success) {
        showToolResult({
          tool: 'sizes',
          type: 'variants-preview',
          message: data.message,
          stats: data.stats,
        });
      } else {
        toast.error(data.error || 'Could not check the image sizes');
        setToolResult({
          tool: 'sizes',
          type: 'error',
          message: data.error || 'Could not check the image sizes',
        });
      }
    } catch (err) {
      toast.error('Error: ' + getErrorMessage(err, 'Unknown error'));
      setToolResult({
        tool: 'sizes',
        type: 'error',
        message: getErrorMessage(err, 'Unknown error'),
      });
    } finally {
      setIsManagingVariants(false);
    }
  };

  const handleCleanupVariantRows = async () => {
    if (
      !window.confirm(
        'Remove the duplicate entries from your Gallery? No file is deleted, and your original images stay in the Gallery.'
      )
    ) {
      return;
    }

    setIsCleaningVariantRows(true);
    setToolResult(null);
    try {
      const res = await vonFetch(API.cleanupMediaVariantRows, {
        method: 'POST',
      });
      const data = await res.json();
      if (data.success) {
        showToolResult({
          tool: 'entries',
          type: 'cleanup-variant-rows',
          message: data.message || 'Generated variant rows cleaned',
          stats: {
            deleted: data.deleted ?? 0,
            scanned: data.scanned ?? 0,
          },
        });
      } else {
        toast.error(data.error || 'Could not clean up the Gallery entries');
        setToolResult({
          tool: 'entries',
          type: 'error',
          message: data.error || 'Could not clean up the Gallery entries',
        });
      }
    } catch (err) {
      toast.error('Error: ' + getErrorMessage(err, 'Unknown error'));
      setToolResult({
        tool: 'entries',
        type: 'error',
        message: getErrorMessage(err, 'Unknown error'),
      });
    } finally {
      setIsCleaningVariantRows(false);
    }
  };

  const handlePurgeResponsiveVariants = async (executeDelete: boolean = false) => {
    if (
      executeDelete &&
      !window.confirm(
        'Delete the small copies? Your original images stay, but pages load larger images until you rebuild. Rebuild brings back copies of featured images only.'
      )
    ) {
      return;
    }

    setIsManagingVariants(true);
    setToolResult(null);
    try {
      const formData = new FormData();
      formData.append(
        'action',
        executeDelete ? 'purge_responsive_variants' : 'preview_responsive_variants'
      );
      const res = await vonFetch(API.mediaTools, {
        method: 'POST',
        body: formData,
      });
      const data = await res.json();
      if (data.success) {
        showToolResult({
          tool: 'sizes',
          type: executeDelete ? 'variants-purge' : 'variants-preview',
          message: data.message,
          stats: data.stats,
        });
      } else {
        toast.error(data.error || 'Could not delete the small copies');
        setToolResult({
          tool: 'sizes',
          type: 'error',
          message: data.error || 'Could not delete the small copies',
        });
      }
    } catch (err) {
      toast.error('Error: ' + getErrorMessage(err, 'Unknown error'));
      setToolResult({
        tool: 'sizes',
        type: 'error',
        message: getErrorMessage(err, 'Unknown error'),
      });
    } finally {
      setIsManagingVariants(false);
    }
  };
  const handleCleanupUnused = async (executeDelete: boolean = false) => {
    const reviewedPreviewToken = toolResult?.previewToken ?? '';
    if (executeDelete) {
      if (!reviewedPreviewToken) {
        toast.error('Press Scan Files first, then delete.');
        return;
      }
      if (!window.confirm('Delete the files in this list? This cannot be undone.')) {
        return;
      }
    }
    setIsScanning(true);
    setToolResult(null);
    try {
      const formData = new FormData();
      formData.append('action', 'cleanup_unused');
      if (executeDelete) {
        formData.append('execute_cleanup', 'true');
        formData.append('preview_token', reviewedPreviewToken);
      }
      const res = await vonFetch(API.mediaTools, {
        method: 'POST',
        body: formData,
      });
      const data = await res.json();
      if (data.success) {
        showToolResult({
          tool: 'files',
          type: 'cleanup',
          message: data.message,
          stats: data.stats,
          previewToken: data.previewToken ?? null,
          orphaned: Array.isArray(data.orphaned) ? data.orphaned : [],
          failedPaths: Array.isArray(data.failedDeletions) ? data.failedDeletions : [],
        });
      } else {
        toast.error(data.error || 'Failed to scan files');
        setToolResult({
          tool: 'files',
          type: 'error',
          message: data.error || 'Failed to scan files',
        });
      }
    } catch (err) {
      toast.error('Error: ' + getErrorMessage(err, 'Unknown error'));
      setToolResult({
        tool: 'files',
        type: 'error',
        message: getErrorMessage(err, 'Unknown error'),
      });
    } finally {
      setIsScanning(false);
    }
  };
  const mediaToolBusy =
    isSyncingMedia ||
    isCleaningVariantRows ||
    isScanning ||
    isManagingVariants ||
    isRebuildingVariants;
  const mediaToolGroups = [
    {
      title: 'Fix images',
      note: 'These tools add or refresh images. Your original images are not changed.',
      Icon: Wrench,
      tools: [
        {
          id: 'sync' as const,
          name: 'Find missing images',
          help: 'Adds images uploaded by FTP or file manager to your Gallery.',
          action: 'Find Images',
          Icon: RefreshCw,
          busy: isSyncingMedia,
          cleans: false,
          run: handleSyncMedia,
        },
        {
          id: 'rebuild' as const,
          name: 'Rebuild small image sizes',
          help: 'Makes the smaller copies of featured images that load faster on phones.',
          action: 'Rebuild',
          Icon: RefreshCw,
          busy: isRebuildingVariants,
          cleans: false,
          run: handleRebuildResponsiveVariants,
        },
      ],
    },
    {
      title: 'Free up space',
      note: 'You always confirm before anything is deleted.',
      Icon: Trash2,
      tools: [
        {
          id: 'files' as const,
          name: 'Files not in your Gallery',
          help: 'Lists files that are not in the Gallery and not used in any post or page. Gallery images stay protected.',
          action: 'Scan Files',
          Icon: Search,
          busy: isScanning,
          cleans: true,
          run: () => handleCleanupUnused(false),
        },
        {
          id: 'sizes' as const,
          name: 'Small image sizes',
          help: 'Shows how much space the smaller copies use. Your original images stay.',
          action: 'Check Sizes',
          Icon: Search,
          busy: isManagingVariants,
          cleans: true,
          run: handlePreviewResponsiveVariants,
        },
        {
          id: 'entries' as const,
          name: 'Duplicate Gallery entries',
          help: 'Removes small copies that are listed as separate images. No file is deleted.',
          action: 'Clean Up',
          Icon: Trash2,
          busy: isCleaningVariantRows,
          cleans: true,
          run: handleCleanupVariantRows,
        },
      ],
    },
  ];

  /** The outcome of a tool, shown under that tool. */
  const renderToolResult = (tool: MediaToolId) => {
    if (!toolResult || toolResult.tool !== tool) return null;
    const { type, stats, orphaned, failedPaths } = toolResult;
    const count = stats?.count ?? 0;
    const failed = type === 'error';
    const review =
      count > 0 && !stats?.isExecuted && (type === 'cleanup' || type === 'variants-preview');
    const { summary, problem } = describeToolResult(toolResult);
    const warning = review || problem !== '';
    const tone = failed
      ? 'border-red-200 bg-red-50 text-red-700 dark:border-red-800 dark:bg-red-900/20 dark:text-red-300'
      : warning
        ? 'border-orange-200 bg-orange-50 text-orange-800 dark:border-orange-800 dark:bg-orange-900/20 dark:text-orange-300'
        : 'border-green-200 bg-green-50 text-green-700 dark:border-green-800 dark:bg-green-900/20 dark:text-green-300';
    const ResultIcon = failed || warning ? AlertCircle : CheckCircle;
    return (
      <div className={`mt-4 flex items-start gap-3 rounded-lg border p-4 text-sm ${tone}`}>
        <ResultIcon size={18} className="mt-0.5 shrink-0" aria-hidden="true" />
        <div className="min-w-0 flex-1 space-y-3">
          <p className="font-medium">{summary}</p>
          {problem && <p className="font-medium text-red-700 dark:text-red-300">{problem}</p>}
          {review && type === 'variants-preview' && (
            <p>
              If you delete them, pages load larger images until you rebuild. Rebuild brings back
              copies of featured images only.
            </p>
          )}
          {review && orphaned && orphaned.length > 0 && (
            <ul className="max-h-64 divide-y divide-orange-100 overflow-auto rounded-lg border border-orange-200 bg-white/80 dark:divide-orange-900/40 dark:border-orange-800 dark:bg-admin-inset/40">
              {orphaned.map((file) => (
                <li key={file.path} className="px-3 py-2">
                  <span className="block break-all font-medium text-slate-800 dark:text-slate-100">
                    {file.path}
                  </span>
                  <span className="text-xs text-slate-500 dark:text-gray-400">
                    {file.sizeFormatted || formatMediaToolSize(file.size)}, changed {file.modified}
                  </span>
                </li>
              ))}
            </ul>
          )}
          {review && (
            <button
              type="button"
              onClick={() =>
                type === 'cleanup' ? handleCleanupUnused(true) : handlePurgeResponsiveVariants(true)
              }
              disabled={mediaToolBusy}
              className="rounded-lg bg-red-600 px-4 py-2 font-medium text-white transition-colors hover:bg-red-700"
            >
              {type === 'cleanup'
                ? `Delete ${countOf(count, 'File')}`
                : `Delete ${countOf(count, 'Small Copy', 'Small Copies')}`}
            </button>
          )}
          {failedPaths && failedPaths.length > 0 && (
            <ul className="max-h-48 overflow-auto break-all">
              {failedPaths.map((path) => (
                <li key={path}>{path}</li>
              ))}
            </ul>
          )}
        </div>
      </div>
    );
  };

  return (
    <div className="space-y-6 animate-fade-in">
      <div className="flex items-center gap-3 mb-6">
        <div className="p-3 bg-blue-100 dark:bg-admin-hover-strong/30 text-blue-600 dark:text-blue-400 rounded-xl">
          <Image size={24} />
        </div>
        <div>
          <h2 className="text-xl font-bold text-slate-900 dark:text-white">Media Settings</h2>
          <p className="text-sm text-slate-500 dark:text-gray-400">
            Manage image optimization, sizes, and storage.
          </p>
        </div>
      </div>

      <div className="bg-white dark:bg-admin-panel rounded-xl shadow-xs border border-slate-200 dark:border-admin-border overflow-hidden">
        <div className="border-b border-slate-200 p-3 sm:hidden dark:border-admin-border">
          <label htmlFor="media-settings-section" className="sr-only">
            Media section
          </label>
          <select
            id="media-settings-section"
            value={activeTab}
            onChange={(event) => setActiveTab(event.target.value as typeof activeTab)}
            className="h-11 w-full rounded-lg border border-slate-200 bg-white px-3 text-sm font-medium text-slate-700 outline-hidden focus:border-blue-500 focus:ring-2 focus:ring-blue-500/20 dark:border-admin-border dark:bg-admin-canvas dark:text-slate-200 dark:focus:border-gray-400 dark:focus:ring-gray-400/20"
          >
            <option value="gallery">Gallery</option>
            <option value="optimization">Optimization</option>
            <option value="sizes">Sizes</option>
            <option value="storage">Storage</option>
            <option value="performance">Performance</option>
            <option value="tools">Tools</option>
          </select>
        </div>

        <div className="hidden border-b border-slate-200 sm:grid sm:grid-cols-3 lg:flex dark:border-admin-border">
          <button
            type="button"
            onClick={() => setActiveTab('gallery')}
            className={`flex min-h-12 items-center justify-center gap-2 border-b-2 px-3 py-3 text-sm font-medium transition-colors lg:min-h-0 lg:justify-start lg:px-6 lg:py-4 ${activeTab === 'gallery' ? 'border-blue-500 text-blue-600 dark:text-gray-900 dark:border-gray-400 dark:bg-gray-200' : 'border-transparent text-slate-500 hover:text-slate-800 dark:hover:text-slate-200 dark:text-gray-400'}`}
          >
            <Grid size={16} /> Gallery
          </button>
          <button
            type="button"
            onClick={() => setActiveTab('optimization')}
            className={`flex min-h-12 items-center justify-center gap-2 border-b-2 px-3 py-3 text-sm font-medium transition-colors lg:min-h-0 lg:justify-start lg:px-6 lg:py-4 ${activeTab === 'optimization' ? 'border-blue-500 text-blue-600 dark:text-gray-900 dark:border-gray-400 dark:bg-gray-200' : 'border-transparent text-slate-500 hover:text-slate-800 dark:hover:text-slate-200 dark:text-gray-400'}`}
          >
            <Zap size={16} /> Optimization
          </button>
          <button
            type="button"
            onClick={() => setActiveTab('sizes')}
            className={`flex min-h-12 items-center justify-center gap-2 border-b-2 px-3 py-3 text-sm font-medium transition-colors lg:min-h-0 lg:justify-start lg:px-6 lg:py-4 ${activeTab === 'sizes' ? 'border-blue-500 text-blue-600 dark:text-gray-900 dark:border-gray-400 dark:bg-gray-200' : 'border-transparent text-slate-500 hover:text-slate-800 dark:hover:text-slate-200 dark:text-gray-400'}`}
          >
            <Image size={16} /> Sizes
          </button>
          <button
            type="button"
            onClick={() => setActiveTab('storage')}
            className={`flex min-h-12 items-center justify-center gap-2 border-b-2 px-3 py-3 text-sm font-medium transition-colors lg:min-h-0 lg:justify-start lg:px-6 lg:py-4 ${activeTab === 'storage' ? 'border-blue-500 text-blue-600 dark:text-gray-900 dark:border-gray-400 dark:bg-gray-200' : 'border-transparent text-slate-500 hover:text-slate-800 dark:hover:text-slate-200 dark:text-gray-400'}`}
          >
            <HardDrive size={16} /> Storage
          </button>
          <button
            type="button"
            onClick={() => setActiveTab('performance')}
            className={`flex min-h-12 items-center justify-center gap-2 border-b-2 px-3 py-3 text-sm font-medium transition-colors lg:min-h-0 lg:justify-start lg:px-6 lg:py-4 ${activeTab === 'performance' ? 'border-blue-500 text-blue-600 dark:text-gray-900 dark:border-gray-400 dark:bg-gray-200' : 'border-transparent text-slate-500 hover:text-slate-800 dark:hover:text-slate-200 dark:text-gray-400'}`}
          >
            <Zap size={16} /> Performance
          </button>
          <button
            type="button"
            onClick={() => setActiveTab('tools')}
            className={`flex min-h-12 items-center justify-center gap-2 border-b-2 px-3 py-3 text-sm font-medium transition-colors lg:min-h-0 lg:justify-start lg:px-6 lg:py-4 ${activeTab === 'tools' ? 'border-blue-500 text-blue-600 dark:text-gray-900 dark:border-gray-400 dark:bg-gray-200' : 'border-transparent text-slate-500 hover:text-slate-800 dark:hover:text-slate-200 dark:text-gray-400'}`}
          >
            <Wrench size={16} /> Tools
          </button>
        </div>

        <div className="p-6">
          {activeTab === 'optimization' && (
            <div className="space-y-6">
              <div className="flex items-center justify-between p-4 bg-slate-50 dark:bg-admin-canvas/50 rounded-lg border border-slate-200 dark:border-admin-border">
                <div>
                  <span className="font-medium text-slate-900 dark:text-white block">
                    Enable Image Optimization
                  </span>
                  <p className="text-xs text-slate-500 dark:text-gray-400">
                    Automatically compress images on upload. JPEG, PNG and WebP location metadata is
                    removed automatically even when optimization is off.
                  </p>
                </div>
                <label className="relative inline-flex items-center cursor-pointer">
                  <input
                    id="mediasettings-365"
                    name="mediasettings365"
                    aria-label="Enable Image Optimization"
                    type="checkbox"
                    className="sr-only peer"
                    checked={media.optimization.enabled}
                    onChange={(e) => updateMedia('optimization', 'enabled', e.target.checked)}
                  />
                  <div className="w-11 h-6 bg-slate-200 peer-focus:outline-hidden peer-focus:ring-4 peer-focus:ring-blue-300 dark:peer-focus:ring-gray-400 rounded-full peer dark:bg-admin-hover peer-checked:after:translate-x-full peer-checked:after:border-white after:content-[''] after:absolute after:top-0.5 after:left-0.5 after:bg-white after:border-gray-300 after:border after:rounded-full after:h-5 after:w-5 after:transition-all dark:border-gray-600 peer-checked:bg-blue-600 dark:peer-checked:bg-gray-500"></div>
                </label>
              </div>

              <div>
                <span className="block text-sm font-medium text-slate-700 dark:text-slate-300 mb-2">
                  Compression Level
                </span>
                <div className="grid grid-cols-1 gap-3 sm:grid-cols-3">
                  {(['low', 'medium', 'high'] as const).map((level) => (
                    <button
                      key={level}
                      onClick={() => updateMedia('optimization', 'compressionLevel', level)}
                      className={`py-2 px-4 rounded-lg border text-sm font-medium capitalize transition-all ${media.optimization.compressionLevel === level ? 'bg-blue-50 border-blue-500 text-blue-700 dark:bg-gray-200 dark:text-gray-900 dark:border-gray-400' : 'bg-white border-slate-200 text-slate-600 hover:bg-slate-50 dark:bg-admin-panel dark:border-admin-border dark:text-gray-400'}`}
                    >
                      {level}
                    </button>
                  ))}
                </div>
              </div>

              <div className="flex items-center justify-between p-4 bg-slate-50 dark:bg-admin-canvas/50 rounded-lg border border-slate-200 dark:border-admin-border">
                <div>
                  <span className="font-medium text-slate-900 dark:text-white block">
                    Convert to WebP
                  </span>
                  <p className="text-xs text-slate-500 dark:text-gray-400">
                    Serve images in next-gen format for better performance.
                  </p>
                </div>
                <label className="relative inline-flex items-center cursor-pointer">
                  <input
                    id="mediasettings-402"
                    name="mediasettings402"
                    aria-label="Convert to WebP"
                    type="checkbox"
                    className="sr-only peer"
                    checked={media.optimization.convertToWebP}
                    onChange={(e) => updateMedia('optimization', 'convertToWebP', e.target.checked)}
                  />
                  <div className="w-11 h-6 bg-slate-200 peer-focus:outline-hidden peer-focus:ring-4 peer-focus:ring-blue-300 dark:peer-focus:ring-gray-400 rounded-full peer dark:bg-admin-hover peer-checked:after:translate-x-full peer-checked:after:border-white after:content-[''] after:absolute after:top-0.5 after:left-0.5 after:bg-white after:border-gray-300 after:border after:rounded-full after:h-5 after:w-5 after:transition-all dark:border-gray-600 peer-checked:bg-blue-600 dark:peer-checked:bg-gray-500"></div>
                </label>
              </div>
            </div>
          )}

          {activeTab === 'sizes' && (
            <div className="space-y-6">
              <div className="grid grid-cols-2 gap-4">
                <div>
                  <span className="block text-sm font-medium text-slate-700 dark:text-slate-300 mb-1">
                    Max Width (px)
                  </span>
                  <input
                    aria-label="Max Width (px)"
                    id="mediasettings-421"
                    name="mediasettings421"
                    type="number"
                    value={media.optimization.maxWidth}
                    onChange={(e) =>
                      updateMedia('optimization', 'maxWidth', parseInt(e.target.value))
                    }
                    className="w-full p-2.5 bg-white dark:bg-admin-canvas border border-slate-200 dark:border-admin-border rounded-lg text-sm focus:ring-2 focus:ring-blue-500 outline-hidden dark:text-white dark:focus:ring-gray-400"
                  />
                </div>
                <div>
                  <span className="block text-sm font-medium text-slate-700 dark:text-slate-300 mb-1">
                    Max Height (px)
                  </span>
                  <input
                    id="mediasettings-434"
                    name="mediasettings434"
                    aria-label="Max Height (px)"
                    type="number"
                    value={media.optimization.maxHeight}
                    onChange={(e) =>
                      updateMedia('optimization', 'maxHeight', parseInt(e.target.value))
                    }
                    className="w-full p-2.5 bg-white dark:bg-admin-canvas border border-slate-200 dark:border-admin-border rounded-lg text-sm focus:ring-2 focus:ring-blue-500 outline-hidden dark:text-white dark:focus:ring-gray-400"
                  />
                </div>
              </div>

              <div className="p-4 bg-slate-50 dark:bg-admin-canvas/50 rounded-lg border border-slate-200 dark:border-admin-border">
                <p className="text-sm text-slate-600 dark:text-gray-400">
                  These limits control how large uploaded images can be after processing.
                </p>
              </div>
            </div>
          )}

          {activeTab === 'storage' && (
            <div className="grid gap-6 lg:grid-cols-[minmax(0,2fr)_minmax(260px,1fr)]">
              <div className="space-y-6">
                <div>
                  <label
                    htmlFor="media-storage-choice"
                    className="block text-sm font-medium text-slate-700 dark:text-slate-300 mb-2"
                  >
                    Image storage
                  </label>
                  <select
                    id="media-storage-choice"
                    name="media-storage-choice"
                    aria-describedby="media-storage-status"
                    value={shownStorage}
                    onChange={(e) => chooseStorage(e.target.value as StorageChoice)}
                    className="w-full p-2.5 bg-white dark:bg-admin-canvas border border-slate-200 dark:border-admin-border rounded-lg text-sm focus:ring-2 focus:ring-blue-500 outline-hidden dark:text-white dark:focus:ring-gray-400"
                  >
                    <option value="server">This server only</option>
                    <option value="cdn">This server with a CDN</option>
                    {canManageR2 && <option value="r2">Cloudflare R2 (Experimental)</option>}
                  </select>
                  <p
                    id="media-storage-status"
                    className="mt-2 text-sm text-slate-600 dark:text-slate-300"
                  >
                    {describeStorage(canManageR2 ? r2Storage : 'unknown', savedCdnUrl)}
                  </p>
                  {cdnUnsaved && (
                    <p
                      id="media-storage-unsaved"
                      className="mt-2 text-sm font-medium text-slate-700 dark:text-slate-200"
                    >
                      Your new choice is not in use yet. Press Save Changes to apply it.
                    </p>
                  )}
                  {canManageR2 && shownStorage === 'r2' && r2Storage === 'off' && (
                    <p
                      id="media-r2-not-on"
                      className="mt-2 text-sm font-medium text-slate-700 dark:text-slate-200"
                    >
                      R2 is not on yet. Fill in the form below and press Test and turn on R2. Save
                      Changes does not turn it on.
                    </p>
                  )}
                  {storageTouched && (
                    <p
                      id="media-storage-change"
                      role="status"
                      className="mt-2 text-sm text-amber-700 dark:text-amber-400"
                    >
                      Switching changes new images only. Older images keep their current address, so
                      do not close a CDN or R2 bucket that they still use.
                    </p>
                  )}
                  {r2InUse && shownStorage !== 'r2' && (
                    <p
                      id="media-r2-still-on"
                      className="mt-2 text-sm text-amber-700 dark:text-amber-400"
                    >
                      Cloudflare R2 is still on. Press Turn off R2 below to stop sending new images
                      there.
                    </p>
                  )}
                </div>
                <div>
                  <span className="block text-sm font-medium text-slate-700 dark:text-slate-300 mb-2">
                    Folder Structure
                  </span>
                  <select
                    id="mediasettings-474"
                    name="mediasettings474"
                    aria-label="Folder Structure"
                    value={media.storage.folderStructure}
                    onChange={(e) =>
                      updateMedia(
                        'storage',
                        'folderStructure',
                        e.target.value as MediaConfig['storage']['folderStructure']
                      )
                    }
                    className="w-full p-2.5 bg-white dark:bg-admin-canvas border border-slate-200 dark:border-admin-border rounded-lg text-sm focus:ring-2 focus:ring-blue-500 outline-hidden dark:text-white dark:focus:ring-gray-400"
                  >
                    <option value="year_month">Year / Month (e.g. 2025/12/image.jpg)</option>
                    <option value="flat">Flat (All in one folder)</option>
                  </select>
                </div>
                {shownStorage === 'cdn' && (
                  <div>
                    <span className="block text-sm font-medium text-slate-700 dark:text-slate-300 mb-2">
                      CDN Base URL
                    </span>
                    <input
                      id="mediasettings-487"
                      name="mediasettings487"
                      aria-label="CDN Base URL"
                      type="url"
                      value={media.storage.cdnUrl || ''}
                      onChange={(e) => {
                        setStorageChoice('cdn');
                        setStorageTouched(true);
                        updateMedia('storage', 'cdnUrl', e.target.value);
                      }}
                      className="w-full p-2.5 bg-white dark:bg-admin-canvas border border-slate-200 dark:border-admin-border rounded-lg text-sm focus:ring-2 focus:ring-blue-500 outline-hidden dark:text-white dark:focus:ring-gray-400"
                      placeholder="https://cdn.example.com or https://cdn.example.com/uploads"
                    />
                    <p className="text-xs text-slate-500 mt-1 dark:text-gray-400">
                      Files still upload to this site. Your CDN must already point at the VonCMS
                      uploads folder.
                    </p>
                  </div>
                )}
                {canManageR2 && (
                  <div id="media-r2-settings" hidden={!showR2}>
                    <MediaOffloadSettings onStorageChange={handleR2StorageChange} />
                  </div>
                )}
              </div>

              <MediaStorageGuide storage={shownStorage} />
            </div>
          )}

          {activeTab === 'performance' && (
            <div className="space-y-4">
              <div className="flex items-center justify-between p-4 bg-slate-50 dark:bg-admin-canvas/50 rounded-lg border border-slate-200 dark:border-admin-border">
                <div>
                  <span className="font-medium text-slate-900 dark:text-white block">
                    Lazy Load Images
                  </span>
                  <p className="text-xs text-slate-500 dark:text-gray-400">
                    Defer loading of off-screen images.
                  </p>
                </div>
                <label className="relative inline-flex items-center cursor-pointer">
                  <input
                    id="mediasettings-511"
                    name="mediasettings511"
                    aria-label="Lazy Load Images"
                    type="checkbox"
                    className="sr-only peer"
                    checked={media.performance.lazyLoadImages}
                    onChange={(e) => updateMedia('performance', 'lazyLoadImages', e.target.checked)}
                  />
                  <div className="w-11 h-6 bg-slate-200 peer-focus:outline-hidden peer-focus:ring-4 peer-focus:ring-blue-300 dark:peer-focus:ring-gray-400 rounded-full peer dark:bg-admin-hover peer-checked:after:translate-x-full peer-checked:after:border-white after:content-[''] after:absolute after:top-0.5 after:left-0.5 after:bg-white after:border-gray-300 after:border after:rounded-full after:h-5 after:w-5 after:transition-all dark:border-gray-600 peer-checked:bg-blue-600 dark:peer-checked:bg-gray-500"></div>
                </label>
              </div>
              <div className="flex items-center justify-between p-4 bg-slate-50 dark:bg-admin-canvas/50 rounded-lg border border-slate-200 dark:border-admin-border">
                <div>
                  <span className="font-medium text-slate-900 dark:text-white block">
                    Lazy Load Iframes
                  </span>
                  <p className="text-xs text-slate-500 dark:text-gray-400">
                    Defer loading of embedded content (YouTube, Maps).
                  </p>
                </div>
                <label className="relative inline-flex items-center cursor-pointer">
                  <input
                    id="mediasettings-530"
                    name="mediasettings530"
                    aria-label="Lazy Load Iframes"
                    type="checkbox"
                    className="sr-only peer"
                    checked={media.performance.lazyLoadIframes}
                    onChange={(e) =>
                      updateMedia('performance', 'lazyLoadIframes', e.target.checked)
                    }
                  />
                  <div className="w-11 h-6 bg-slate-200 peer-focus:outline-hidden peer-focus:ring-4 peer-focus:ring-blue-300 dark:peer-focus:ring-gray-400 rounded-full peer dark:bg-admin-hover peer-checked:after:translate-x-full peer-checked:after:border-white after:content-[''] after:absolute after:top-0.5 after:left-0.5 after:bg-white after:border-gray-300 after:border after:rounded-full after:h-5 after:w-5 after:transition-all dark:border-gray-600 peer-checked:bg-blue-600 dark:peer-checked:bg-gray-500"></div>
                </label>
              </div>
            </div>
          )}

          {activeTab === 'tools' && (
            <div className="space-y-8">
              {mediaToolGroups.map(({ title, note, Icon, tools }) => (
                <section key={title} aria-label={title}>
                  <h4 className="flex items-center gap-2 font-bold text-slate-900 dark:text-white">
                    <Icon size={18} aria-hidden="true" />
                    {title}
                  </h4>
                  <p className="mt-1 text-sm text-slate-500 dark:text-gray-400">{note}</p>
                  <div className="mt-3 divide-y divide-slate-200 rounded-lg border border-slate-200 bg-slate-50 dark:divide-admin-border dark:border-admin-border dark:bg-admin-canvas/50">
                    {tools.map((tool) => (
                      <div key={tool.id} className="p-4">
                        <div className="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between sm:gap-6">
                          <div className="min-w-0">
                            <h5 className="font-medium text-slate-900 dark:text-white">
                              {tool.name}
                            </h5>
                            <p className="mt-0.5 text-sm text-slate-500 dark:text-gray-400">
                              {tool.help}
                            </p>
                          </div>
                          <button
                            type="button"
                            onClick={tool.run}
                            disabled={mediaToolBusy}
                            className={`shrink-0 justify-center sm:min-w-40 ${tool.cleans ? mediaWarningAction : mediaToolAction}`}
                          >
                            <tool.Icon
                              size={16}
                              className={tool.busy ? 'animate-pulse' : ''}
                              aria-hidden="true"
                            />
                            {tool.busy ? 'Working...' : tool.action}
                          </button>
                        </div>
                        <div id={`media-result-${tool.id}`}>{renderToolResult(tool.id)}</div>
                      </div>
                    ))}
                  </div>
                </section>
              ))}
            </div>
          )}
          {activeTab === 'gallery' && (
            <div className="space-y-6">
              <div>
                <span className="block text-sm font-medium text-slate-700 dark:text-slate-300 mb-2">
                  Default Gallery View
                </span>
                <div className="grid grid-cols-2 gap-3">
                  <button
                    onClick={() => onChange('media', { ...media, defaultView: 'grid' })}
                    className={`flex items-center justify-center gap-2 p-4 rounded-lg border text-sm font-medium transition-all ${media.defaultView !== 'list' ? 'bg-blue-50 border-blue-500 text-blue-700 dark:bg-gray-200 dark:text-gray-900 dark:border-gray-400' : 'bg-white border-slate-200 text-slate-600 hover:bg-slate-50 dark:bg-admin-panel dark:border-admin-border dark:text-gray-400'}`}
                  >
                    <Grid size={18} /> Grid View
                  </button>
                  <button
                    onClick={() => onChange('media', { ...media, defaultView: 'list' })}
                    className={`flex items-center justify-center gap-2 p-4 rounded-lg border text-sm font-medium transition-all ${media.defaultView === 'list' ? 'bg-blue-50 border-blue-500 text-blue-700 dark:bg-gray-200 dark:text-gray-900 dark:border-gray-400' : 'bg-white border-slate-200 text-slate-600 hover:bg-slate-50 dark:bg-admin-panel dark:border-admin-border dark:text-gray-400'}`}
                  >
                    <ListIcon size={18} /> List View
                  </button>
                </div>
                <p className="text-xs text-slate-500 mt-2 dark:text-gray-400">
                  Choose how the Gallery (Media Manager) displays files by default.
                </p>
              </div>
            </div>
          )}
        </div>
      </div>
    </div>
  );
};
