# Database Manager

The Database Manager is an admin-only operations screen for the database that the current VonCMS install is already using.

It is not a database switcher, database creator, or phpMyAdmin replacement for arbitrary server-level dumps.

## The mental model

- The active database comes from `von_config.php` in the website root (`public/von_config.php` in the source repository).
- Backup exports SQL from that active database.
- Import runs the uploaded SQL against that active database.
- Database Repair checks and repairs VonCMS schema gaps in that active database.

The import tool does not choose a target database from the uploaded file name, the old server name, or the old database name. If the current install is connected to `voncms_test`, the uploaded SQL runs against `voncms_test`.

## Backup

Use Backup when you want a SQL copy of the current VonCMS database tables.

The backup file includes table structure and table rows for the current database. It is designed for VonCMS round-trip restore through the same Database Manager.

Backup filenames use a sanitized label from the configured site name when available, for example `backup_my-news-site_2026-04-23_142000.sql`. If the site name is unavailable, VonCMS falls back to the current host or `voncms`.

The SQL backup does not include physical files such as uploaded images. If you are cloning or moving a full site, copy the uploads folder separately.

## Import

Use Import when you want to restore a VonCMS SQL backup into the current install's configured database.

Expected flow:

1. Confirm which database this install uses in `von_config.php`.
2. Take a fresh backup of the current database if it has data you might need.
3. Open `Admin > Database Manager`.
4. Choose the `.sql` file exported by VonCMS Backup.
5. Run Import.
6. Check the admin dashboard and public site after import.

Import is destructive when the SQL backup contains `DROP TABLE IF EXISTS`. A normal VonCMS backup uses that pattern so the restore can recreate tables cleanly. This means importing into the wrong database can overwrite that site's current data.

If the uploaded SQL contains the table-level `DROP TABLE IF EXISTS` or `CREATE TABLE` statements used by a VonCMS backup, VonCMS asks for explicit confirmation before running it. After confirmation, the backend creates a server-side pre-import safety backup in the protected `data/backups/` folder before it starts the destructive restore.

That safety backup is a fallback for admin mistakes, not a replacement for checking the target database first. VonCMS keeps at most five recent safety backups and removes files older than 30 days. Release packaging excludes the runtime backup directory.

The importer accepts only the unqualified table statements emitted by VonCMS Backup: `DROP TABLE IF EXISTS`, `CREATE TABLE`, `INSERT INTO`, and `SET FOREIGN_KEY_CHECKS` with a value of `0` or `1`. Database-qualified tables and broad server operations such as `DROP DATABASE`, `CREATE USER`, triggers, routines, events, or `SET GLOBAL` are rejected.

## Import error guide

Import errors are shown from the backend. Use the message to decide whether the file is wrong, the target database is wrong, or the import only partially ran.

| Error shown in admin                                     | What it usually means                                                                                                                                                                      | What to do                                                                                                                                                                                                              |
| -------------------------------------------------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------ | ----------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `This SQL contains DROP/CREATE statements...`            | The upload looks like a destructive restore. VonCMS has paused before running it.                                                                                                          | Continue only if the current install points to the database you intend to overwrite. VonCMS will create a server-side pre-import safety backup before continuing.                                                       |
| `Only unqualified DROP TABLE IF EXISTS, CREATE TABLE...` | The SQL contains a statement or qualified table outside the exact VonCMS table-restore format.                                                                                             | Use a SQL file exported by VonCMS Backup. Use phpMyAdmin/MySQL CLI for full server-level dumps, database-qualified tables, custom DDL, or account/server operations.                                                    |
| `There is no active transaction`                         | On older builds, MySQL/MariaDB auto-committed a `DROP` or `CREATE` statement, then a later statement failed and masked the original SQL error. The database may now be partially restored. | Update to the current build if possible. Do not keep retrying on a live database. Check that the SQL file is a VonCMS backup, restore into a fresh/empty database if possible, then run `Database Repair` after import. |
| `Database not configured`                                | This VonCMS install is not connected to a database yet, or `von_config.php` is missing/unreadable.                                                                                         | Finish installation or confirm `von_config.php` points to the intended database.                                                                                                                                        |
| `No SQL file uploaded`                                   | The browser did not send a file, or the upload failed before VonCMS received it.                                                                                                           | Choose the `.sql` file again and retry. Check PHP upload limits if the file is large.                                                                                                                                   |
| `Only .sql files allowed`                                | The selected file extension is not `.sql`.                                                                                                                                                 | Export or rename the backup as a `.sql` file. Do not upload ZIP files directly here.                                                                                                                                    |
| `File too large (max 50MB)`                              | The SQL file is larger than the Database Manager import limit.                                                                                                                             | Import through phpMyAdmin/MySQL CLI, or split the SQL file carefully.                                                                                                                                                   |
| `Empty SQL file`                                         | The uploaded file has no SQL content, or the file read failed.                                                                                                                             | Re-export the backup and confirm the file is not 0 bytes.                                                                                                                                                               |
| `Network error`                                          | The admin UI could not complete the request or parse a response from the server.                                                                                                           | Check the browser network tab and server/PHP error log. Large imports may hit hosting timeouts.                                                                                                                         |

