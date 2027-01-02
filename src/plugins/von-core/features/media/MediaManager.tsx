import React, { useState, useEffect, useRef, useCallback } from 'react';
import toast from 'react-hot-toast';
import {
  Upload,
  Trash2,
  Folder,
  Image,
  FileText,
  Grid,
  List as ListIcon,
  Search,
  RefreshCw,
  X,
  CheckSquare,
  Square,
  Copy, // Added Copy icon
  Save,
  Check,
} from 'lucide-react';
import { MediaItem, SiteSettings } from '../../../../types';
import { API } from '../../../../config/site.config';
import { vonFetch, getErrorMessage } from '../../../../utils/api';
import SmartPagination from '../../../../components/SmartPagination';
import AdminModal from '../../../../components/admin/AdminModal';
import { useDebouncedSearchQuery } from '../../../../hooks/useDebouncedSearchQuery';

interface MediaManagerProps {
  settings?: SiteSettings;
}

export const MediaManager: React.FC<MediaManagerProps> = ({ settings }) => {
  const canManageMediaDestructiveActions = Boolean(settings?._canManageSecrets);
  const [media, setMedia] = useState<MediaItem[]>([]);
  const [viewMode, setViewMode] = useState<'grid' | 'list'>(settings?.media?.defaultView || 'grid');
  const [searchInput, setSearchInput] = useState('');
  const { query: searchQuery, commit: commitSearch } = useDebouncedSearchQuery(searchInput);

  const [selectedItems, setSelectedItems] = useState<Set<string>>(new Set());
  const [lightboxIndex, setLightboxIndex] = useState<number | null>(null);
  const [isLoading, setIsLoading] = useState(true);
  const [isUploading, setIsUploading] = useState(false);
  const [isDeleting, setIsDeleting] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [uploadError, setUploadError] = useState<string | null>(null);
  const fileInputRef = useRef<HTMLInputElement>(null);
  const mediaRequestIdRef = useRef(0);

  const [metaLoading, setMetaLoading] = useState(false);
  const [saveSuccess, setSaveSuccess] = useState(false);

  // Pagination State
  const [pagination, setPagination] = useState({
    currentPage: 1,
    totalPages: 1,
    totalItems: 0,
    limit: 32,
  });
  // Local state for editing metadata
  const [editMeta, setEditMeta] = useState<{
    id: string;
    alt: string;
    caption: string;
    desc: string;
  }>({
    id: '',
    alt: '',
    caption: '',
    desc: '',
  });

  // Update view mode if settings change
  useEffect(() => {
    if (settings?.media?.defaultView) {
      setViewMode(settings.media.defaultView);
    }
  }, [settings?.media?.defaultView]);

  // The open lightbox owns its draft even when no checkbox is selected.
  // Refreshes/saves for the same identity must not erase newer unsaved metadata.
  useEffect(() => {
    const item =
      lightboxIndex !== null
        ? media[lightboxIndex]
        : selectedItems.size === 1
          ? media.find((i) => i.id === Array.from(selectedItems)[0])
          : undefined;
    setEditMeta((current) => {
      if (item) {
        return current.id === item.id
          ? current
          : {
              id: item.id,
              alt: item.altText || '',
              caption: item.caption || '',
              desc: item.description || '',
            };
      }
      return current.id ? { id: '', alt: '', caption: '', desc: '' } : current;
    });
  }, [lightboxIndex, selectedItems, media]);

  const fetchMedia = useCallback(
    async (page = 1, search = searchQuery) => {
      const requestId = ++mediaRequestIdRef.current;
      setIsLoading(true);
      setError(null);
      try {
        const params = new URLSearchParams({
          page: String(page),
          limit: String(pagination.limit),
        });
        if (search) params.set('search', search);
        const res = await vonFetch(`${API.listMedia}?${params.toString()}`);
        if (!res.ok) throw new Error('Failed to fetch media');
        const data = await res.json();
        if (requestId !== mediaRequestIdRef.current) return;
        if (data.success) {
          setMedia(data.files || []);
          setSelectedItems(new Set());
          setPagination((current) => ({
            ...current,
            currentPage: data.currentPage || 1,
            totalPages: data.totalPages || 1,
            totalItems: data.totalItems || 0,
          }));
        } else {
          throw new Error(data.error || 'Unknown error');
        }
      } catch (err) {
        if (requestId === mediaRequestIdRef.current) {
          setError(getErrorMessage(err, 'Failed to load media'));
          console.error('Fetch media error:', err);
        }
      } finally {
        if (requestId === mediaRequestIdRef.current) {
          setIsLoading(false);
        }
      }
    },
    [pagination.limit, searchQuery]
  );

  useEffect(() => {
    void fetchMedia(1, searchQuery);
  }, [fetchMedia, searchQuery]);

  const handleUpload = async (files: File[]) => {
    if (isUploading || !files.length) return;

    setIsUploading(true);
    setUploadError(null);

    const folderStructure = settings?.media?.storage?.folderStructure || 'year_month';
    let failedUploads = 0;
    let firstFailure = '';

    for (const file of files) {
      try {
        const formData = new FormData();
        formData.append('file', file);
        formData.append('folderStructure', folderStructure);

        const res = await vonFetch(API.uploadFile, {
          method: 'POST',
          body: formData,
        });

        const data = await res.json().catch(() => ({}));
        if (res.ok && data?.success === true) {
          toast.success(`Uploaded: ${data.filename}`);
        } else {
          throw new Error(data?.error || data?.message || 'Upload failed');
        }
      } catch (err) {
        failedUploads++;
        firstFailure ||= getErrorMessage(err, 'Upload failed');
        console.error('Upload error:', err);
      }
    }

    if (failedUploads > 0) {
      setUploadError(
        `Upload failed for ${failedUploads} of ${files.length} files: ${firstFailure}`
      );
    }
    setIsUploading(false);
    await fetchMedia(1, searchQuery);
  };

  const handleFileSelect = (e: React.ChangeEvent<HTMLInputElement>) => {
    const files = Array.from(e.currentTarget.files ?? []);
    e.currentTarget.value = '';
    void handleUpload(files);
  };

  // Batch delete handler
  const handleDelete = async (itemsToDelete: string[]) => {
    if (itemsToDelete.length === 0) return;
    if (!canManageMediaDestructiveActions) {
      toast.error('Only the primary admin can delete media files.');
      return;
    }

    const count = itemsToDelete.length;
    if (!confirm(`Are you sure you want to delete ${count} selected file(s)?`)) return;

    setIsDeleting(true);
    let deleted = 0;
    let keptCopies = 0;
    let failed = 0;
    let lastError = '';

    for (const itemId of itemsToDelete) {
      const item = media.find((m) => m.id === itemId);
      if (!item) continue;

      try {
        const deleteRequest = (confirmReferenced = false, confirmLocalOnly = false) =>
          vonFetch(API.deleteMedia, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({
              path: item.path || item.name,
              confirmReferenced,
              confirmLocalOnly,
            }),
          });
        let confirmedReferenced = false;
        let res = await deleteRequest();
        let data = await res.json();
        if (res.status === 409 && data.requiresConfirmation === true) {
          if (!confirm(`${item.name}: ${data.error}`)) continue;
          confirmedReferenced = true;
          res = await deleteRequest(true);
          data = await res.json();
        }
        if (res.status === 409 && data.requiresLocalOnlyConfirmation === true) {
          if (!confirm(`${item.name}: ${data.error}`)) continue;
          res = await deleteRequest(confirmedReferenced, true);
          data = await res.json();
        }
        if (data.success) {
          deleted++;
          keptCopies += Number(data.keptVariants) || 0;
        } else {
          throw new Error(data.error || 'Delete failed'); // Throw to catch in outer block
        }
      } catch (error) {
        failed++;
        lastError = error instanceof Error ? error.message : '';
      }
    }

    // Refresh media list
    await fetchMedia(pagination.currentPage, searchQuery);
    setSelectedItems(new Set());
    setIsDeleting(false);

    if (deleted > 0) {
      const keptNote =
        keptCopies === 0
          ? ''
          : keptCopies === 1
            ? '. 1 small copy was kept because something still uses it.'
            : `. ${keptCopies} small copies were kept because something still uses them.`;
      toast.success(`Deleted ${deleted} file(s)${keptNote}`);
    }
    if (failed > 0) {
      toast.error(`Failed to delete ${failed} file(s). ${lastError}`.trim());
    }
  };

  // Toggle selection
  const toggleSelection = (itemId: string, e?: React.MouseEvent) => {
    e?.stopPropagation();
    const newSelected = new Set(selectedItems);
    if (newSelected.has(itemId)) {
      newSelected.delete(itemId);
    } else {
      newSelected.add(itemId);
    }
    setSelectedItems(newSelected);
  };

  // Select all / deselect all
  const toggleSelectAll = () => {
    if (selectedItems.size === filteredMedia.length && filteredMedia.length > 0) {
      setSelectedItems(new Set());
    } else {
      setSelectedItems(new Set(filteredMedia.map((m) => m.id)));
    }
  };

  const handleDrop = (e: React.DragEvent) => {
    e.preventDefault();
    void handleUpload(Array.from(e.dataTransfer.files));
  };

  const handleUpdateMeta = async () => {
    if (!editMeta.id) return;
    setMetaLoading(true);
    try {
      const res = await vonFetch(API.updateMedia, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({
          id: editMeta.id,
          alt_text: editMeta.alt,
          caption: editMeta.caption,
          description: editMeta.desc,
        }),
      });
      const data = await res.json();
      if (data.success) {
        toast.success('File details saved');
        setSaveSuccess(true);
        setTimeout(() => setSaveSuccess(false), 2000);
        // Update local state
        setMedia((prev) =>
          prev.map((m) =>
            m.id === editMeta.id
              ? {
                  ...m,
                  altText: editMeta.alt,
                  caption: editMeta.caption,
                  description: editMeta.desc,
                }
              : m
          )
        );
      } else {
        toast.error(data.error || 'Update failed');
      }
    } catch (e) {
      toast.error('Failed to save details');
      console.error('Update meta error:', e);
    } finally {
      setMetaLoading(false);
    }
  };

  const filteredMedia = media;

  const handleSearch = (event: React.FormEvent) => {
    event.preventDefault();
    const normalizedSearch = commitSearch();
    if (normalizedSearch === searchQuery) {
      void fetchMedia(1, normalizedSearch);
    }
  };

  // Keyboard navigation for lightbox
  useEffect(() => {
    if (lightboxIndex === null) return;

    const handleKeyDown = (e: KeyboardEvent) => {
      if (e.key === 'Escape') setLightboxIndex(null);
      // Arrow keys belong to the ALT or caption field while someone types there.
      if ((e.target as HTMLElement | null)?.closest?.('input, textarea, select')) return;
      if (e.key === 'ArrowLeft')
        setLightboxIndex((prev) =>
          prev !== null ? (prev - 1 + filteredMedia.length) % filteredMedia.length : null
        );
      if (e.key === 'ArrowRight')
        setLightboxIndex((prev) => (prev !== null ? (prev + 1) % filteredMedia.length : null));
    };

    window.addEventListener('keydown', handleKeyDown);
    return () => window.removeEventListener('keydown', handleKeyDown);
  }, [lightboxIndex, filteredMedia.length]);

  const handleDoubleClick = (item: MediaItem) => {
    if (item.type !== 'image') return;
    const index = filteredMedia.findIndex((m) => m.id === item.id);
    if (index !== -1) setLightboxIndex(index);
  };

  return (
    <div className="space-y-6 animate-fade-in">
      {/* Lightbox Overlay */}
      <AdminModal
        isOpen={lightboxIndex !== null && Boolean(filteredMedia[lightboxIndex])}
        onClose={() => setLightboxIndex(null)}
        ariaLabel="Edit media details"
        className="h-full w-full max-w-7xl"
      >
        {lightboxIndex !== null && filteredMedia[lightboxIndex] && (
          <>
            <button
              type="button"
              onClick={() => setLightboxIndex(null)}
              className="absolute right-2 top-2 z-100 flex h-11 w-11 items-center justify-center rounded-full bg-black/50 text-white/80 transition-all hover:bg-black/70 hover:text-white sm:right-4 sm:top-4"
              aria-label="Close media details"
            >
              <X size={24} />
            </button>

            {/* Navigation Buttons removed from here to be moved inside Image Column */}

            <div className="flex h-full w-full flex-col overflow-y-auto rounded-2xl border border-slate-200 bg-white shadow-2xl dark:border-white/10 dark:bg-admin-canvas md:flex-row md:overflow-hidden">
              {/* IMAGE COLUMN (70%) */}
              <div className="relative flex min-h-64 flex-1 flex-col items-center justify-center bg-slate-50 p-4 dark:bg-black md:min-h-0">
                {/* Desktop Navigation Buttons INSIDE Image Column to prevent overlap */}
                {filteredMedia.length > 1 && (
                  <>
                    <button
                      onClick={(e) => {
                        e.stopPropagation();
                        setLightboxIndex(
                          (lightboxIndex - 1 + filteredMedia.length) % filteredMedia.length
                        );
                      }}
                      className="absolute left-4 top-1/2 -translate-y-1/2 text-slate-400 hover:text-blue-500 p-4 hover:bg-white/10 dark:hover:bg-admin-panel rounded-full transition-all z-50 hidden md:block dark:hover:text-white dark:text-gray-400"
                    >
                      <svg
                        xmlns="http://www.w3.org/2000/svg"
                        width="48"
                        height="48"
                        viewBox="0 0 24 24"
                        fill="none"
                        stroke="currentColor"
                        strokeWidth="2.5"
                        strokeLinecap="round"
                        strokeLinejoin="round"
                      >
                        <path d="m15 18-6-6 6-6" />
                      </svg>
                    </button>
                    <button
                      onClick={(e) => {
                        e.stopPropagation();
                        setLightboxIndex((lightboxIndex + 1) % filteredMedia.length);
                      }}
                      className="absolute right-4 top-1/2 -translate-y-1/2 text-slate-400 hover:text-blue-500 p-4 hover:bg-white/10 dark:hover:bg-admin-panel rounded-full transition-all z-50 hidden md:block dark:hover:text-white dark:text-gray-400"
                    >
                      <svg
                        xmlns="http://www.w3.org/2000/svg"
                        width="48"
                        height="48"
                        viewBox="0 0 24 24"
                        fill="none"
                        stroke="currentColor"
                        strokeWidth="2.5"
                        strokeLinecap="round"
                        strokeLinejoin="round"
                      >
                        <path d="m9 18 6-6-6-6" />
                      </svg>
                    </button>
                  </>
                )}

                <img
                  src={filteredMedia[lightboxIndex].webpUrl || filteredMedia[lightboxIndex].url}
                  alt={filteredMedia[lightboxIndex].name}
                  className="max-w-full max-h-full object-contain select-none shadow-lg"
                />

                {/* Mobile Navigation */}
                <div className="flex md:hidden gap-8 mt-4">
                  <button
                    onClick={() =>
                      setLightboxIndex(
                        (lightboxIndex - 1 + filteredMedia.length) % filteredMedia.length
                      )
                    }
                    className="flex h-11 w-11 items-center justify-center rounded-full bg-slate-200 text-slate-600 dark:bg-admin-panel dark:text-white"
                    aria-label="Previous media item"
                  >
                    <svg
                      xmlns="http://www.w3.org/2000/svg"
                      width="24"
                      height="24"
                      viewBox="0 0 24 24"
                      fill="none"
                      stroke="currentColor"
                      strokeWidth="2"
                      strokeLinecap="round"
                      strokeLinejoin="round"
                      className="rotate-180"
                    >
                      <path d="m9 18 6-6-6-6" />
                    </svg>
                  </button>
                  <button
                    onClick={() => setLightboxIndex((lightboxIndex + 1) % filteredMedia.length)}
                    className="flex h-11 w-11 items-center justify-center rounded-full bg-slate-200 text-slate-600 dark:bg-admin-panel dark:text-white"
                    aria-label="Next media item"
                  >
                    <svg
                      xmlns="http://www.w3.org/2000/svg"
                      width="24"
                      height="24"
                      viewBox="0 0 24 24"
                      fill="none"
                      stroke="currentColor"
                      strokeWidth="2"
                      strokeLinecap="round"
                      strokeLinejoin="round"
                    >
                      <path d="m9 18 6-6-6-6" />
                    </svg>
                  </button>
                </div>

                <div className="absolute bottom-6 left-1/2 -translate-x-1/2 flex flex-col items-center gap-2">
                  <div className="text-slate-600 dark:text-white/70 text-sm font-medium bg-white/80 dark:bg-white/10 backdrop-blur-md px-4 py-2 rounded-full border border-slate-200 dark:border-white/10 shadow-xs">
                    {lightboxIndex + 1} / {filteredMedia.length}
                  </div>
                </div>
              </div>

              {/* EDITOR COLUMN (30%) */}
              <div className="flex h-auto w-full shrink-0 flex-col overflow-hidden border-t border-slate-200 bg-white dark:border-white/10 dark:bg-admin-canvas md:h-full md:w-87.5 md:border-l md:border-t-0 lg:w-100">
                <div className="p-6 border-b border-slate-200 dark:border-white/10 flex items-center justify-between bg-slate-50 dark:bg-white/5">
                  <h3 className="text-xl font-bold text-slate-800 dark:text-white flex items-center gap-2">
                    <FileText className="text-blue-500" size={20} />
                    Edit Media
                  </h3>
                </div>

                <div className="flex-1 overflow-y-auto p-6 space-y-6">
                  {/* Filename Info */}
                  <div className="pb-4 border-b border-slate-100 dark:border-white/5">
                    <span className="text-[10px] uppercase tracking-widest text-slate-400 dark:text-gray-400 font-bold mb-1 block">
                      Main File Information
                    </span>
                    <p className="text-sm text-slate-800 dark:text-white font-medium break-all">
                      {filteredMedia[lightboxIndex].name}
                    </p>
                    <div className="mt-2 flex gap-3 text-[11px] text-slate-500 dark:text-gray-400">
                      <span>{filteredMedia[lightboxIndex].extension?.toUpperCase()}</span>
                      <span>{filteredMedia[lightboxIndex].size || '0 B'}</span>
                    </div>
                  </div>

                  {/* Alt Text */}
                  <div className="space-y-2">
                    <span className="text-xs font-bold text-slate-500 dark:text-gray-400 flex items-center justify-between">
                      ALT TEXT
                      <span className="text-[10px] text-blue-500 font-bold">SEO FOCUS</span>
                    </span>
                    <input
                      aria-label="SEO FOCUS"
                      id="mediamanager-510"
                      name="mediamanager510"
                      type="text"
                      value={editMeta.alt}
                      onChange={(e) => setEditMeta({ ...editMeta, alt: e.target.value })}
                      className="w-full px-4 py-3 bg-slate-50 dark:bg-white/5 border border-slate-200 dark:border-white/10 rounded-xl text-slate-900 dark:text-white text-sm focus:ring-2 focus:ring-blue-500 outline-hidden transition-all placeholder:text-slate-400 dark:focus:ring-gray-400"
                      placeholder="Alternative text..."
                    />
                  </div>

                  {/* Caption */}
                  <div className="space-y-2">
                    <span className="text-xs font-bold text-slate-500 dark:text-gray-400">
                      CAPTION
                    </span>
                    <textarea
                      id="mediamanager-524"
                      name="mediamanager524"
                      aria-label="CAPTION"
                      rows={3}
                      value={editMeta.caption}
                      onChange={(e) => setEditMeta({ ...editMeta, caption: e.target.value })}
                      className="w-full px-4 py-3 bg-slate-50 dark:bg-white/5 border border-slate-200 dark:border-white/10 rounded-xl text-slate-900 dark:text-white text-sm focus:ring-2 focus:ring-blue-500 outline-hidden transition-all resize-none placeholder:text-slate-400 dark:focus:ring-gray-400"
                      placeholder="Brief description underneath..."
                    />
                  </div>

                  {/* Description */}
                  <div className="space-y-2">
                    <span className="text-xs font-bold text-slate-500 dark:text-gray-400">
                      DESCRIPTION
                    </span>
                    <textarea
                      aria-label="DESCRIPTION"
                      id="mediamanager-538"
                      name="mediamanager538"
                      rows={4}
                      value={editMeta.desc}
                      onChange={(e) => setEditMeta({ ...editMeta, desc: e.target.value })}
                      className="w-full px-4 py-3 bg-slate-50 dark:bg-white/5 border border-slate-200 dark:border-white/10 rounded-xl text-slate-900 dark:text-white text-sm focus:ring-2 focus:ring-blue-500 outline-hidden transition-all resize-none placeholder:text-slate-400 dark:focus:ring-gray-400"
                      placeholder="Long notes or details..."
                    />
                  </div>
                </div>

                {/* Footer Action */}
                <div className="p-6 bg-slate-50 dark:bg-white/5 border-t border-slate-200 dark:border-white/10">
                  <button
                    onClick={handleUpdateMeta}
                    disabled={metaLoading || saveSuccess}
                    className={`w-full py-3.5 rounded-xl font-bold transition-all flex items-center justify-center gap-2 disabled:opacity-50 ${
                      saveSuccess
                        ? 'bg-green-600 text-white shadow-lg shadow-green-600/20 scale-[0.98]'
                        : 'bg-blue-600 hover:bg-blue-700 text-white shadow-lg shadow-blue-600/20 dark:bg-admin-hover dark:hover:bg-admin-hover-strong dark:shadow-none'
                    }`}
                  >
                    {metaLoading ? (
                      <RefreshCw className="animate-spin" size={20} />
                    ) : saveSuccess ? (
                      <Check size={20} className="animate-in zoom-in" />
                    ) : (
                      <Save size={20} />
                    )}
                    {saveSuccess ? 'Changes Saved!' : 'Save Details'}
                  </button>
                  <p className="text-[10px] text-slate-400 text-center mt-3 lowercase dark:text-gray-400">
                    Syncs to Gallery and Search Engines
                  </p>
                </div>
              </div>
            </div>
          </>
        )}
      </AdminModal>

      <div className="flex flex-col md:flex-row md:items-center justify-between gap-4">
        <div>
          <h2 className="text-2xl font-bold text-slate-800 dark:text-white">Media Gallery</h2>
          <p className="text-slate-500 text-sm dark:text-gray-400">
            Manage your site's images and files. Select files normally or use Edit details to open
            an image. {pagination.totalItems} files
          </p>
        </div>
        <div className="flex flex-wrap items-center gap-3">
          <button
            onClick={() => fetchMedia(pagination.currentPage, searchQuery)}
            className="flex items-center gap-2 px-4 py-2 bg-slate-100 dark:bg-admin-hover text-slate-600 dark:text-slate-300 rounded-lg hover:bg-slate-200 dark:hover:bg-admin-hover-strong transition"
            disabled={isLoading}
          >
            <RefreshCw size={18} className={isLoading ? 'animate-spin' : ''} /> Refresh
          </button>
          <input
            id="mediamanager-596"
            name="mediamanager596"
            type="file"
            ref={fileInputRef}
            onChange={handleFileSelect}
            accept="image/*"
            multiple
            disabled={isUploading}
            className="hidden"
          />
          <button
            onClick={() => fileInputRef.current?.click()}
            disabled={isUploading}
            className="flex items-center gap-2 px-4 py-2 bg-blue-600 text-white rounded-lg hover:bg-blue-700 transition disabled:opacity-50 dark:bg-admin-hover dark:hover:bg-admin-hover-strong"
          >
            <Upload size={18} /> {isUploading ? 'Uploading...' : 'Upload Media'}
          </button>
        </div>
      </div>

      {/* Error Alert */}
      {[
        { label: 'media list error', message: error, dismiss: () => setError(null) },
        { label: 'upload error', message: uploadError, dismiss: () => setUploadError(null) },
      ].map(({ label, message, dismiss }) =>
        message ? (
          <div
            key={label}
            role="alert"
            className="flex items-center justify-between gap-2 rounded-lg border border-red-200 bg-red-50 p-4 text-red-600 dark:border-red-800 dark:bg-red-900/20 dark:text-red-400"
          >
            <span className="min-w-0 wrap-break-word">{message}</span>
            <button type="button" aria-label={`Dismiss ${label}`} onClick={dismiss}>
              <X size={18} />
            </button>
          </div>
        ) : null
      )}

      {/* Toolbar */}
      <div className="flex flex-col items-stretch justify-between gap-4 rounded-xl border border-slate-200 bg-white p-4 shadow-xs dark:border-admin-border dark:bg-admin-panel lg:flex-row lg:items-center">
        <div className="flex w-full flex-col gap-3 sm:flex-row sm:items-center lg:w-auto">
          {/* Select All Checkbox */}
          <button
            onClick={toggleSelectAll}
            className="flex items-center gap-2 px-3 py-2 text-sm text-slate-600 dark:text-slate-300 hover:bg-slate-100 dark:hover:bg-admin-hover rounded-lg transition"
            title={
              selectedItems.size === filteredMedia.length && filteredMedia.length > 0
                ? 'Deselect All'
                : 'Select All'
            }
          >
            {selectedItems.size === filteredMedia.length && filteredMedia.length > 0 ? (
              <CheckSquare size={18} className="text-blue-500" />
            ) : (
              <Square size={18} />
            )}
            <span className="hidden sm:inline">
              {selectedItems.size > 0 ? `${selectedItems.size} selected` : 'Select All'}
            </span>
          </button>

          {/* Batch Delete Button */}
          {selectedItems.size > 0 && canManageMediaDestructiveActions && (
            <button
              onClick={() => handleDelete(Array.from(selectedItems))}
              disabled={isDeleting}
              className="flex items-center gap-2 px-4 py-2 bg-red-600 text-white rounded-lg hover:bg-red-700 transition disabled:opacity-50"
            >
              <Trash2 size={18} />
              {isDeleting ? 'Deleting...' : `Delete (${selectedItems.size})`}
            </button>
          )}

          <form onSubmit={handleSearch} className="relative flex min-w-0 flex-1 sm:w-80">
            <Search
              className="absolute left-3 top-1/2 -translate-y-1/2 text-slate-400 dark:text-gray-400"
              size={18}
            />
            <input
              id="search-files"
              name="searchFiles"
              aria-label="Search files..."
              type="text"
              inputMode="search"
              placeholder="Search files..."
              maxLength={120}
              value={searchInput}
              onChange={(e) => setSearchInput(e.target.value)}
              className="w-full border border-slate-200 bg-slate-50 py-2 pl-10 pr-28 text-sm outline-hidden focus:ring-2 focus:ring-blue-500 dark:border-admin-border dark:bg-admin-canvas dark:text-white dark:focus:ring-gray-400"
            />
            {searchInput !== '' && (
              <button
                type="button"
                onClick={() => setSearchInput('')}
                className="absolute right-19 top-1/2 flex -translate-y-1/2 items-center justify-center rounded-sm p-1 text-slate-400 hover:bg-slate-200 hover:text-slate-700 dark:hover:bg-admin-border dark:hover:text-white dark:text-gray-400"
                title="Clear search"
                aria-label="Clear media search"
              >
                <X size={14} />
              </button>
            )}
            <button
              type="submit"
              className="absolute right-1 top-1/2 -translate-y-1/2 rounded-md bg-blue-600 px-3 py-1.5 text-xs font-bold text-white hover:bg-blue-700 dark:bg-admin-hover dark:hover:bg-admin-hover-strong"
            >
              Search
            </button>
          </form>
        </div>
        <div className="flex items-center gap-2 self-end rounded-lg bg-slate-100 p-1 dark:bg-admin-hover lg:self-auto">
          <button
            onClick={() => setViewMode('grid')}
            className={`p-2 rounded-sm ${viewMode === 'grid' ? 'bg-white dark:bg-gray-200 shadow-xs text-blue-600 dark:text-gray-900' : 'text-slate-500 hover:text-slate-700 dark:text-gray-400'}`}
          >
            <Grid size={18} />
          </button>
          <button
            onClick={() => setViewMode('list')}
            className={`p-2 rounded-sm ${viewMode === 'list' ? 'bg-white dark:bg-gray-200 shadow-xs text-blue-600 dark:text-gray-900' : 'text-slate-500 hover:text-slate-700 dark:text-gray-400'}`}
          >
            <ListIcon size={18} />
          </button>
        </div>
      </div>

      {/* Drop Zone + Content */}
      <div
        className="grid grid-cols-1 lg:grid-cols-4 gap-6"
        onDragOver={(e) => e.preventDefault()}
        onDrop={handleDrop}
      >
        {/* File Grid */}
        <div className="space-y-6 lg:col-span-3">
          {isLoading ? (
            <div className="flex items-center justify-center h-64 bg-slate-50 dark:bg-admin-canvas/50 rounded-xl border border-dashed border-slate-300 dark:border-admin-border">
              <RefreshCw size={32} className="text-slate-400 animate-spin dark:text-gray-400" />
            </div>
          ) : filteredMedia.length === 0 ? (
            <div
              className="flex flex-col items-center justify-center h-64 bg-slate-50 dark:bg-admin-canvas/50 rounded-xl border border-dashed border-slate-300 dark:border-admin-border cursor-pointer hover:border-blue-400 transition-colors dark:hover:border-gray-400"
              onClick={() => fileInputRef.current?.click()}
            >
              <Upload size={48} className="text-slate-300 mb-4" />
              <p className="text-slate-500 text-sm dark:text-gray-400">
                No files found. Click or drag files to upload.
              </p>
            </div>
          ) : viewMode === 'grid' ? (
            <div className="grid grid-cols-2 md:grid-cols-4 lg:grid-cols-8 gap-4">
              {filteredMedia.map((item) => (
                <div
                  key={item.id}
                  onClick={() => {
                    // If item is already selected, deselect it. Otherwise, select it.
                    if (selectedItems.has(item.id) && selectedItems.size === 1) {
                      toggleSelection(item.id);
                    } else {
                      setSelectedItems(new Set([item.id]));
                    }
                  }}
                  onDoubleClick={() => handleDoubleClick(item)}
                  className={`group relative aspect-square bg-slate-100 dark:bg-admin-canvas rounded-xl overflow-hidden cursor-pointer border-2 transition-all ${selectedItems.has(item.id) ? 'border-blue-500 ring-2 ring-blue-500/30 dark:border-gray-400 dark:ring-gray-400/30' : 'border-transparent hover:border-slate-300 dark:hover:border-gray-400'}`}
                >
                  {/* Checkbox */}
                  <button
                    onClick={(e) => toggleSelection(item.id, e)}
                    className={`absolute top-2 left-2 z-10 p-1 rounded-sm ${selectedItems.has(item.id) ? 'bg-blue-500 text-white dark:bg-admin-hover' : 'bg-black/40 text-white opacity-0 group-hover:opacity-100'} transition-all`}
                  >
                    {selectedItems.has(item.id) ? <CheckSquare size={18} /> : <Square size={18} />}
                  </button>
                  {item.type === 'image' && (
                    <button
                      type="button"
                      onClick={(event) => {
                        event.stopPropagation();
                        handleDoubleClick(item);
                      }}
                      className="absolute bottom-2 right-2 z-10 flex min-h-9 items-center gap-1 rounded-lg bg-black/70 px-2.5 py-1.5 text-xs font-semibold text-white opacity-100 shadow-lg transition-opacity sm:opacity-0 sm:group-hover:opacity-100 sm:group-focus-within:opacity-100"
                      aria-label={`Edit details for ${item.name}`}
                    >
                      <FileText size={14} />
                      Edit
                    </button>
                  )}

                  {item.type === 'image' ? (
                    <img
                      src={item.webpUrl || item.url}
                      alt={item.name}
                      className="w-full h-full object-cover"
                      loading="lazy"
                    />
                  ) : (
                    <div className="w-full h-full flex flex-col items-center justify-center text-slate-400 dark:text-gray-400">
                      <Folder size={48} className="mb-2 text-yellow-500" />
                      <span className="text-xs font-medium px-2 text-center">{item.name}</span>
                    </div>
                  )}
                  <div className="absolute inset-0 bg-black/50 opacity-0 group-hover:opacity-100 transition-opacity flex items-center justify-center pointer-events-none">
                    <span className="text-white text-xs font-medium truncate px-2">
                      {item.name}
                    </span>
                  </div>
                </div>
              ))}
            </div>
          ) : (
            <div className="overflow-x-auto rounded-xl border border-slate-200 bg-white shadow-xs dark:border-admin-border dark:bg-admin-panel">
              <table className="w-full min-w-170 text-sm text-left">
                <thead className="bg-slate-50 dark:bg-admin-canvas border-b border-slate-200 dark:border-admin-border font-medium text-slate-500 dark:text-gray-400">
                  <tr>
                    <th className="p-4 w-12">
                      <button
                        onClick={toggleSelectAll}
                        className="text-slate-400 hover:text-blue-500 dark:hover:text-white dark:text-gray-400"
                      >
                        {selectedItems.size === filteredMedia.length && filteredMedia.length > 0 ? (
                          <CheckSquare size={18} className="text-blue-500" />
                        ) : (
                          <Square size={18} />
                        )}
                      </button>
                    </th>
                    <th className="p-4">Name</th>
                    <th className="p-4">Size</th>
                    <th className="p-4">Uploaded</th>
                    <th className="p-4 text-right">Actions</th>
                  </tr>
                </thead>
                <tbody>
                  {filteredMedia.map((item) => (
                    <tr
                      key={item.id}
                      onClick={() => {
                        toggleSelection(item.id);
                      }}
                      onDoubleClick={() => handleDoubleClick(item)}
                      className={`border-b last:border-0 border-slate-100 dark:border-white/10 cursor-pointer hover:bg-(--admin-table-row-hover) dark:hover:bg-admin-hover/50 ${selectedItems.has(item.id) ? 'bg-blue-50 dark:bg-admin-hover-strong/20' : ''}`}
                    >
                      <td className="p-4">
                        <button
                          onClick={(e) => toggleSelection(item.id, e)}
                          className="text-slate-400 hover:text-blue-500 dark:hover:text-white dark:text-gray-400"
                        >
                          {selectedItems.has(item.id) ? (
                            <CheckSquare size={18} className="text-blue-500" />
                          ) : (
                            <Square size={18} />
                          )}
                        </button>
                      </td>
                      <td className="p-4 flex items-center gap-3 dark:text-white">
                        {item.type === 'image' ? (
                          <Image size={16} className="text-blue-500" />
                        ) : (
                          <Folder size={16} className="text-yellow-500" />
                        )}
                        <span className="truncate max-w-50">{item.name}</span>
                      </td>
                      <td className="p-4 text-slate-500 dark:text-gray-400">{item.size}</td>
                      <td className="p-4 text-slate-500 dark:text-gray-400">{item.uploadedAt}</td>
                      <td className="p-4 text-right">
                        {item.type === 'image' && (
                          <button
                            type="button"
                            onClick={(event) => {
                              event.stopPropagation();
                              handleDoubleClick(item);
                            }}
                            className="admin-action-edit mr-2 rounded-lg px-2 py-1.5 text-xs font-semibold text-blue-600 transition hover:bg-blue-50 dark:text-gray-200 dark:hover:bg-admin-hover-strong/20"
                          >
                            Edit details
                          </button>
                        )}
                        {canManageMediaDestructiveActions && (
                          <button
                            onClick={(e) => {
                              e.stopPropagation();
                              handleDelete([item.id]);
                            }}
                            className="admin-action-delete p-1 hover:bg-red-50 text-slate-400 hover:text-red-500 rounded-sm transition mr-2 dark:text-gray-400"
                            title="Delete Selected"
                          >
                            <Trash2 size={16} />
                          </button>
                        )}
                      </td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
          )}

          {/* Pagination Controls */}
          <SmartPagination
            currentPage={pagination.currentPage}
            totalPages={pagination.totalPages}
            onPageChange={(page) => fetchMedia(page, searchQuery)}
            itemsPerPage={pagination.limit}
            totalItems={pagination.totalItems}
          />
        </div>

        {/* Sidebar Details */}
        {/* Details Sidebar */}
        {selectedItems.size > 0 ? (
          <div className="lg:col-span-1 bg-white dark:bg-admin-panel rounded-xl shadow-xs border border-slate-200 dark:border-admin-border p-6 sticky top-6">
            <h3 className="font-bold text-lg mb-4 dark:text-white">File Details</h3>
            {selectedItems.size === 1 ? (
              (() => {
                const id = Array.from(selectedItems)[0];
                const item = media.find((m) => m.id === id);
                if (!item) return null;
                return (
                  <div className="space-y-4">
                    <div className="aspect-video bg-slate-100 dark:bg-admin-canvas rounded-lg overflow-hidden flex items-center justify-center border border-slate-200 dark:border-admin-border">
                      {item.type === 'image' ? (
                        <img
                          src={item.url}
                          alt={item.name}
                          className="max-w-full max-h-full object-contain"
                        />
                      ) : (
                        <FileText size={48} className="text-slate-400 dark:text-gray-400" />
                      )}
                    </div>

                    <div>
                      <span className="text-xs font-bold text-slate-500 uppercase tracking-wider block mb-1 dark:text-gray-400">
                        Alt Text
                      </span>
                      <input
                        aria-label="Alternative text for accessibility"
                        id="alternative-text-for-accessibility"
                        name="alternativeTextForAccessibility"
                        type="text"
                        className="w-full text-sm p-2 border border-slate-300 dark:border-admin-border-strong rounded-sm bg-slate-50 dark:bg-admin-canvas text-slate-800 dark:text-slate-200"
                        placeholder="Alternative text for accessibility"
                        maxLength={255}
                        value={editMeta.alt}
                        onChange={(e) => setEditMeta((prev) => ({ ...prev, alt: e.target.value }))}
                      />
                      <p className="text-[10px] text-slate-400 mt-1 dark:text-gray-400">
                        Crucial for SEO and Screen Readers
                      </p>
                    </div>

                    <div>
                      <span className="text-xs font-bold text-slate-500 uppercase tracking-wider block mb-1 dark:text-gray-400">
                        Caption
                      </span>
                      <textarea
                        id="image-caption"
                        name="imageCaption"
                        aria-label="Image caption..."
                        rows={2}
                        className="w-full text-sm p-2 border border-slate-300 dark:border-admin-border-strong rounded-sm bg-slate-50 dark:bg-admin-canvas text-slate-800 dark:text-slate-200"
                        placeholder="Image caption..."
                        maxLength={5000}
                        value={editMeta.caption}
                        onChange={(e) =>
                          setEditMeta((prev) => ({ ...prev, caption: e.target.value }))
                        }
                      />
                    </div>

                    <div>
                      <span className="text-xs font-bold text-slate-500 uppercase tracking-wider block mb-1 dark:text-gray-400">
                        Description
                      </span>
                      <textarea
                        aria-label="Long description..."
                        id="long-description"
                        name="longDescription"
                        rows={3}
                        className="w-full text-sm p-2 border border-slate-300 dark:border-admin-border-strong rounded-sm bg-slate-50 dark:bg-admin-canvas text-slate-800 dark:text-slate-200"
                        placeholder="Long description..."
                        maxLength={10000}
                        value={editMeta.desc}
                        onChange={(e) => setEditMeta((prev) => ({ ...prev, desc: e.target.value }))}
                      />
                    </div>

                    <button
                      onClick={handleUpdateMeta}
                      disabled={metaLoading}
                      className="w-full py-2 bg-blue-600 hover:bg-blue-700 text-white rounded-sm font-medium transition-colors disabled:opacity-50 dark:bg-admin-hover dark:hover:bg-admin-hover-strong"
                    >
                      {metaLoading ? 'Saving...' : 'Save Meta Info'}
                    </button>

                    <hr className="border-slate-200 dark:border-admin-border my-4" />

                    <div className="space-y-3 text-xs text-slate-500 dark:text-gray-400">
                      <div>
                        <span className="font-semibold block text-slate-700 dark:text-slate-300">
                          Filename
                        </span>
                        <span className="break-all">{item.name}</span>
                      </div>
                      <div className="grid grid-cols-2 gap-2">
                        <div>
                          <span className="font-semibold block text-slate-700 dark:text-slate-300">
                            Size
                          </span>
                          {item.size}
                        </div>
                        <div>
                          <span className="font-semibold block text-slate-700 dark:text-slate-300">
                            Format
                          </span>
                          {item.extension?.toUpperCase() || item.type?.toUpperCase()}
                        </div>
                      </div>
                      <div>
                        <span className="font-semibold block text-slate-700 dark:text-slate-300">
                          Uploaded
                        </span>
                        {item.uploadedAt}
                      </div>
                      <div>
                        <span className="font-semibold block text-slate-700 dark:text-slate-300">
                          URL
                        </span>
                        <div className="flex gap-2 mt-1">
                          <input
                            id="mediamanager-947"
                            name="mediamanager947"
                            aria-label="Media URL"
                            readOnly
                            value={item.url}
                            className="flex-1 bg-slate-100 dark:bg-admin-canvas border border-slate-300 dark:border-admin-border-strong rounded-sm px-2 py-1 select-all text-slate-600 dark:text-slate-300"
                          />
                          <button
                            onClick={() => {
                              navigator.clipboard.writeText(item.url);
                              toast.success('Copied!');
                            }}
                            className="p-1 hover:bg-slate-200 dark:hover:bg-admin-hover rounded-sm text-slate-600 dark:text-slate-300"
                            title="Copy URL"
                          >
                            <Copy size={14} />
                          </button>
                        </div>
                      </div>
                    </div>
                    {canManageMediaDestructiveActions && (
                      <div className="mt-8 pt-4 border-t border-slate-100 dark:border-admin-border">
                        <button
                          onClick={() => handleDelete([item.id])} // Fixed: Pass array
                          className="admin-action-delete w-full py-2 bg-red-50 dark:bg-red-900/20 text-red-600 dark:text-red-400 rounded-lg hover:bg-red-100 dark:hover:bg-red-900/30 font-medium flex items-center justify-center gap-2 transition"
                        >
                          <Trash2 size={16} /> Delete File
                        </button>
                      </div>
                    )}
                  </div>
                );
              })()
            ) : (
              <div className="text-center py-8">
                <div className="bg-slate-100 dark:bg-admin-hover w-16 h-16 rounded-full flex items-center justify-center mx-auto mb-3">
                  <span className="text-xl font-bold text-slate-500 dark:text-slate-300">
                    {selectedItems.size}
                  </span>
                </div>
                <p className="text-slate-500 dark:text-gray-400">Items selected</p>
                {canManageMediaDestructiveActions && (
                  <div className="mt-6 flex justify-center">
                    <button
                      onClick={() => handleDelete(Array.from(selectedItems))} // Fixed: Use handleDelete with array
                      className="admin-action-delete flex items-center gap-2 px-4 py-2 bg-red-50 text-red-600 hover:bg-red-100 dark:bg-red-900/20 dark:text-red-400 dark:hover:bg-red-900/40 rounded-lg transition-colors"
                    >
                      <Trash2 size={16} /> Delete Selection
                    </button>
                  </div>
                )}
              </div>
            )}
          </div>
        ) : (
          <div className="lg:col-span-1 bg-slate-50 dark:bg-admin-canvas/50 rounded-xl border border-dashed border-slate-300 dark:border-admin-border p-8 text-center text-slate-400 sticky top-6 dark:text-gray-400">
            <Image size={48} className="mx-auto mb-3 opacity-50" />
            <p className="text-sm">Select a file to view details</p>
          </div>
        )}
      </div>
    </div>
  );
};
