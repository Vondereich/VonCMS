import React, { useEffect, useRef, useState } from 'react';
import { Upload, CheckCircle, AlertTriangle, Activity } from 'lucide-react';
import { toast } from 'react-hot-toast';
import { API, BASE_PATH } from '../../../../config/site.config';
import { vonFetch } from '../../../../utils/api';

const CHECKPOINT_KEY = `voncms_wp_import_checkpoint:${BASE_PATH}`;
const WARNINGS_KEY = `voncms_wp_import_warnings:${BASE_PATH}`;
const CHECKPOINT_VERSION = 2;
const BATCH_LIMIT = 10;
// The progress log is short; warnings stay readable until the owner clears them or scans again.
const WARNING_LIMIT = 1000;

interface ScanStats {
  posts: number;
  pages: number;
  media: number;
  authors: unknown[];
}

interface ImportCheckpoint {
  version: number;
  fileName: string;
  tempFile: string;
  stats: ScanStats;
  sourceSiteUrl: string;
  sourceBlogUrl: string;
  nextBatchIndex: number;
  processedCount: number;
  skippedCount: number;
  importedCount: number;
  progress: number;
  warningCount?: number;
  warnings?: string[];
  logs: string[];
  lastUpdated: string;
}

export const WPMigrator: React.FC = () => {
  const [file, setFile] = useState<File | null>(null);
  const [fileName, setFileName] = useState('');
  const [safetyChecked, setSafetyChecked] = useState(false);
  const [step, setStep] = useState<'upload' | 'scanning' | 'ready' | 'importing' | 'complete'>(
    'upload'
  );
  const [stats, setStats] = useState<ScanStats | null>(null);
  const [tempFile, setTempFile] = useState('');
  const [sourceSiteUrl, setSourceSiteUrl] = useState('');
  const [sourceBlogUrl, setSourceBlogUrl] = useState('');
  const [progress, setProgress] = useState(0);
  const [processedCount, setProcessedCount] = useState(0);
  const [skippedCount, setSkippedCount] = useState(0);
  const [importedCount, setImportedCount] = useState(0);
  const [warningCount, setWarningCount] = useState(0);
  const [warnings, setWarnings] = useState<string[]>([]);
  const [nextBatchIndex, setNextBatchIndex] = useState(0);
  const [logs, setLogs] = useState<string[]>([]);
  const [resumeCheckpoint, setResumeCheckpoint] = useState<ImportCheckpoint | null>(null);

  const fileInputRef = useRef<HTMLInputElement>(null);

  useEffect(() => {
    try {
      const saved = JSON.parse(window.localStorage.getItem(WARNINGS_KEY) || 'null');
      if (Array.isArray(saved?.warnings)) {
        setWarnings(saved.warnings.map(String));
        setWarningCount(Number(saved.count) || saved.warnings.length);
      }
    } catch {
      // Ignore a malformed list.
    }
    try {
      const raw = window.localStorage.getItem(CHECKPOINT_KEY);
      if (!raw) return;
      const parsed = JSON.parse(raw) as ImportCheckpoint;
      if (parsed?.version === CHECKPOINT_VERSION && parsed?.tempFile && parsed?.stats) {
        setResumeCheckpoint(parsed);
      } else {
        window.localStorage.removeItem(CHECKPOINT_KEY);
      }
    } catch {
      // Ignore malformed checkpoints.
    }
  }, []);

  // The owner leaves this page to repair an article, and a second import cannot repeat these.
  const saveWarnings = (count: number, list: string[]) => {
    if (list.length === 0) return;
    try {
      window.localStorage.setItem(WARNINGS_KEY, JSON.stringify({ count, warnings: list }));
    } catch {
      // Ignore storage failures.
    }
  };

  const clearWarnings = () => {
    try {
      window.localStorage.removeItem(WARNINGS_KEY);
    } catch {
      // Ignore storage failures.
    }
    setWarningCount(0);
    setWarnings([]);
  };

  const clearCheckpoint = () => {
    try {
      window.localStorage.removeItem(CHECKPOINT_KEY);
    } catch {
      // Ignore storage failures.
    }
    setResumeCheckpoint(null);
  };

  const discardCheckpoint = () => {
    const kept = resumeCheckpoint?.warnings || [];
    if (kept.length > 0) {
      const count = resumeCheckpoint?.warningCount || kept.length;
      saveWarnings(count, kept);
      setWarningCount(count);
      setWarnings(kept);
    }
    clearCheckpoint();
  };

  const persistCheckpoint = (payload: ImportCheckpoint) => {
    try {
      window.localStorage.setItem(CHECKPOINT_KEY, JSON.stringify(payload));
      setResumeCheckpoint(payload);
    } catch {
      // Ignore storage failures.
    }
  };

  const buildCheckpoint = (overrides: Partial<ImportCheckpoint> = {}): ImportCheckpoint | null => {
    if (!stats || !tempFile) return null;

    return {
      version: CHECKPOINT_VERSION,
      fileName,
      tempFile,
      stats,
      sourceSiteUrl,
      sourceBlogUrl,
      nextBatchIndex,
      processedCount,
      skippedCount,
      importedCount,
      progress,
      warningCount,
      warnings,
      logs,
      lastUpdated: new Date().toISOString(),
      ...overrides,
    };
  };

  const restoreCheckpoint = () => {
    if (!resumeCheckpoint) return;

    setFile(null);
    setFileName(resumeCheckpoint.fileName || '');
    setStats(resumeCheckpoint.stats);
    setTempFile(resumeCheckpoint.tempFile);
    setSourceSiteUrl(resumeCheckpoint.sourceSiteUrl || '');
    setSourceBlogUrl(resumeCheckpoint.sourceBlogUrl || '');
    setNextBatchIndex(resumeCheckpoint.nextBatchIndex || 0);
    setProcessedCount(resumeCheckpoint.processedCount || 0);
    setSkippedCount(resumeCheckpoint.skippedCount || 0);
    setImportedCount(resumeCheckpoint.importedCount || 0);
    setProgress(resumeCheckpoint.progress || 0);
    setWarningCount(resumeCheckpoint.warningCount || 0);
    setWarnings(resumeCheckpoint.warnings || []);
    setLogs(resumeCheckpoint.logs || []);
    setStep('ready');
    toast.success('Importer checkpoint restored. Ready to resume.');
  };

  const handleFileChange = (e: React.ChangeEvent<HTMLInputElement>) => {
    if (e.target.files && e.target.files[0]) {
      setFile(e.target.files[0]);
      setFileName(e.target.files[0].name);
    }
  };

  const handleScan = async () => {
    if (!file) return;

    setStep('scanning');
    const formData = new FormData();
    formData.append('xml_file', file);

    try {
      const res = await vonFetch(API.wpScan, {
        method: 'POST',
        body: formData,
      });
      const data = await res.json();

      if (data.success) {
        const nextSourceSiteUrl = data.source_site_url || '';
        const nextSourceBlogUrl = data.source_blog_url || '';

        setStats(data.stats);
        setTempFile(data.temp_file);
        setSourceSiteUrl(nextSourceSiteUrl);
        setSourceBlogUrl(nextSourceBlogUrl);
        setNextBatchIndex(0);
        setProcessedCount(0);
        setSkippedCount(0);
        setImportedCount(0);
        setProgress(0);
        clearWarnings();
        setLogs([]);
        setStep('ready');

        persistCheckpoint({
          version: CHECKPOINT_VERSION,
          fileName: file.name,
          tempFile: data.temp_file,
          stats: data.stats,
          sourceSiteUrl: nextSourceSiteUrl,
          sourceBlogUrl: nextSourceBlogUrl,
          nextBatchIndex: 0,
          processedCount: 0,
          skippedCount: 0,
          importedCount: 0,
          progress: 0,
          logs: [],
          lastUpdated: new Date().toISOString(),
        });

        toast.success('Scan complete! Ready to import.');
      } else {
        toast.error(data.message || 'Scan failed');
        setStep('upload');
      }
    } catch {
      toast.error('Scan error');
      setStep('upload');
    }
  };

  const runImport = async (startBatchIndex: number, totalItems: number, initialLogs: string[]) => {
    let currentBatchIndex = startBatchIndex;
    let processedSoFar = processedCount;
    let skippedSoFar = skippedCount;
    let importedSoFar = importedCount;
    let activeSourceSiteUrl = sourceSiteUrl;
    let activeSourceBlogUrl = sourceBlogUrl;
    let logBuffer = [...initialLogs];
    let warningBuffer = [...warnings];
    let warningTotal = warningCount;

    const pushLog = (message: string) => {
      logBuffer = [message, ...logBuffer].slice(0, 50);
      setLogs(logBuffer);
    };

    try {
      while (true) {
        const res = await vonFetch(API.wpImport, {
          method: 'POST',
          headers: { 'Content-Type': 'application/json' },
          body: JSON.stringify({
            temp_file: tempFile,
            batch_index: currentBatchIndex,
            limit: BATCH_LIMIT,
            source_site_url: activeSourceSiteUrl,
            source_blog_url: activeSourceBlogUrl,
          }),
        });

        const rawText = await res.text();
        let result;
        try {
          result = JSON.parse(rawText);
        } catch (error) {
          pushLog(`Server Error: ${rawText.substring(0, 150)}...`);
          throw new Error('Invalid server response (not JSON).', { cause: error });
        }

        if (!result.success) {
          throw new Error(result.message || 'Import stopped due to an unknown server error.');
        }

        if (result.source_site_url && !activeSourceSiteUrl) {
          activeSourceSiteUrl = result.source_site_url;
          setSourceSiteUrl(result.source_site_url);
        }

        if (result.source_blog_url && !activeSourceBlogUrl) {
          activeSourceBlogUrl = result.source_blog_url;
          setSourceBlogUrl(result.source_blog_url);
        }

        const processedInBatch = Number(result.processed_in_batch || 0);
        const skippedInBatch = Number(result.skipped_in_batch ?? result.total_skipped ?? 0);
        const importedInBatch = Number(result.imported_in_batch ?? result.total_imported ?? 0);
        const localizedMediaInBatch = Number(result.localized_media_in_batch || 0);
        const nextBatch = Number(result.next_batch_index ?? currentBatchIndex + 1);

        processedSoFar = Number(result.processed_total ?? processedSoFar + processedInBatch);
        skippedSoFar = Number(result.skipped_total ?? skippedSoFar + skippedInBatch);
        importedSoFar = Number(result.imported_total ?? importedSoFar + importedInBatch);
        warningTotal = Number(result.warning_count || 0);
        setWarningCount(warningTotal);

        const percent = result.has_more
          ? Math.min(95, Math.round((processedSoFar / Math.max(1, totalItems)) * 95))
          : 100;

        setProcessedCount(processedSoFar);
        setSkippedCount(skippedSoFar);
        setImportedCount(importedSoFar);
        setProgress(percent);
        setNextBatchIndex(nextBatch);

        pushLog(
          `Batch ${currentBatchIndex + 1}: imported ${importedInBatch}, skipped ${skippedInBatch}${
            localizedMediaInBatch > 0 ? `, localized ${localizedMediaInBatch} media` : ''
          }.`
        );

        if (Array.isArray(result.errors)) {
          result.errors.forEach((message: string) => pushLog(`Error: ${message}`));
        }
        if (Array.isArray(result.warnings)) {
          warningBuffer = [...warningBuffer, ...(result.warnings as string[])].slice(
            -WARNING_LIMIT
          );
          setWarnings(warningBuffer);
        }
        if (result.phase === 'links' && result.has_more && !result.paused) {
          pushLog('Resolving imported links and source redirects...');
        }

        const checkpoint = buildCheckpoint({
          sourceSiteUrl: activeSourceSiteUrl,
          sourceBlogUrl: activeSourceBlogUrl,
          nextBatchIndex: nextBatch,
          processedCount: processedSoFar,
          skippedCount: skippedSoFar,
          importedCount: importedSoFar,
          progress: percent,
          warningCount: warningTotal,
          warnings: warningBuffer,
          logs: logBuffer,
        });
        if (checkpoint) persistCheckpoint(checkpoint);

        if (result.paused) {
          setStep('ready');
          toast.error(
            'Import paused at a failed item. The XML and checkpoint were retained for retry.'
          );
          return;
        }

        if (!result.has_more) {
          if (warningTotal > 0) {
            toast('Import completed with warnings. Review the migration summary.', {
              duration: 6000,
            });
          } else {
            toast.success('Migration Complete!', { duration: 5000 });
          }
          break;
        }

        currentBatchIndex = nextBatch;
      }

      setStep('complete');
      setNextBatchIndex(0);
      saveWarnings(warningTotal, warningBuffer);
      clearCheckpoint();
    } catch (error) {
      pushLog(`Import paused: ${String(error)}`);
      setStep('ready');
      const pausedProgress =
        totalItems > 0 ? Math.min(100, Math.round((processedSoFar / totalItems) * 100)) : 0;
      setProgress(pausedProgress);

      const checkpoint = buildCheckpoint({
        sourceSiteUrl: activeSourceSiteUrl,
        sourceBlogUrl: activeSourceBlogUrl,
        nextBatchIndex: currentBatchIndex,
        processedCount: processedSoFar,
        skippedCount: skippedSoFar,
        importedCount: importedSoFar,
        progress: pausedProgress,
        warningCount: warningTotal,
        warnings: warningBuffer,
        logs: logBuffer,
      });
      if (checkpoint) persistCheckpoint(checkpoint);

      toast.error('Import paused. Resume will continue from the last successful batch.');
    }
  };

  const startImport = () => {
    if (!stats || !tempFile) return;

    setStep('importing');
    const total = stats.posts + stats.pages + stats.media;
    const startMessage =
      nextBatchIndex > 0
        ? `Resuming migration from batch ${nextBatchIndex + 1}...`
        : 'Starting migration process...';
    const initialLogs = nextBatchIndex > 0 ? [startMessage, ...logs].slice(0, 50) : [startMessage];
    setLogs(initialLogs);

    void runImport(nextBatchIndex, total, initialLogs);
  };

  return (
    <div className="animate-fade-in mx-auto max-w-3xl rounded-xl border border-slate-200 bg-white p-4 shadow-xs dark:border-admin-border dark:bg-admin-panel sm:p-6">
      <div className="flex items-center gap-3 mb-6">
        <div className="p-3 bg-blue-100 dark:bg-admin-hover-strong/30 rounded-lg text-blue-600 dark:text-blue-400">
          <Upload size={24} />
        </div>
        <div>
          <h2 className="text-xl font-bold dark:text-white">WordPress Bridge</h2>
          <p className="text-slate-500 text-sm dark:text-gray-400">
            One-click content migrator from WP Export (XML)
          </p>
        </div>
      </div>

      {step === 'upload' && resumeCheckpoint && (
        <div className="mb-6 rounded-xl border border-blue-200 bg-blue-50 p-4 dark:border-gray-400 dark:bg-admin-hover-strong/20">
          <div className="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
            <div>
              <h3 className="font-bold text-blue-900 dark:text-blue-100">Resume Previous Import</h3>
              <p className="text-sm text-blue-800 dark:text-blue-200">
                {resumeCheckpoint.fileName || 'WordPress XML'} paused after{' '}
                {resumeCheckpoint.processedCount} processed items.
              </p>
            </div>
            <div className="grid grid-cols-2 gap-2 sm:flex">
              <button
                type="button"
                onClick={restoreCheckpoint}
                className="rounded-lg bg-blue-600 px-4 py-2 text-sm font-bold text-white hover:bg-blue-700 dark:bg-admin-hover dark:hover:bg-admin-hover-strong"
              >
                Resume
              </button>
              <button
                type="button"
                onClick={discardCheckpoint}
                className="rounded-lg border border-blue-300 px-4 py-2 text-sm font-bold text-blue-700 hover:bg-white dark:border-gray-400 dark:text-blue-200 dark:hover:bg-admin-hover-strong/40"
              >
                Discard
              </button>
            </div>
          </div>
        </div>
      )}

      {step === 'upload' && (
        <div className="space-y-6">
          <div
            className="cursor-pointer rounded-xl border-2 border-dashed border-slate-300 p-5 text-center transition-colors hover:border-blue-500 dark:border-admin-border-strong sm:p-8 dark:hover:border-gray-400"
            onClick={() => fileInputRef.current?.click()}
          >
            <input
              id="wpmigrator-375"
              name="wpmigrator375"
              type="file"
              ref={fileInputRef}
              onChange={handleFileChange}
              accept=".xml"
              className="hidden"
            />
            <Upload className="mx-auto text-slate-400 mb-4 dark:text-gray-400" size={48} />
            {file || fileName ? (
              <div className="text-blue-600 font-medium">{file?.name || fileName}</div>
            ) : (
              <>
                <p className="font-medium dark:text-white text-lg">Click to Upload XML</p>
                <p className="text-slate-400 text-sm mt-1 dark:text-gray-400">
                  Supports WordPress eXtended RSS (WXR)
                </p>
              </>
            )}
          </div>

          <div className="bg-amber-50 dark:bg-amber-900/20 p-4 rounded-lg border border-amber-200 dark:border-amber-800">
            <h4 className="flex items-center gap-2 font-bold text-amber-800 dark:text-amber-200 mb-2">
              <AlertTriangle size={18} /> Safety Check
            </h4>
            <label className="flex items-start gap-3 cursor-pointer">
              <input
                id="wpmigrator-398"
                name="wpmigrator398"
                type="checkbox"
                checked={safetyChecked}
                onChange={(e) => setSafetyChecked(e.target.checked)}
                className="mt-1 w-4 h-4 text-blue-600 rounded-sm border-slate-300"
              />
              <span className="text-sm text-slate-700 dark:text-slate-300">
                I confirm that I have <strong>backed up my current database</strong>. I understand
                this tool will import content directly into my live site.
              </span>
            </label>
          </div>

          <button
            onClick={handleScan}
            disabled={!file || !safetyChecked}
            className="w-full py-3 bg-blue-600 hover:bg-blue-700 text-white rounded-lg font-bold disabled:opacity-50 disabled:cursor-not-allowed transition-all dark:bg-admin-hover dark:hover:bg-admin-hover-strong"
          >
            Start Scan
          </button>
        </div>
      )}

      {step === 'scanning' && (
        <div className="text-center py-12">
          <Activity className="animate-spin text-blue-600 mx-auto mb-4" size={48} />
          <p className="text-lg font-medium dark:text-white">Analyzing XML Structure...</p>
        </div>
      )}

      {(step === 'ready' || step === 'importing' || step === 'complete') && stats && (
        <div className="space-y-6">
          {(sourceBlogUrl || sourceSiteUrl) && (
            <div className="rounded-lg border border-slate-200 bg-slate-50 p-4 text-sm text-slate-700 dark:border-admin-border dark:bg-admin-canvas dark:text-slate-300">
              <div>
                <strong>Detected Source:</strong> {sourceBlogUrl || sourceSiteUrl}
              </div>
              <div className="mt-1 text-slate-500 dark:text-gray-400">
                Smart import will clean Gutenberg blocks, convert supported embeds, remap internal
                links, and localize supported WordPress images into this site's uploads.
              </div>
              <p className="mt-2 text-xs text-slate-500 dark:text-gray-400">
                Password-protected items become Drafts. Authors, comments, custom post types,
                schedules and dynamic WordPress blocks are not migrated in full. Keep the source
                export and media until verification is complete. Resume files expire after 24 hours.
              </p>
              <p className="mt-2 text-xs text-slate-500 dark:text-gray-400">
                If the old site is offline or its domain has changed, copy its wp-content/uploads
                folder into this site's folder before you start, so the images are included.
              </p>
            </div>
          )}

          <div className="grid grid-cols-1 gap-3 sm:grid-cols-3 sm:gap-4">
            <div className="bg-slate-50 dark:bg-admin-canvas p-4 rounded-lg text-center border border-slate-200 dark:border-admin-border">
              <div className="text-2xl font-bold dark:text-white">{stats.posts}</div>
              <div className="text-xs text-slate-500 uppercase tracking-wider dark:text-gray-400">
                Posts
              </div>
            </div>
            <div className="bg-slate-50 dark:bg-admin-canvas p-4 rounded-lg text-center border border-slate-200 dark:border-admin-border">
              <div className="text-2xl font-bold dark:text-white">{stats.pages}</div>
              <div className="text-xs text-slate-500 uppercase tracking-wider dark:text-gray-400">
                Pages
              </div>
            </div>
            <div className="bg-slate-50 dark:bg-admin-canvas p-4 rounded-lg text-center border border-slate-200 dark:border-admin-border">
              <div className="text-2xl font-bold dark:text-white">{stats.media}</div>
              <div className="text-xs text-slate-500 uppercase tracking-wider dark:text-gray-400">
                Media Files
              </div>
            </div>
          </div>

          {step === 'ready' && (
            <button
              onClick={startImport}
              className="w-full py-4 bg-green-600 hover:bg-green-700 text-white rounded-lg font-bold text-lg shadow-lg hover:shadow-xl transition-all"
            >
              {nextBatchIndex > 0
                ? `Resume Import from Batch ${nextBatchIndex + 1}`
                : 'Start Import (Batch Process)'}
            </button>
          )}

          {(step === 'importing' ||
            step === 'complete' ||
            (step === 'ready' && logs.length > 0)) && (
            <div className="space-y-4">
              <div>
                <div className="flex justify-between text-sm mb-1 dark:text-slate-300">
                  <span>Progress</span>
                  <span>{progress}%</span>
                </div>
                <div className="h-4 bg-slate-200 dark:bg-admin-hover rounded-full overflow-hidden">
                  <div
                    className="h-full bg-blue-600 transition-all duration-300 dark:bg-admin-hover"
                    style={{ width: `${progress}%` }}
                  ></div>
                </div>
                <div className="mt-2 grid grid-cols-1 gap-1 text-xs text-slate-500 sm:grid-cols-3 sm:gap-3 dark:text-gray-400">
                  <span>Processed: {processedCount}</span>
                  <span className="sm:text-center">Imported: {importedCount}</span>
                  <span className="sm:text-right">Skipped: {skippedCount}</span>
                </div>
              </div>

              <div className="bg-admin-inset text-slate-300 p-4 rounded-lg font-mono text-sm h-48 overflow-y-auto">
                {logs.map((log, i) => (
                  <div key={i} className="mb-1 border-b border-white/10 pb-1 last:border-0">
                    <span className="text-green-500 opacity-50 mr-2">&gt;</span>
                    {log}
                  </div>
                ))}
                {step === 'complete' && (
                  <div className="text-green-400 font-bold mt-2">All tasks finished.</div>
                )}
              </div>
            </div>
          )}

          {step === 'complete' && (
            <div className="space-y-4">
              <div
                className={`flex items-center gap-2 p-4 rounded-lg border ${warningCount > 0 ? 'text-amber-800 bg-amber-50 border-amber-200 dark:text-amber-200 dark:bg-amber-900/20 dark:border-amber-800' : 'text-green-600 bg-green-50 border-green-200 dark:bg-green-900/20 dark:border-green-800'}`}
              >
                {warningCount > 0 ? <AlertTriangle size={20} /> : <CheckCircle size={20} />}
                <span className="font-medium">
                  {warningCount > 0
                    ? `Import completed with ${warningCount} warning(s). Review the list below and the imported content.`
                    : 'Import completed. Verify your posts, pages and media.'}
                </span>
              </div>
              <button
                onClick={() => {
                  clearCheckpoint();
                  setFile(null);
                  setFileName('');
                  setStats(null);
                  setTempFile('');
                  setSourceSiteUrl('');
                  setSourceBlogUrl('');
                  setNextBatchIndex(0);
                  setProcessedCount(0);
                  setSkippedCount(0);
                  setImportedCount(0);
                  setProgress(0);
                  clearWarnings();
                  setLogs([]);
                  setSafetyChecked(false);
                  if (fileInputRef.current) fileInputRef.current.value = '';
                  setStep('upload');
                }}
                className="w-full py-3 bg-slate-600 hover:bg-admin-hover text-white rounded-lg font-bold transition-all"
              >
                Start New Import
              </button>
            </div>
          )}
        </div>
      )}

      {warnings.length > 0 && (
        <div
          role="region"
          aria-label="Import warnings"
          tabIndex={0}
          className="mt-6 max-h-72 overflow-y-auto rounded-lg border border-amber-200 bg-amber-50 p-4 text-sm text-amber-900 dark:border-amber-800 dark:bg-amber-900/20 dark:text-amber-200"
        >
          <div className="flex items-center justify-between gap-3">
            <h3 className="font-bold">
              {step === 'upload' ? 'Warnings from the last import' : 'Warnings'} ({warningCount})
            </h3>
            {step === 'upload' && (
              <button type="button" onClick={clearWarnings} className="font-bold underline">
                Clear list
              </button>
            )}
          </div>
          {warningCount > warnings.length && (
            <p className="mt-1">
              Showing the latest {warnings.length}. {warningCount - warnings.length} earlier
              warnings are not listed.
            </p>
          )}
          <ul className="mt-2 list-disc space-y-1 pl-5">
            {warnings.map((warning, i) => (
              <li key={i} className="break-words">
                {warning}
              </li>
            ))}
          </ul>
        </div>
      )}
    </div>
  );
};
