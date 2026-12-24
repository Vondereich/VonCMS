<?php
/**
 * VonCMS - Public Document Shell Helpers
 * Static HTML and critical styles printed by index.php. Status codes, headers and exits stay there.
 */

$documentShellHelperPath = realpath(__FILE__);
$requestedScriptPath = realpath((string) ($_SERVER['SCRIPT_FILENAME'] ?? ''));
if ($documentShellHelperPath !== false && $requestedScriptPath === $documentShellHelperPath) {
  http_response_code(403);
  exit('Forbidden');
}
unset($documentShellHelperPath, $requestedScriptPath);

if (!function_exists('voncms_render_maintenance_page')) {
  /** Standalone page for file-based maintenance mode. */
  function voncms_render_maintenance_page(): void
  {
    ?>
    <!DOCTYPE html>
    <html lang="en">

    <head>
      <meta charset="UTF-8">
      <meta name="viewport" content="width=device-width, initial-scale=1.0">
      <title>Site Maintenance</title>
      <style>
        body {
          font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, "Helvetica Neue", Arial, sans-serif;
          background: #f8fafc;
          color: #334155;
          display: flex;
          align-items: center;
          justify-content: center;
          height: 100vh;
          margin: 0;
        }

        .card {
          background: white;
          padding: 2.5rem;
          border-radius: 1rem;
          box-shadow: 0 10px 15px -3px rgba(0, 0, 0, 0.1);
          text-align: center;
          max-width: 450px;
          width: 90%;
        }

        h1 {
          color: #0f172a;
          margin: 0 0 1rem 0;
          font-size: 1.8rem;
        }

        p {
          margin: 0;
          line-height: 1.6;
        }

        .icon {
          font-size: 3rem;
          margin-bottom: 1rem;
        }
      </style>
    </head>

    <body>
      <div class="card">
        <div class="icon">&#128736;&#65039;</div>
        <h1>Under Maintenance</h1>
        <p>We are currently performing scheduled maintenance to improve our systems. We will be back shortly.</p>
      </div>
    </body>

    </html>
    <?php
  }
}

if (!function_exists('voncms_render_database_error_page')) {
  /** Generic outage page; never prints credentials or driver details. */
  function voncms_render_database_error_page(): void
  {
    ?>
      <!DOCTYPE html>
      <html lang="en">

      <head>
        <meta charset="UTF-8">
        <meta name="viewport" content="width=device-width, initial-scale=1.0">
        <title>Database Error</title>
        <style>
          body {
            font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, sans-serif;
            display: flex;
            align-items: center;
            justify-content: center;
            min-height: 100vh;
            margin: 0;
            background: #f1f5f9;
          }

          .error-box {
            text-align: center;
            padding: 40px;
            background: white;
            border-radius: 8px;
            box-shadow: 0 2px 10px rgba(0, 0, 0, 0.1);
            max-width: 500px;
          }

          h1 {
            color: #dc2626;
            margin: 0 0 16px;
            font-size: 24px;
          }

          p {
            color: #64748b;
            margin: 0;
            line-height: 1.6;
          }
        </style>
      </head>

      <body>
        <div class="error-box">
          <h1>Error establishing a database connection</h1>
          <p>This either means that the database server is down, or the database credentials are incorrect.</p>
        </div>
      </body>

      </html>
<?php
  }
}

if (!function_exists('voncms_render_content_unavailable_page')) {
  /** Neutral page for a failed content lookup, which must not be reported as a missing URL. */
  function voncms_render_content_unavailable_page(): void
  {
    echo <<<'HTML'
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="robots" content="noindex, nofollow">
  <title>Temporarily unavailable</title>
</head>
<body>
  <h1>Temporarily unavailable</h1>
  <p>Please try again shortly.</p>
</body>
</html>
HTML;
  }
}

if (!function_exists('voncms_render_critical_shell_styles')) {
  /** First-paint colours and the boot loader. Keep aligned with index.html. */
  function voncms_render_critical_shell_styles(): void
  {
    ?>
  <style>
    /* Critical shell colours prevent a white first paint before bundled CSS loads. */
    html {
      background-color: #f8fafc;
      color-scheme: light;
    }

    body {
      background-color: #f8fafc;
      color: #1e293b;
    }

    html.dark {
      background-color: #181819;
      color-scheme: dark;
    }

    html.dark body {
      background-color: #181819;
      color: #f1f5f9;
    }

    html[data-public-theme-scheme],
    html[data-public-theme-scheme] body {
      background-color: var(--von-public-boot-bg);
      color: var(--von-public-boot-text);
    }
    html[data-public-theme-scheme='dark'] {
      color-scheme: dark;
    }
    html[data-public-theme-scheme='light'] {
      color-scheme: light;
    }

    /* Keep this boot-loader block aligned with index.html. */
    .voncms-boot-canvas {
      display: grid;
      min-height: 100vh;
      min-height: 100dvh;
      place-items: center;
      background: inherit;
    }

    .voncms-loader-spinner {
      width: 26px;
      height: 26px;
      border: 2px solid #d8dce2;
      border-top-color: #64748b;
      border-radius: 50%;
      animation: voncms-loader-spin 900ms linear infinite;
    }

    html.dark:not([data-public-theme-scheme='light']) .voncms-loader-spinner,
    html[data-public-theme-scheme='dark'] .voncms-loader-spinner {
      border-color: #34343a;
      border-top-color: #b4b4bd;
    }

    .voncms-boot-spinner {
      opacity: 0;
      animation:
        voncms-loader-spin 900ms linear infinite,
        voncms-loader-reveal 160ms 300ms ease-out forwards;
    }

    @keyframes voncms-loader-spin {
      to {
        transform: rotate(360deg);
      }
    }

    @keyframes voncms-loader-reveal {
      to {
        opacity: 0.74;
      }
    }

    @media (prefers-reduced-motion: reduce) {
      .voncms-loader-spinner {
        animation: none;
      }

      .voncms-boot-spinner {
        opacity: 0.74;
      }
    }

    ::-webkit-scrollbar {
      width: 8px;
      height: 8px;
    }

    ::-webkit-scrollbar-track {
      background: transparent;
    }

    ::-webkit-scrollbar-thumb {
      background: #cbd5e1;
      border-radius: 99px;
    }

    ::-webkit-scrollbar-thumb:hover {
      background: #94a3b8;
    }

    .dark ::-webkit-scrollbar-thumb {
      background: #475569;
    }

    body {
      font-family: 'Inter', sans-serif;
      scroll-behavior: smooth;
    }

    .prose img {
      border-radius: 0.75rem;
      box-shadow: 0 4px 6px -1px rgb(0 0 0 / 0.1);
    }
  </style>
<?php
  }
}
