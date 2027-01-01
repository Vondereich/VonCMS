import { useEffect, useRef, useState } from 'react';
import { API, BASE_PATH } from '../../../../../config/site.config';
import { vonFetch } from '../../../../../utils/api';

interface OffloadConfiguration {
  enabled: boolean;
  connected: boolean;
  keysReadable: boolean;
  removeLocal: boolean;
  euJurisdiction: boolean;
  accountId: string;
  bucket: string;
  deliveryOrigin: string;
  accessKeyConfigured: boolean;
  secretConfigured: boolean;
  revision: string;
  inUse: boolean;
}

interface ImageCounts {
  library: number;
  sent: number;
  waiting: number;
  unsupported: number;
}

interface SendBatch {
  after: number | null;
  sent: number;
  failed: number;
  unsupported: number;
  missing: number;
  failedInRow: number;
  problem: string;
}

interface CheckBatch {
  after: string | null;
  present: number;
  missing: number;
  repaired: number;
  unknown: number;
}

interface StorageResponse {
  configuration?: OffloadConfiguration;
  images?: ImageCounts;
  batch?: SendBatch | CheckBatch;
}

/**
 * Where new images go according to the saved R2 settings. 'only' keeps no server copy;
 * 'unconfirmed' waits for the owner to confirm the site after a move or restore.
 */
export type R2Storage = 'loading' | 'unknown' | 'unconfirmed' | 'off' | 'on' | 'only';

const savedStorage = (saved: OffloadConfiguration): R2Storage => {
  if (!saved.connected) return 'unconfirmed';
  if (!saved.enabled) return 'off';
  return saved.removeLocal ? 'only' : 'on';
};

const FIELDS = [
  { name: 'accountId', label: 'Cloudflare Account ID', type: 'text' },
  { name: 'bucket', label: 'Bucket name', type: 'text' },
  { name: 'deliveryOrigin', label: 'Public image address', type: 'url' },
] as const;

const LOAD_ERROR = 'Storage settings could not be loaded or saved.';

/** Images removed from this server only keep working when the web server asks VonCMS for them. */
async function missingImagesReachVonCms(): Promise<boolean> {
  const name = `von-check-${Math.random().toString(36).slice(2)}.png`;
  const response = await fetch(`${BASE_PATH}uploads/${name}`, { cache: 'no-store' });
  return response.headers.get('X-VonCMS-Media') === 'lookup';
}

