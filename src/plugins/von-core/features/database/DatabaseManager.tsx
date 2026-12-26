import React, { useState } from 'react';
import toast from 'react-hot-toast';
import { Database, Play, Shield, Download, Upload, RefreshCw, Server, Search } from 'lucide-react';
import { SqlResult } from '../../../../types';
import { API, DATABASE_STATUS_INVALIDATED_EVENT } from '../../../../config/site.config';
import { vonFetch } from '../../../../utils/api';

const quoteSqlIdentifier = (identifier: string) => `\`${identifier.replace(/`/g, '``')}\``;

const DatabaseManager: React.FC = () => {
  // --- STATE MANAGEMENT ---
  const [databases, setDatabases] = useState<string[]>([]);
  const [selectedDb, setSelectedDb] = useState('Checking...'); // Dynamic Load
  const [isConnected, setIsConnected] = useState(false);

  // Query State
  const [query, setQuery] = useState('SELECT * FROM users LIMIT 10;');
  const [result, setResult] = useState<SqlResult | null>(null);
  const [loading, setLoading] = useState(false);
  const [isImporting, setIsImporting] = useState(false);

  // Load Tables on Mount
  React.useEffect(() => {
    const fetchTables = async () => {
      try {
        setIsConnected(false);

        // Get Current DB Name
        const dbRes = await vonFetch(API.dbQuery, {
          method: 'POST',
          headers: { 'Content-Type': 'application/json' },
          body: JSON.stringify({ query: 'SELECT DATABASE() as name' }),
        });
        const dbData: Omit<SqlResult, 'data'> & { data?: string[][] } = await dbRes.json();
        if (!dbData.success || !dbData.data || dbData.data.length === 0) {
          throw new Error(dbData.message || 'Could not read the active database name.');
        }
        setSelectedDb(dbData.data[0][0]);

        // Get Tables
        const response = await vonFetch(API.dbQuery, {
          method: 'POST',
          headers: { 'Content-Type': 'application/json' },
          body: JSON.stringify({ query: 'SHOW TABLES' }),
        });
        const data: Omit<SqlResult, 'data'> & { data?: string[][] } = await response.json();
        if (!data.success || !data.data) {
          throw new Error(data.message || 'Could not read database tables.');
        }

        // Flatten the array of arrays [[table1], [table2]] -> [table1, table2]
        setDatabases(data.data.map((row) => row[0]));
        setIsConnected(true);
      } catch (e) {
        console.error('Failed to load tables', e);
        setSelectedDb('Connection Error');
        setIsConnected(false);
      }
    };
    fetchTables();
  }, []);

  // --- ACTIONS ---

  const handleRunQuery = async () => {
    setLoading(true);
    setResult(null);

    try {
      const response = await vonFetch(API.dbQuery, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ query }),
      });

      const data = await response.json();

      if (data.success) {
        setResult({
          success: true,
          message: data.message,
          headers: data.headers,
          data: data.data,
        });
      } else {
        setResult({
          success: false,
          message: data.message,
          headers: [],
          data: [],
        });
      }
    } catch {
      setResult({
        success: false,
        message: 'Network Error: Failed to connect to database API.',
        headers: [],
        data: [],
      });
    } finally {
      setLoading(false);
    }
  };

  const handleImportClick = () => {
    const input = document.createElement('input');
    input.type = 'file';
    input.accept = '.sql';

    const uploadImportFile = async (file: File, confirmDestructive = false): Promise<void> => {
      const formData = new FormData();
      formData.append('sqlfile', file);
      if (confirmDestructive) {
        formData.append('confirm_destructive_import', 'yes');
      }

      const response = await vonFetch(API.importDb, {
        method: 'POST',
        body: formData,
      });
      const data = await response.json();

      if (data.success) {
        const backupNote = data.safetyBackup?.filename
          ? ` Safety backup: ${data.safetyBackup.filename}`
          : '';
        toast.success(`Import successful! ${data.message}${backupNote}`);
        if (data.repairRequired) {
          window.alert(
            'Import completed. Run Database Repair to refresh publication capabilities before checking public dates. Do not repeat the import.'
          );
        }
        if (data.archiveRepairRequired) {
          toast(
            'Run Database Repair to rebuild the Related Posts archive. Related Posts can still use recent articles.'
          );
        }
        // Refresh tables list
        window.location.reload();
        return;
      }

      if (data.requiresConfirmation) {
        const tables =
          Array.isArray(data.destructiveTables) && data.destructiveTables.length > 0
            ? `\n\nAffected tables: ${data.destructiveTables.slice(0, 12).join(', ')}${
                data.destructiveTables.length > 12 ? ', ...' : ''
              }`
            : '';
        const confirmed = window.confirm(
          `${data.message}\n\nVonCMS will create a server-side pre-import safety backup before continuing.${tables}\n\nContinue import?`
        );
        if (confirmed) {
          await uploadImportFile(file, true);
        } else {
          toast.error('Import cancelled.');
        }
        return;
      }

      const importError = data.error || data.message || 'Unknown import error';
      toast.error(`Import failed: ${importError}`);
    };

    input.onchange = async () => {
      const file = input.files?.[0];
      if (file) {
        setIsImporting(true);
        try {
          await uploadImportFile(file);
        } catch {
          toast.error('Import failed: Network error');
        } finally {
          setIsImporting(false);
        }
      }
    };
    input.click();
  };

  const handleBackupClick = async () => {
    // Generate CSRF token for secure POST
    const { getCsrfToken } = await import('../../../../utils/security');
    const token = await getCsrfToken();

    // 1.6 Backup DB CSRF leakage (Fix)
    // Use dynamic form for POST-based file download.
    // This prevents the token from appearing in the URL query string.
    const form = document.createElement('form');
    form.method = 'POST';
    form.action = API.backupDb;
    form.target = '_blank';

    const tokenInput = document.createElement('input');
    tokenInput.type = 'hidden';
    tokenInput.name = 'csrf_token';
    tokenInput.value = token;

    form.appendChild(tokenInput);
    document.body.appendChild(form);
    form.submit();
    document.body.removeChild(form);
  };

  const [isRepairing, setIsRepairing] = useState(false);

  const handleRepairClick = async () => {
    if (
      !confirm(
        'This will repair common VonCMS schema issues such as missing tables, columns, and indexes. It does not repair low-level MySQL table corruption. Continue?'
      )
    )
      return;
    setIsRepairing(true);
    try {
      const response = await vonFetch(API.repairDb, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
      });
      const data = await response.json();
      const warnings = Array.isArray(data.warnings)
        ? data.warnings.filter((warning: unknown): warning is string => typeof warning === 'string')
        : [];
      if (data.success === true) {
        if (warnings.length > 0) {
          toast(`${data.message} ${warnings.join(' ')}`, {
            icon: '⚠️',
            duration: 10000,
          });
        } else {
          toast.success(data.message);
        }
        if (data.repaired && warnings.length === 0) {
          window.location.reload();
        }
      } else {
        toast.error('Repair failed: ' + (data.error || data.message || 'Unknown error'));
      }
    } catch {
      toast.error('Repair failed: Network Error');
    } finally {
      window.dispatchEvent(new Event(DATABASE_STATUS_INVALIDATED_EVENT));
      setIsRepairing(false);
    }
  };

  return (
    <div className="flex h-full min-w-0 flex-col space-y-6">
      {/* Header Area */}
      <div className="flex flex-col gap-4 rounded-xl border border-slate-200 bg-white p-4 shadow-xs dark:border-admin-border dark:bg-admin-panel lg:flex-row lg:items-center lg:justify-between">
        <div className="flex min-w-0 items-center gap-3">
          <div
            className={`p-2 rounded-lg ${isConnected ? 'bg-green-100 text-green-600' : 'bg-red-100 text-red-600'}`}
          >
            <Server size={20} />
          </div>
          <div className="min-w-0">
            <h2 className="text-lg font-bold text-slate-800 dark:text-white">Database Manager</h2>
            <div className="flex flex-wrap items-center gap-2 text-xs">
              <span
                className={`w-2 h-2 rounded-full ${isConnected ? 'bg-green-500' : 'bg-red-500'}`}
              ></span>
              <span className="text-slate-500 dark:text-gray-400">
                {isConnected ? 'Connected' : 'Disconnected'}
              </span>
              <span className="text-slate-300">|</span>
              <span className="text-blue-500 font-bold uppercase tracking-wider">
                System Managed
              </span>
            </div>
          </div>
        </div>
        <div className="grid grid-cols-1 gap-2 sm:grid-cols-3">
          <button
            onClick={handleImportClick}
            className="flex min-h-11 items-center justify-center gap-2 rounded-lg bg-slate-100 px-4 py-2 text-sm font-medium text-slate-700 transition-colors hover:bg-slate-200 dark:bg-admin-hover dark:text-slate-300"
          >
            {isImporting ? <RefreshCw size={16} className="animate-spin" /> : <Upload size={16} />}{' '}
            Import SQL
          </button>
          <button
            onClick={handleRepairClick}
            className="flex min-h-11 items-center justify-center gap-2 rounded-lg bg-yellow-50 px-4 py-2 text-sm font-medium text-yellow-800 transition-colors hover:bg-amber-200 hover:text-amber-950 focus-visible:bg-amber-200 focus-visible:text-amber-950 dark:bg-yellow-900/30 dark:text-yellow-400 dark:hover:bg-amber-900/40 dark:hover:text-amber-200 dark:focus-visible:bg-amber-900/40 dark:focus-visible:text-amber-200"
          >
            {isRepairing ? <RefreshCw size={16} className="animate-spin" /> : <Shield size={16} />}{' '}
            Database Repair
          </button>
          <button
            onClick={handleBackupClick}
            className="flex min-h-11 items-center justify-center gap-2 rounded-lg bg-blue-50 px-4 py-2 text-sm font-medium text-blue-600 transition-colors hover:bg-blue-100 hover:text-blue-800 focus-visible:bg-blue-100 focus-visible:text-blue-800 dark:bg-admin-hover-strong/30 dark:text-blue-400 dark:hover:bg-admin-hover-strong dark:hover:text-slate-100 dark:focus-visible:bg-admin-hover-strong dark:focus-visible:text-slate-100"
          >
            <Download size={16} /> Backup
          </button>
        </div>
      </div>

      <p className="text-xs text-slate-500 dark:text-gray-400">
        Import only your own trusted VonCMS backup. SQL restores can replace users, permissions, and
        content.
      </p>

      <div className="flex h-full min-h-125 grow flex-col gap-6 xl:flex-row">
        {/* LEFT SIDEBAR: DB List */}
        <div className="flex min-h-0 flex-col gap-6 xl:w-1/3">
          {/* Database List Box */}
          <div className="flex min-h-0 grow flex-col overflow-hidden rounded-xl border border-slate-200 bg-white shadow-xs dark:border-admin-border dark:bg-admin-panel">
            <div className="p-4 border-b border-slate-100 dark:border-admin-border flex justify-between items-center bg-slate-50 dark:bg-admin-canvas/50">
              <h3 className="text-sm font-bold text-slate-800 dark:text-white">Tables</h3>
              <span className="text-[10px] font-bold uppercase tracking-wider text-emerald-600 dark:text-emerald-400">
                Read-only
              </span>
            </div>
            <div className="max-h-72 grow space-y-1 overflow-y-auto p-2 sm:max-h-96 xl:max-h-none">
              {databases.map((db) => (
                <div
                  key={db}
                  onClick={() => {
                    setSelectedDb(db);
                    setQuery(`SELECT * FROM ${quoteSqlIdentifier(db)} LIMIT 50;`);
                  }}
                  className={`group flex items-center justify-between p-2.5 rounded-lg cursor-pointer transition-all ${selectedDb === db ? 'bg-blue-50 dark:bg-admin-hover-strong/20 text-blue-700 dark:text-blue-300 border border-blue-100 dark:border-gray-400' : 'hover:bg-slate-50 dark:hover:bg-admin-hover/50 text-slate-600 dark:text-gray-400'}`}
                >
                  <div className="flex items-center gap-3">
                    <Database size={16} className={selectedDb === db ? 'fill-current' : ''} />
                    <span className="text-sm font-medium">{db}</span>
                  </div>
                  {selectedDb === db && (
                    <span className="text-[10px] font-bold bg-blue-200 dark:bg-admin-hover px-1.5 rounded-sm text-blue-800 dark:text-blue-100">
                      SELECTED
                    </span>
                  )}
                </div>
              ))}
            </div>
          </div>
        </div>

        {/* RIGHT MAIN: SQL Editor & Results */}
        <div className="flex min-h-0 min-w-0 flex-col gap-6 xl:w-2/3">
          {/* SQL Editor Card */}
          <div className="flex min-h-95 flex-[0.4] flex-col overflow-hidden rounded-2xl border border-white/10 bg-admin-inset shadow-xl ring-1 ring-white/5 sm:min-h-80 xl:min-h-50">
            {/* Editor Toolbar */}
            <div className="flex shrink-0 flex-col gap-3 border-b border-white/10 bg-admin-inset/80 px-4 py-3 backdrop-blur-md sm:flex-row sm:items-center sm:justify-between">
              <div className="flex min-w-0 items-center gap-3">
                <div className="w-2 h-2 rounded-full bg-yellow-500 animate-pulse"></div>
                <span className="min-w-0 wrap-break-word text-[10px] font-black tracking-widest text-slate-400 uppercase dark:text-gray-400">
                  SQL Editor <span className="text-slate-600 mx-1">/</span>{' '}
                  <span className="text-yellow-400">{selectedDb}</span>
                </span>
              </div>
              <span className="flex min-h-11 items-center gap-2 self-start rounded-full border border-emerald-400/20 bg-emerald-400/10 px-3 py-1.5 text-[9px] font-black tracking-widest text-emerald-400 uppercase sm:min-h-0 sm:self-auto">
                <Shield size={12} /> Read-only inspection
              </span>
            </div>

            <div className="group relative min-h-0 flex-1">
              <textarea
                id="databasemanager-388"
                name="databasemanager388"
                aria-label="Text Content"
                value={query}
                onChange={(e) => setQuery(e.target.value)}
                className="absolute inset-0 h-full w-full resize-none bg-admin-inset/50 p-4 font-mono text-sm text-emerald-400 selection:bg-emerald-500/20 placeholder-slate-700 focus:outline-hidden sm:p-6"
                spellCheck={false}
                placeholder="-- Write your SQL query here..."
              />
            </div>

            <div className="flex shrink-0 flex-col gap-4 border-t border-white/10 bg-admin-inset/50 px-4 py-4 sm:flex-row sm:items-center sm:justify-between sm:px-6">
              <div className="flex items-center gap-4">
                <p className="text-[10px] font-bold text-slate-300 uppercase tracking-widest dark:text-gray-400">
                  Ready to execute
                </p>
                <div className="h-1 w-12 bg-admin-panel rounded-full overflow-hidden">
                  <div
                    className={`h-full bg-emerald-500 transition-all duration-1000 ${loading ? 'w-full' : 'w-0'}`}
                  ></div>
                </div>
              </div>
              <button
                onClick={handleRunQuery}
                disabled={loading}
                className="group flex min-h-11 w-full transform items-center justify-center gap-3 rounded-xl bg-emerald-700 px-8 py-2.5 text-xs font-black tracking-widest text-white uppercase shadow-lg shadow-emerald-900/40 transition-all hover:bg-emerald-800 focus-visible:bg-emerald-800 active:scale-95 disabled:scale-100 disabled:opacity-50 sm:w-auto"
              >
                {loading ? (
                  <RefreshCw size={16} className="animate-spin" />
                ) : (
                  <>
                    <Play
                      size={16}
                      className="transition-transform group-hover:scale-125"
                      fill="currentColor"
                    />
                    Run Query
                  </>
                )}
              </button>
            </div>
          </div>

          {/* Results Area */}
          <div className="flex-[0.6] flex flex-col bg-white dark:bg-admin-canvas rounded-2xl shadow-xl border border-slate-200 dark:border-white/10 overflow-hidden min-h-0 ring-1 ring-black/5 dark:ring-white/5">
            <div className="flex flex-col gap-3 border-b border-slate-100 bg-slate-50/50 px-4 py-4 dark:border-white/10 dark:bg-admin-inset/50 sm:flex-row sm:items-center sm:justify-between sm:px-6">
              <div className="flex items-center gap-3">
                <Search size={16} className="text-slate-400 dark:text-gray-400" />
                <h3 className="text-[10px] font-black uppercase tracking-[0.2em] text-slate-500 dark:text-gray-400">
                  Execution Results
                </h3>
              </div>
              {result && (
                <div className="flex flex-wrap items-center gap-3">
                  <div className="px-3 py-1 bg-blue-100 dark:bg-admin-hover-strong/30 text-blue-700 dark:text-blue-300 rounded-full text-[10px] font-black uppercase tracking-widest">
                    {result.data?.length || 0} ROWS
                  </div>
                  <span className="text-[10px] font-bold text-slate-400 dark:text-gray-400 italic">
                    {result.message}
                  </span>
                </div>
              )}
            </div>

            <div className="flex-1 overflow-auto bg-slate-50/20 dark:bg-admin-canvas/20 custom-scrollbar">
              {result ? (
                <div className="min-w-full inline-block align-middle">
                  <table className="min-w-full divide-y divide-slate-200 text-left dark:divide-admin-border">
                    <thead className="bg-white dark:bg-admin-inset sticky top-0 z-10 shadow-xs">
                      <tr>
                        {result.headers?.map((h) => (
                          <th
                            key={h}
                            className="px-6 py-4 text-[10px] font-black text-slate-600 dark:text-gray-400 uppercase tracking-widest"
                          >
                            <div className="flex items-center gap-2">
                              {h}
                              <div className="w-1 h-3 bg-slate-200 dark:bg-admin-panel rounded-full"></div>
                            </div>
                          </th>
                        ))}
                      </tr>
                    </thead>
                    <tbody className="bg-transparent divide-y divide-slate-100 dark:divide-admin-border/50">
                      {result.data?.map((row, i) => (
                        <tr
                          key={i}
                          className="hover:bg-(--admin-table-row-hover) dark:hover:bg-admin-hover-strong/10 transition-colors group"
                        >
                          {row.map((c, j) => (
                            <td
                              key={j}
                              className="px-6 py-4 text-sm text-slate-600 dark:text-gray-400 font-mono whitespace-nowrap group-hover:text-blue-600 dark:group-hover:text-white"
                            >
                              {c === null ? (
                                <span className="text-slate-600 italic text-[10px] dark:text-slate-300">
                                  NULL
                                </span>
                              ) : (
                                c
                              )}
                            </td>
                          ))}
                        </tr>
                      ))}
                    </tbody>
                  </table>
                  {result.data?.length === 0 && (
                    <div className="flex flex-col items-center justify-center gap-4 p-10 text-slate-400 sm:p-20 dark:text-gray-400">
                      <Database size={48} className="opacity-10" />
                      <p className="text-xs font-bold uppercase tracking-widest opacity-40">
                        Command executed (Empty Result)
                      </p>
                    </div>
                  )}
                </div>
              ) : (
                <div className="flex h-full flex-col items-center justify-center gap-6 p-10 text-slate-400 sm:p-20 dark:text-gray-400">
                  <div className="relative">
                    <div className="absolute inset-0 bg-blue-500/20 blur-3xl rounded-full dark:bg-admin-hover-strong/20"></div>
                    <Search size={64} className="opacity-10 relative z-10" />
                  </div>
                  <div className="text-center space-y-2 relative z-10">
                    <p className="text-[10px] font-black uppercase tracking-[0.3em] opacity-40">
                      Ready Terminal
                    </p>
                    <p className="text-sm italic opacity-30">Waiting for query execution...</p>
                  </div>
                </div>
              )}
            </div>
          </div>
        </div>
      </div>
    </div>
  );
};

export default DatabaseManager;
