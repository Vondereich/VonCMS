![VonCMS Banner](https://github.com/user-attachments/assets/9b7ab0cb-c588-40a6-a504-e2d6fff037dc)

# VonCMS

**Publish with a modern editor. Run your site on PHP hosting.**

VonCMS is an open-source, self-hosted CMS for publishers, independent newsrooms, blogs and content-driven websites. Write articles, manage media, choose a theme and look after your audience from one dashboard. The tools for everyday publishing come bundled with the CMS.

PHP and MySQL run the website. React powers the editing experience and interactive public themes. The Deploy ZIP is ready for PHP hosting, with no Node.js server required in production.

[Website](https://getvoncms.com/) | [Live Demo](https://skripglobal.com/) | [Downloads](https://github.com/Vondereich/VonCMS/releases) | [Features](docs/FEATURES.md) | [Sponsor](https://github.com/sponsors/Vondereich)

**Package: v1.29.2 - Banyan Root.** See the [changelog](CHANGELOG.md) for this package's changes and [GitHub Releases](https://github.com/Vondereich/VonCMS/releases) for published downloads.

## From First Draft To A Working Website

| What you want to do             | What VonCMS provides                                                                                            |
| ------------------------------- | --------------------------------------------------------------------------------------------------------------- |
| Write and publish               | A rich TipTap editor, Posts and Pages, drafts, Writer review submissions, scheduled publishing and Quick Edit.  |
| Manage a content team           | Fixed user roles, a reviewer queue, an Editorial Calendar, comment moderation and a Primary-Admin Activity Log. |
| Give your site its own look     | Six bundled themes, navigation menus, theme settings, widgets and local fonts.                                  |
| Help readers discover your work | PHP-generated SEO metadata, canonical URLs, social cards, JSON-LD, sitemaps, feeds and public search.           |
| Stay connected with readers     | Profiles, comments, contact forms and newsletter subscriptions.                                                 |
| Add publishing extras           | Built-in SEO, analytics, Related Posts, Promo Bar, Gift Widget and AI Summary plugins with activation controls. |

Use the features that fit your site. VonCMS keeps their settings in the dashboard and gives developers the source to adapt them. AI-assisted writing requires a configured provider; the bundled AI Summary plugin generates summaries locally without an API key. Enabling an optional plugin is separate from installing the CMS.

## Built For Practical Hosting

- **Use familiar hosting.** Deploy to a compatible PHP/MySQL host, including shared hosting with Apache or LiteSpeed and `.htaccess` support.
- **Keep the website under your control.** Run your own installation and database, with source available under GPL-3.0-only.
- **Start with a complete publishing workflow.** The editor, media manager, themes, comments and common site tools are included.
- **Build on shared code.** Themes use the internal Theme SDK for content rendering, SEO, comments, widgets and data hooks. Developers can work in their preferred editor or AI-assisted coding workflow.

PHP supplies public metadata and initial page data; React renders the interactive theme after startup. This keeps the PHP hosting model while supporting in-site navigation. It does not require a separate frontend service in production.

## What's New In v1.29.2

- **Automatic table of contents.** One switch in Settings > General adds a contents box to posts with at least 3 H2 or H3 headings, in all six themes. It is off by default and saved articles are not changed.

Also new since v1.29.1:

- **Cloudflare R2 (Experimental).** New images can be stored in your own R2 bucket. It is off by default.
- **Lighter public pages.** Browsers do less repeated work when a page shows many titles and dates.
- **Categories settings.** The category list uses the full height beside the action forms on desktop.

Also new in the Banyan Root line since v1.29.0:

- **Loading that matches the theme.** Lists and articles load as grey shapes drawn from the theme's own layout, and images hold their space.
- **Pages without JavaScript.** The simple HTML version that many bots read carries the full article content, images, listings and profiles.
- **Wide featured images.** All six themes show the featured image across the article header.
- **Simple Lite Cache.** Public pages reuse cached settings, and the article lists that themes load are cached for guests.
- **WordPress import.** Images can come from a copied `wp-content/uploads` folder. Shared addresses no longer stop an import, and trashed items stay out.
- **More languages.** Turkish, Greek, Cyrillic and other non-English titles get readable Latin addresses.
- **Editor.** Text pasted from Word and other sites keeps its spaces, sentences and lists.
- **AI writing.** Gemini 4 models, longer articles and AI Check for long text.
- **Google settings.** Analytics counts each page once, and Settings checks Search Console, Analytics and AdSense codes.
- **Ads.** Wide script banners shrink to fit phones, and ad clicks open in a normal tab.
- **Email.** Settings can send a test email to check SMTP, and contact form replies go to the visitor.

A site on the previous release can upgrade without Database Repair. Reload open browser tabs after replacing the application files. Older installations and sites that want to enable Related Posts archive matching should follow [Upgrade](docs/UPGRADE.md).

The Banyan Root line covers v1.29.x. Earlier changes, dates and compatibility notes are in [CHANGELOG.md](CHANGELOG.md); the complete feature guide is in [Features](docs/FEATURES.md).

## See The Dashboard

Grouped admin navigation and the Create menu:

![VonCMS grouped admin navigation and Create menu](https://i.ibb.co/7Nnk0sF7/new-dropdown.png)

Editorial Calendar:

![VonCMS Editorial Calendar](https://i.ibb.co/0VmVfFKN/calendar.png)

## Get Started

| Your goal                 | Start here                                                                                       |
| ------------------------- | ------------------------------------------------------------------------------------------------ |
| Install a website         | Use the published **Deploy ZIP** from [Releases](https://github.com/Vondereich/VonCMS/releases). |
| Upgrade an existing site  | Read [Upgrade](docs/UPGRADE.md), including the instructions for your installed version.          |
| Build or customize VonCMS | Fork the repository or use the **Source ZIP**.                                                   |
| Create a theme or plugin  | Start with [Extension Development](docs/EXTENSION_DEVELOPMENT.md).                               |

### Requirements

| Layer              | Requirement                                                                                                                 |
| ------------------ | --------------------------------------------------------------------------------------------------------------------------- |
| PHP                | 8.2 minimum; 8.3+ recommended. Use a security-patched build from your hosting or OS vendor.                                 |
| Database           | MySQL 5.7 or newer.                                                                                                         |
| Web server         | Apache or LiteSpeed with `.htaccess` support. Nginx-only hosting needs equivalent rules; see [VPS Deployment](docs/VPS.md). |
| Source development | Node.js 22.22 or newer and npm. Composer is used for the development-only PHPStan checks.                                   |

Enable the PHP DOM extension before installation or Post/Page HTML saves. Optional features have additional requirements, listed in [Installation](docs/INSTALL.md#requirements).

Production hosting does not need Node.js, npm, Composer, Vite or a separate frontend server. Updating VonCMS does not update the host's PHP runtime.

### Install From The Deploy ZIP

1. Download the published Deploy ZIP from [Releases](https://github.com/Vondereich/VonCMS/releases).
2. Extract it into your hosting web root and create a MySQL database and database user.
3. Open `https://yourdomain.com/install` and complete the installer. For a subfolder install, include that folder before `/install`.
4. Sign in at `/admin`, or the corresponding subfolder path.
5. Configure your site, choose a theme and publish your first article or Page.

See [Installation](docs/INSTALL.md) for PHP extensions, routing, HTTPS and hosting setup.

### Upgrade An Existing Site

Back up the files and database, then read [Upgrade](docs/UPGRADE.md) before replacing application files. It covers dashboard updates, manual uploads, rollback and version-specific Repair steps.

For a manual update:

1. Back up the installation.
2. Delete the old release-managed `assets/` and `docs/` folders, then upload the new application files from the complete Deploy package while preserving the paths in the next step.
3. Preserve `von_config.php`, `data/`, `uploads/`, `backups/` and the live `.htaccess` file.
4. Follow any Database Repair, `.htaccess` repair or configuration instruction for your installed starting version.
5. Reload browser tabs and check the homepage, a post, a Page and `/admin`.

Sites upgrading from an older version may need Database Repair, run by the Primary Admin. Fresh installations create every table and index automatically. See the [upgrade guide](docs/UPGRADE.md) for the steps for your version and backup precautions.

The dashboard updater is available on the supported updater baseline when the host permits outbound release downloads. Keep an independent recovery copy before updating.

## Develop From Source

Fork the repository, then work from its root folder:

```bash
git clone https://github.com/YOUR-USERNAME/VonCMS.git
cd VonCMS
npm ci
```

You can use Visual Studio Code, Cursor, Antigravity, PhpStorm, Codex, Claude or another editor or coding agent. No particular IDE is required.

Check the frontend and start Vite while editing:

```bash
npm run typecheck
npm run dev
```

To use PHP APIs during development, run a local PHP/MySQL installation and point the Vite proxy at it with `VITE_PROXY_TARGET`. Alternatively, build and test through your PHP web server:

```bash
npm run build
```

For PHP linting, set `PHP_BIN` to a supported local `php.exe` or PHP binary before running `npm run lint:php`. See [Contributing](https://github.com/Vondereich/VonCMS/blob/main/CONTRIBUTING.md) for Composer setup, formatting, static analysis, integration tests and pull request expectations.

### How The Pieces Fit

```text
Browser
  -> PHP entry point: routing, metadata and initial data
  -> compiled React app: dashboard and interactive public theme
  -> PHP APIs
  -> MySQL
```

In the source checkout, the public entry point is `public/index.php`; in Deploy it is `index.php`. The PHP runtime owns authentication, permissions, storage and public data boundaries. Themes reuse the shared interfaces for presentation and public interaction.

### Repository Structure

```text
src/
  App.tsx                         Session, settings and route tree
  components/                     Editor, content renderer and UI
  hooks/                          Shared React data hooks
  plugins/von-core/features/      Admin features and built-in plugins
  routes/                         Public route resolver and admin content wrappers
  themes/                         Six bundled themes (Layout.tsx plus components/) and shared SDK

public/
  index.php                       PHP entry point, public routing and redirects
  document_*_helper.php           Page metadata, first-render data and static pages
  api/                            PHP endpoints
  install.sql                     Fresh installation schema
  .htaccess                       Routing and protection rules
  fonts/                          Local web fonts

docs/                             Developer and operator guides
server/test-integration.cjs       Integration smoke gate
create_release.cjs                Deploy and Source ZIP packaging
```

### Themes And Extensions

VonCMS includes **Default, TechPress, Digest, Portfolio, Prism and Corporate Pro**. Fresh installations use locally bundled Inter variable fonts. Custom fonts need their own licensed files; see [Custom Fonts](docs/CUSTOM_FONTS.md).

The internal Theme SDK (`src/themes/shared/index.ts`) provides shared rendering, SEO, comments, newsletter components, utilities and hooks. `ThemeLayoutProps` in `src/themes/types.ts` defines the inputs and actions a layout receives. New bundled themes must be registered in both the theme registry and lazy layout loader.

Plugins add optional behavior through the existing activation and rendering contracts. Built-in implementations live under `src/plugins/von-core/features/plugins/built-in/`. Read [Extension Development](docs/EXTENSION_DEVELOPMENT.md) before adding a theme, widget or backend integration.

### Checks And Packaging

Use the [contribution verification gate](https://github.com/Vondereich/VonCMS/blob/main/CONTRIBUTING.md#verification-gate) for changes. Review `npm outdated` before upgrading dependencies and check compatibility rather than applying every available version automatically.

With a current build and `PHP_BIN` configured, run the maintained integration smoke gate:

```bash
npm run test:integration
```

For authorized release packaging, `node create_release.cjs` runs the production build and creates `VonCMS_v<version>_Deploy.zip` and `VonCMS_v<version>_Source.zip`. It replaces the previous matching packages. A successful build alone does not verify the ZIPs; inspect their contents and verify the relevant release checks. The script does not create checksum sidecar files.

## Documentation

- [Features](docs/FEATURES.md)
- [Installation](docs/INSTALL.md)
- [Upgrade](docs/UPGRADE.md)
- [User Manual](docs/MANUAL.md)
- [VPS Deployment](docs/VPS.md)
- [Cloudflare R2 Image Storage (Experimental)](docs/MEDIA-STORAGE.md)
- [API](docs/API.md)
- [Routing](docs/ROUTING.md)
- [Security](docs/SECURITY.md)
- [Extension Development](docs/EXTENSION_DEVELOPMENT.md)
- [Custom Fonts](docs/CUSTOM_FONTS.md)
- [Changelog](CHANGELOG.md)
- [Contributing](https://github.com/Vondereich/VonCMS/blob/main/CONTRIBUTING.md)

## Contributing And Support

Bug reports, focused improvements, documentation and compatible themes or plugins are welcome. Read [CONTRIBUTING.md](https://github.com/Vondereich/VonCMS/blob/main/CONTRIBUTING.md) before opening a pull request. Report serious security issues privately to the maintainer before sharing exploit details publicly.

If VonCMS helps your publishing work, you can [sponsor its development](https://github.com/sponsors/Vondereich).

## License

VonCMS is licensed under **GPL-3.0-only**. See [LICENSE.md](LICENSE.md).