If an import fails after some tables were dropped or created, treat the target database as uncertain until you restore a known-good backup or repeat the import into a clean database.

## Restoring into a different database

To restore a backup into another database, connect VonCMS to that database first.

Example local workflow with Laragon:

1. Create a new database in Laragon/phpMyAdmin, for example `voncms_test`.
2. Install VonCMS fresh using `voncms_test`, or update `von_config.php` so this install points to `voncms_test`.
3. Sign in to the admin panel for that install.
4. Open `Admin > Database Manager`.
5. Import the VonCMS `.sql` backup.

The old database name does not need to match the new database name. The restore target is the database configured for the current install.

## Moving a site to another server or address

Keep these together as one backup:

- the `.sql` file from Backup
- the `uploads/` folder
- `data/credential_master.key.php`, if a shared or personal Gemini API key is saved
- `data/generated_media_variants.php`, if it exists. It lists the resized copies of your images, so they are removed together with the original.

Do not copy `von_config.php` or the rest of `data/` to a new server. The installer writes a new configuration for the new database, and the old file would point the new site at the old database.

1. Install VonCMS on the new server with an empty database. The Admin account made here is temporary.
2. Copy the old `uploads/` files into the new `uploads/` folder, and the two `data/` files into the new `data/` folder. On Linux, set `credential_master.key.php` to permission `600`, owned by the user PHP runs as. A key file with `644` is refused.
3. Import the `.sql` file in Database Manager.
4. Sign in with the Primary Admin account from the old site. The import replaces all users, so the temporary account no longer exists.
5. If the address changed, update **Domain URL** in Settings > General and save. Do this before Database Repair, or the new address will redirect to the old one.
6. Run Database Repair once to rebuild the Related Posts archive.
7. If you use IndexNow, choose **Setup IndexNow Key** in the SEO settings to create its verification file again.

If the new address already redirects to the old one, delete `data/site_settings.json` on the new site, open the site in a private window, and continue from step 5.

Links saved as full addresses are not changed by the import. Check menu links, and links inside articles imported from WordPress.

**When the folder changes.** Images are saved with the site folder in their address, for example `/blog/uploads/2026/05/photo.webp`. Moving to another domain keeps them working only if the site stays in the same folder. When `example.com/blog` moves to the root of a domain, also put a copy of the `uploads` folder, including its `.htaccess`, at `blog/uploads` on the new site. On Nginx or OpenLiteSpeed, apply the uploads rules to that folder too. Redirects whose target starts with the old folder must be edited by hand.

**When the key file is lost.** The saved Gemini key cannot be read, and entering a new key is refused while the old one is stored. In Settings > API, clear the key field and save, then enter the new key and save again. Staff who saved a personal key must first remove it under **Personal AI Key** in their own account.

## What not to import

Avoid importing random full phpMyAdmin or hosting-panel dumps through this tool if they contain server-level commands such as:

- `CREATE DATABASE`
- `USE database_name`
- `ALTER`
- `UPDATE`
- `DELETE`
- `TRUNCATE`

The importer is intentionally limited to the statement types needed for VonCMS backup restore. Use phpMyAdmin or the MySQL command line for server-level database moves that require database creation, database switching, or custom SQL.

## Query and Repair

Query is for read-only inspection of the active database. It is not meant for destructive SQL changes.

The SQL editor exposes only read operations supported by the backend: `SELECT`, `SHOW`, `DESCRIBE`, and `EXPLAIN`. Table creation/deletion and a client-side unsafe-mode switch are intentionally not offered.

Database Repair is for VonCMS schema alignment, such as adding missing columns or tables expected by the current release. It does not repair low-level MySQL corruption.
