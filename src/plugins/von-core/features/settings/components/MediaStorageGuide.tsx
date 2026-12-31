import { AlertCircle, Info } from 'lucide-react';

export type StorageChoice = 'server' | 'cdn' | 'r2';

const GUIDES: Record<StorageChoice, { title: string; items: [string, string][]; note: string }> = {
  server: {
    title: 'Server storage guide',
    items: [
      ['When to use', 'The simplest choice. It needs no other account or setup.'],
      [
        'Backups',
        'Back up the uploads folder as well. A database backup does not contain your images.',
      ],
    ],
    note: 'Set up and test a CDN or R2 bucket first, then switch. Switching changes new images only.',
  },
  cdn: {
    title: 'CDN URL guide',
    items: [
      [
        'When to use',
        'Fill this only after a CDN or custom media domain is already serving the VonCMS uploads folder.',
      ],
      [
        'Benefit',
        'Visitors load images from the CDN domain while uploads still stay managed by this site.',
      ],
      ['Accepted format', 'Use a CDN root URL or a CDN /uploads URL.'],
      [
        'Safety check',
        'When you save a new address, VonCMS opens one of your images through it. If the image does not load, nothing is saved.',
      ],
    ],
    note: 'Images added while the CDN is on keep its address, also after you switch. Keep the CDN active while posts still use them.',
  },
  r2: {
    title: 'Cloudflare R2 guide',
    items: [
      [
        'Before you start',
        'Create a bucket, connect your own domain to it, and create an API token for that bucket only.',
      ],
      [
        'Safety check',
        'R2 turns on only after VonCMS has stored, opened and removed a test image.',
      ],
      [
        'If R2 does not answer',
        'Uploads still work. The image stays on this server and you can send it later.',
      ],
      [
        'Server copies',
        'Keep them unless you need the disk space. Without them, R2 holds the only copy.',
      ],
    ],
    note: 'Images in R2 still load from there after you turn R2 off. Do not delete the bucket or close the account while posts use them.',
  },
};

export function MediaStorageGuide({ storage }: { storage: StorageChoice }) {
  const { title, items, note } = GUIDES[storage];
  return (
    <aside
      aria-label={title}
      className="space-y-4 self-start rounded-xl border border-slate-100 bg-slate-50 p-5 dark:border-white/10 dark:bg-admin-canvas/50"
    >
      <div className="flex items-center gap-2 text-xs font-bold text-slate-700 dark:text-slate-300">
        <Info size={14} className="text-blue-500" />
        <span>{title}</span>
      </div>
      <ul className="space-y-3 text-xs leading-5 text-slate-600 dark:text-gray-400">
        {items.map(([heading, text]) => (
          <li key={heading}>
            <strong className="mb-0.5 block text-slate-700 dark:text-slate-300">{heading}</strong>
            {text}
          </li>
        ))}
      </ul>
      <div className="flex gap-2 rounded-lg border border-amber-200 bg-amber-50 p-3 text-xs leading-5 text-amber-800 dark:border-amber-900/60 dark:bg-amber-950/20 dark:text-amber-200">
        <AlertCircle size={14} className="mt-0.5 shrink-0" />
        <span>{note}</span>
      </div>
    </aside>
  );
}