export function MediaOffloadSettings({
  onStorageChange,
}: {
  onStorageChange: (storage: R2Storage) => void;
}) {
  const [configuration, setConfiguration] = useState<OffloadConfiguration | null>(null);
  const [images, setImages] = useState<ImageCounts | null>(null);
  const [accessKey, setAccessKey] = useState('');
  const [secretKey, setSecretKey] = useState('');
  const [busy, setBusy] = useState(false);
  const [task, setTask] = useState<'send' | 'check' | null>(null);
  const [canRepair, setCanRepair] = useState(false);
  const [reload, setReload] = useState(0);
  const [message, setMessage] = useState('');
  const [error, setError] = useState('');
  const stopTask = useRef(false);
  const continueAfter = useRef(0);
  const savedWithoutCopies = useRef(false);

  useEffect(() => {
    const controller = new AbortController();
    setConfiguration(null);
    setAccessKey('');
    setSecretKey('');
    setMessage('');
    setError('');
    setBusy(true);
    vonFetch(API.mediaOffload, { signal: controller.signal, cache: 'no-store' })
      .then(async (response) => {
        const data = await response.json();
        if (!response.ok || !data.success || !data.configuration) throw new Error(data.error);
        if (controller.signal.aborted) return;
        setConfiguration(data.configuration);
        savedWithoutCopies.current = savedStorage(data.configuration) === 'only';
        onStorageChange(savedStorage(data.configuration));
        setImages(data.images);
      })
      .catch((reason: unknown) => {
        if (controller.signal.aborted) return;
        onStorageChange('unknown');
        setError((reason instanceof Error && reason.message) || LOAD_ERROR);
      })
      .finally(() => {
        if (!controller.signal.aborted) setBusy(false);
      });
    return () => {
      controller.abort();
      stopTask.current = true;
    };
  }, [reload, onStorageChange]);

  const post = async (body: Record<string, unknown>): Promise<StorageResponse> => {
    const response = await vonFetch(API.mediaOffload, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify(body),
    });
    const data = await response.json();
    if (!response.ok || !data.success) {
      throw new Error(typeof data.error === 'string' ? data.error : LOAD_ERROR);
    }
    if (data.configuration) {
      setConfiguration(data.configuration);
      savedWithoutCopies.current = savedStorage(data.configuration) === 'only';
      onStorageChange(savedStorage(data.configuration));
    }
    if (data.images) setImages(data.images);
    return data;
  };

  const run = async (work: () => Promise<string>) => {
    if (busy) return;
    setBusy(true);
    setError('');
    setMessage('');
    try {
      setMessage(await work());
    } catch (reason) {
      setError((reason instanceof Error && reason.message) || LOAD_ERROR);
    } finally {
      setBusy(false);
      setTask(null);
    }
  };

  const save = (enabled: boolean) =>
    run(async () => {
      if (!configuration) return '';
      if (
        !enabled &&
        configuration.enabled &&
        !window.confirm(
          'New images will stay on this server. Images already in R2 still load from there, so keep the bucket and its public address active. Turn off R2?'
        )
      ) {
        return '';
      }
      if (
        enabled &&
        configuration.removeLocal &&
        !savedWithoutCopies.current &&
        !window.confirm(
          'New images will be stored in R2 only, with no copy on this server. If the bucket is deleted, those images are lost, so keep your own backup of it. Continue?'
        )
      ) {
        return '';
      }
      if (configuration.removeLocal && !(await missingImagesReachVonCms())) {
        throw new Error(
          'This server does not pass missing images to VonCMS yet, so keep the server copies. On Apache, run Repair .htaccess. On Nginx, use the upload rules in docs/VPS.md.'
        );
      }
      await post({
        action: 'save',
        enabled,
        euJurisdiction: configuration.euJurisdiction,
        removeLocal: configuration.removeLocal,
        accountId: configuration.accountId.trim(),
        bucket: configuration.bucket.trim(),
        deliveryOrigin: configuration.deliveryOrigin.trim(),
        revision: configuration.revision,
        ...(accessKey ? { accessKey: accessKey.trim() } : {}),
        ...(secretKey ? { secretKey: secretKey.trim() } : {}),
      });
      setAccessKey('');
      setSecretKey('');
      return 'Storage settings saved.';
    });

  const connect = (kind: 'moved' | 'copy') =>
    run(async () => {
      await post({ action: 'connect', kind, revision: configuration?.revision });
      return 'Site confirmed. Turn on R2 when you are ready.';
    });

  const forget = () =>
    run(async () => {
      if (
        !window.confirm(
          'Remove the Account ID, bucket, image address and both keys from this site? The bucket and any files left in it stay in Cloudflare. Delete the API token there if you no longer need it.'
        )
      ) {
        return '';
      }
      await post({ action: 'forget', revision: configuration?.revision });
      setAccessKey('');
      setSecretKey('');
      return 'Saved R2 details removed.';
    });

  const sendImages = () =>
    run(async () => {
      setTask('send');
      stopTask.current = false;
      let after: number | null = continueAfter.current;
      let failedInRow = 0;
      const total = { sent: 0, failed: 0, missing: 0, unsupported: 0 };
      const summary = () =>
        [
          `${total.sent} images sent.`,
          total.failed ? `${total.failed} could not be sent now and stay on this server.` : '',
          total.missing ? `${total.missing} have no file on this server.` : '',
          total.unsupported
            ? `${total.unsupported} cannot be stored in R2 because of their file name or type.`
            : '',
        ]
          .filter(Boolean)
          .join(' ');
      while (after !== null && !stopTask.current) {
        const batch = (await post({ action: 'send', after, failedInRow })).batch as SendBatch;
        total.sent += batch.sent;
        total.failed += batch.failed;
        total.missing += batch.missing;
        total.unsupported += batch.unsupported;
        failedInRow = batch.failedInRow;
        after = batch.after;
        // The next press goes on after images that could not be sent, then starts over.
        continueAfter.current = after ?? 0;
        if (after !== null) {
          setImages(
            (current) =>
              current && {
                ...current,
                sent: current.sent + batch.sent,
                waiting: current.waiting - batch.sent,
              }
          );
        }
        if (batch.problem) throw new Error(`${summary()} ${batch.problem}`);
        setMessage(`${total.sent} images sent so far...`);
      }
      return summary();
    });

  const checkImages = (repair: boolean) =>
    run(async () => {
      setTask('check');
      stopTask.current = false;
      const total = { present: 0, missing: 0, repaired: 0, unknown: 0 };
      let after: string | null = '';
      while (after !== null && !stopTask.current) {
        const batch = (await post({ action: 'check', after, repair })).batch as CheckBatch;
        total.present += batch.present;
        total.missing += batch.missing;
        total.repaired += batch.repaired;
        total.unknown += batch.unknown;
        after = batch.after;
        setMessage(`${total.present} files found so far...`);
      }
      setCanRepair(!repair && total.missing > 0);
      return [
        `${total.present + total.repaired} files are in R2.`,
        total.repaired ? `${total.repaired} were sent again.` : '',
        total.missing
          ? `${total.missing} are missing${repair ? ' and have no copy on this server' : ''}.`
          : '',
        total.unknown ? `${total.unknown} could not be checked. Try again later.` : '',
      ]
        .filter(Boolean)
        .join(' ');
    });

  const fieldClass =
    'w-full p-2.5 bg-white dark:bg-admin-canvas border border-slate-200 dark:border-admin-border rounded-lg text-sm dark:text-white';
  const secondaryButton =
    'rounded-lg border border-slate-200 px-4 py-2 text-sm font-medium text-slate-700 dark:border-admin-border dark:text-slate-200 disabled:opacity-50';
  const labelClass = 'block space-y-1 text-sm font-medium text-slate-700 dark:text-slate-300';
  const checkboxClass = 'flex items-start gap-2 text-sm text-slate-700 dark:text-slate-300';
  const helpClass = 'text-xs text-slate-500 dark:text-slate-400';

  return (
    <section
      className="space-y-4 rounded-xl border border-slate-200 p-4 dark:border-admin-border"
      aria-label="Cloudflare R2 storage"
    >
      <div>
        <h3 className="flex flex-wrap items-center gap-2 font-semibold text-slate-900 dark:text-white">
          Cloudflare R2 storage
          <span className="rounded-full bg-amber-100 px-2 py-0.5 text-xs font-semibold text-amber-800 dark:bg-amber-500/20 dark:text-amber-300">
            Experimental
          </span>
        </h3>
        <p className={`mt-1 ${helpClass}`}>
          Optional. New images can be shown from your own Cloudflare R2 bucket. While R2 is off,
          nothing is sent to Cloudflare.
        </p>
        <p className={`mt-1 ${helpClass}`}>
          Not yet confirmed with a live Cloudflare account. Try it with a test bucket first and keep
          the copies on this server.
        </p>
      </div>
      {!configuration && busy && <p role="status">Loading storage settings...</p>}
      {configuration && !configuration.connected && (
        <div className="space-y-3">
          <p role="status" className="text-sm text-slate-700 dark:text-slate-300">
            These storage settings came from another address or from a restored backup. Images in R2
            still show, but nothing is sent or deleted until you confirm what this site is.
          </p>
          <div className="flex flex-wrap gap-2">
            <button
              type="button"
              disabled={busy}
              className={secondaryButton}
              onClick={() => void connect('moved')}
            >
              This is the same site
            </button>
            <button
              type="button"
              disabled={busy}
              className={secondaryButton}
              onClick={() => void connect('copy')}
            >
              This is a copy
            </button>
          </div>
          <p className={helpClass}>
            Choose “This is a copy” for a test or staging site. It will never delete images of the
            original site.
          </p>
        </div>
      )}
      {configuration?.connected && (
        <>
          <p role="status" className="text-sm font-medium text-slate-700 dark:text-slate-300">
            {configuration.enabled
              ? 'R2 is on for new images.'
              : 'R2 is off. New images stay on this server.'}
          </p>
          <fieldset disabled={busy} className="space-y-3">
            {FIELDS.map((field) => (
              <label key={field.name} className={labelClass}>
                <span>{field.label}</span>
                <input
                  id={`r2-${field.name}`}
                  name={`r2-${field.name}`}
                  className={fieldClass}
                  value={configuration[field.name]}
                  type={field.type}
                  onChange={(event) =>
                    setConfiguration({ ...configuration, [field.name]: event.target.value })
                  }
                  autoComplete="off"
                />
              </label>
            ))}
            <p className={helpClass}>
              Use a custom domain connected to the bucket, such as https://media.example.com. The
              domain must be in the same Cloudflare account.
            </p>
            {/\.r2\.dev\/?$/i.test(configuration.deliveryOrigin.trim()) && (
              <p role="note" className="text-xs text-amber-700 dark:text-amber-400">
                Cloudflare limits r2.dev addresses and does not cache them. Use this address for
                testing only.
              </p>
            )}
            <label className={labelClass}>
              <span>Access Key ID</span>
              <input
                id="r2-access-key"
                name="r2-access-key"
                className={fieldClass}
                type="password"
                autoComplete="new-password"
                value={accessKey}
                placeholder={
                  configuration.accessKeyConfigured ? 'Saved. Leave blank to keep it.' : ''
                }
                onChange={(event) => setAccessKey(event.target.value)}
              />
            </label>
            <label className={labelClass}>
              <span>Secret Access Key</span>
              <input
                id="r2-secret-key"
                name="r2-secret-key"
                className={fieldClass}
                type="password"
                autoComplete="new-password"
                value={secretKey}
                placeholder={configuration.secretConfigured ? 'Saved. Leave blank to keep it.' : ''}
                onChange={(event) => setSecretKey(event.target.value)}
              />
            </label>
            {!configuration.keysReadable && (
              <p role="note" className="text-xs text-amber-700 dark:text-amber-400">
                The saved keys cannot be read on this server. Enter both keys again.
              </p>
            )}
            <label className={checkboxClass}>
              <input
                id="r2-eu-jurisdiction"
                name="r2-eu-jurisdiction"
                type="checkbox"
                className="mt-0.5"
                checked={configuration.euJurisdiction}
                onChange={(event) =>
                  setConfiguration({ ...configuration, euJurisdiction: event.target.checked })
                }
              />
              <span>This bucket was created with EU jurisdiction</span>
            </label>
            <label className={checkboxClass}>
              <input
                id="r2-remove-local"
                name="r2-remove-local"
                type="checkbox"
                className="mt-0.5"
                checked={configuration.removeLocal}
                onChange={(event) =>
                  setConfiguration({ ...configuration, removeLocal: event.target.checked })
                }
              />
              <span>
                Remove new images from this server after R2 has them
                <span className={`block ${helpClass}`}>
                  Saves disk space, but R2 then holds the only copy. Leave this off to keep a copy
                  here.
                </span>
              </span>
            </label>
          </fieldset>
          <div className="flex flex-wrap gap-2">
            <button
              type="button"
              disabled={busy}
              onClick={() => void save(true)}
              className="rounded-lg bg-blue-600 px-4 py-2 text-sm font-semibold text-white disabled:opacity-50"
            >
              {busy && !task
                ? 'Checking...'
                : configuration.enabled
                  ? 'Test and save'
                  : 'Test and turn on R2'}
            </button>
            <button
              type="button"
              disabled={busy}
              onClick={() => void save(false)}
              className={secondaryButton}
            >
              {configuration.enabled ? 'Turn off R2' : 'Save without turning on'}
            </button>
            {!configuration.enabled && configuration.revision && !configuration.inUse && (
              <button
                type="button"
                disabled={busy}
                onClick={() => void forget()}
                className={secondaryButton}
              >
                Remove saved details
              </button>
            )}
          </div>
          {!configuration.enabled && configuration.inUse && (
            <p className={helpClass}>
              The saved details cannot be removed yet, because images in R2 still need them.
            </p>
          )}
          {images && (configuration.enabled || images.sent > 0) && (
            <div className="space-y-3 border-t border-slate-200 pt-4 dark:border-admin-border">
              <p className="text-sm text-slate-700 dark:text-slate-300">
                {images.sent} of {images.library} library images are in R2. {images.waiting} are not
                sent yet.
                {images.unsupported > 0 &&
                  ` ${images.unsupported} stay on this server because R2 storage does not support their file name or type.`}
              </p>
              <p className={helpClass}>
                Sending older images keeps the copy on this server, and existing posts keep their
                current image addresses. Images you insert from the library afterwards use R2.
              </p>
              <div className="flex flex-wrap gap-2">
                {configuration.enabled && images.waiting > 0 && (
                  <button
                    type="button"
                    disabled={busy}
                    className={secondaryButton}
                    onClick={() => void sendImages()}
                  >
                    {task === 'send' ? 'Sending...' : `Send ${images.waiting} images`}
                  </button>
                )}
                {images.sent > 0 && (
                  <button
                    type="button"
                    disabled={busy}
                    className={secondaryButton}
                    onClick={() => void checkImages(false)}
                  >
                    {task === 'check' ? 'Checking...' : 'Check images in R2'}
                  </button>
                )}
                {canRepair && (
                  <button
                    type="button"
                    disabled={busy}
                    className={secondaryButton}
                    onClick={() => void checkImages(true)}
                  >
                    Send missing images again
                  </button>
                )}
                {task && (
                  <button
                    type="button"
                    className={secondaryButton}
                    onClick={() => {
                      stopTask.current = true;
                    }}
                  >
                    Stop
                  </button>
                )}
              </div>
            </div>
          )}
        </>
      )}
      {error && (
        <div role="alert" className="text-sm text-red-600 dark:text-red-400">
          {error}
        </div>
      )}
      {!error && message && (
        <p role="status" className="text-sm text-slate-700 dark:text-slate-300">
          {message}
        </p>
      )}
      {error && !configuration && (
        <button
          type="button"
          className="text-sm font-semibold text-blue-600 dark:text-blue-400"
          onClick={() => setReload((value) => value + 1)}
        >
          Reload settings
        </button>
      )}
    </section>
  );
}
