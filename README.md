<p align="center">
  <strong>English</strong> · <a href="README.fa.md">فارسی (Persian)</a>
</p>

<p align="center">
  <picture>
    <source media="(prefers-color-scheme: dark)" srcset="docs/assets/banner-dark.svg">
    <source media="(prefers-color-scheme: light)" srcset="docs/assets/banner-light.svg">
    <img src="docs/assets/banner-light.svg" alt="Better Tinker — interactive PHP &amp; Laravel scratchpad studio" width="100%">
  </picture>
</p>

<p align="center">Run PHP locally or in Docker and inspect the result beside your code.</p>

<p align="center">
  <a href="https://github.com/codingwithsaeed/better-tinker/actions/workflows/ci.yml"><img src="https://github.com/codingwithsaeed/better-tinker/actions/workflows/ci.yml/badge.svg" alt="CI status"></a>
  <img src="https://img.shields.io/badge/PHP-8.1%2B-6366f1" alt="PHP 8.1+">
  <a href="LICENSE"><img src="https://img.shields.io/badge/License-MIT-38bdf8" alt="MIT License"></a>
  <img src="https://img.shields.io/badge/Zero-Dependencies-10b981" alt="Zero Dependencies">
</p>

Write PHP or Eloquent code, inspect return trees, evaluate inline magic comments (`//?`), profile SQL queries with N+1 detection, and test database mutations safely inside automatic rollback transactions — without installing any package inside your Laravel project.

## Highlights

- **Zero Project Pollution**: Connects to any Laravel or PHP folder (or running Docker container) via isolated `STDIN` execution — no Composer package or temporary files added to your target app.
- **Dual Execution Engine (Local + Docker)**:
  - **Local Driver**: Auto-discovers PHP binaries (Homebrew, Herd, system PHP) and bootstraps `vendor/autoload.php` + `bootstrap/app.php`.
  - **Docker Driver**: Executes seamlessly inside running containers via `docker exec -i`.
  - **Dockerized Sidecar Ready**: Ships with `Dockerfile`, `docker-compose.yml`, and `docker-compose.sidecar.yml` to run alongside any Dockerized Laravel stack.
- **Fast & Cached Architecture**: Caches PHP binary and Docker container probes, fingerprints project introspection with single-flight locking, serves `/api/symbols` and static assets with `ETag`/`304` and gzip caching, memoizes Monaco completion indexes, and runs the built-in PHP server with multiple workers.
- **Inline Magic Comments (`//?`)**: Append `//?` to any line to inspect intermediate values and loop hit counts directly inline next to your code.
- **100% Offline Monaco Editor**: Vendored Monaco Editor (`v0.52.2`) with custom PHP Monarch grammar (including double-quoted string interpolation highlighting), Dark/Light Islands themes, and zero runtime CDN dependency.
- **Context-Aware PHP & Laravel IntelliSense**:
  - Live `$variable` type inference (`Model`, `Builder`, `Collection`, `Carbon`, `Enum`, custom `App\*` services).
  - Instant `Model::`, `Enum::`, `Facade::`, and `$model->` / fluent chain completions.
  - String-literal completions inside `where('...')` (table columns), `with('...')` (relations & nested dot relations), `DB::table('...')` (tables), `config('...')`, and `route('...')`.
  - Automatic `use` import insertion for project classes and enums.
- **Execution Controls**: Run selected code with its top-level `use` imports, trigger **Live** auto-run as you type, or click **Stop** to cancel an active execution through `POST /api/cancel`.
- **Result Inspector**: Search keys and values in return and dump trees. Switch list-like Collections and arrays of records to **Table** view, including loaded Eloquent relations. Copy structured results as JSON or export tabular rows as CSV.
- **Monaco Hover & Schema Refresh**: Hover over models, enums, and PHP functions for details, and click **Refresh** in the **Models** inspector tab after changing your workspace schema.
- **SQL Query Profiler & N+1 Detector**: Captures executed SQL queries with bound parameters interpolated, execution time in milliseconds, and duplicate query warnings. Filter by SQL text, **Duplicate**, or **Slow >50ms**.
- **Safe Transaction Sandbox (`Rollback`)**: Wraps execution in `DB::beginTransaction()` and rolls back automatically at shutdown so you can test writes safely.
- **Local-First Security**: Frictionless on `127.0.0.1` by default, while automatically enforcing token auth (`BETTER_TINKER_TOKEN` / `storage/auth_token`) + `SameSite=Strict` cookie on non-loopback or Docker binds, `X-Better-Tinker` + same-origin validation on mutating `/api/*` endpoints, browse root confinement, and atomic JSON state persistence.
- **Islands UI & Multi-Tab Workspace**: Dark/Light themes, responsive horizontal/vertical split layout across desktop and narrow viewports, redesigned Islands Command Palette (`Cmd + K`) with keycaps and recipes, custom accessible Environment dropdowns and local folder browser (`~` expansion & shortcut chips), About dialog (click the top-left brand icon), saved snippets library with JSON import/export, and execution history. Double-click a tab to rename it inline, middle-click to close it, or choose **Duplicate Active Tab** in the palette.

## Preview

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="docs/assets/screenshot-dark.png">
  <source media="(prefers-color-scheme: light)" srcset="docs/assets/screenshot-light.png">
  <img src="docs/assets/screenshot-light.png" alt="Better Tinker workspace with the code editor and result inspector" width="100%">
</picture>

<table>
  <tr>
    <td width="50%" align="center">
      <strong>Command Palette (<code>⌘ + K</code>)</strong><br><br>
      <img src="docs/assets/screenshot-palette.png" alt="Better Tinker Islands Command Palette" width="100%">
    </td>
    <td width="50%" align="center">
      <strong>Execution Environment</strong><br><br>
      <img src="docs/assets/screenshot-env.png" alt="Better Tinker Execution Environment modal" width="100%">
    </td>
  </tr>
</table>

## Quick Start (Local CLI)

Requires **PHP 8.1+** on your machine. No `npm` or `composer install` step required:

```bash
git clone https://github.com/codingwithsaeed/better-tinker.git better-tinker
cd better-tinker
./bin/better-tinker
```

Open `127.0.0.1:4040` in your browser (the launcher opens it automatically on macOS/Linux).

Custom host or port:

```bash
./bin/better-tinker --host 127.0.0.1 --port 4040 --project /path/to/laravel-app
```

## Configuration & Caching

Environment variables (all optional):

| Variable | Default | Description |
| :--- | :--- | :--- |
| `BETTER_TINKER_HOST` / `BETTER_TINKER_PORT` | `127.0.0.1` / `4040` | Bind address of the dev server. |
| `BETTER_TINKER_DEFAULT_PATH` | - | Project opened on first launch. |
| `BETTER_TINKER_DOCKER_CONTAINER` | - | Container selected on first launch. |
| `BETTER_TINKER_TIMEOUT` | `30` | Execution timeout in seconds. |
| `BETTER_TINKER_STORAGE_DIR` | `storage/` | Where state, caches and the access token are written. |
| `BETTER_TINKER_PROJECTS_ROOT` | parent of the install (local only) | "Projects" shortcut in the folder browser. |
| `BETTER_TINKER_BROWSE_ROOTS` | default path, projects root, `$HOME`, `/workspace` | Comma-separated directories the folder browser may traverse. |
| `BETTER_TINKER_TOKEN` | auto-generated | Fixed access token for non-loopback binds. |

Performance caches live under `storage/cache/` and are safe to delete at any time:

- PHP binary discovery and Docker probes are cached briefly; append `?refresh=1` or use the UI refresh buttons to bypass them.
- Project introspection is cached per target fingerprint (path + file sizes/mtimes) and merges concurrent boots into one. Local projects re-introspect after code changes; Docker targets cannot be fingerprinted from the host, so their cache expires after 60 seconds (or use **Refresh Project Models & IntelliSense**).
- `/api/symbols` and static assets are served with `ETag`/`304` revalidation; compressed assets are cached under `storage/http-cache/`.

> **Security note:** Better Tinker runs code and reads project files. On loopback (`127.0.0.1`, the default) it stays frictionless, but as soon as it binds a non-loopback address (`--host 0.0.0.0`, or inside Docker) it requires an access token: requests without it get `401`, including `GET /api/*` and the HTML page. The token is read from `BETTER_TINKER_TOKEN`, or generated into `storage/auth_token` (0600) on first use and printed in the server logs. Open `http://<host>:<port>/?token=<token>` once; a `SameSite=Strict` cookie keeps the session. In Docker, find the token with `docker compose logs better-tinker` (or set `BETTER_TINKER_TOKEN`). The folder browser is also restricted to the configured browse roots.

## Running with Docker

### 1. Standalone Container

```bash
docker compose up -d --build
```

### 2. Sidecar Alongside an Existing Dockerized Laravel App

Copy the service block from `docker-compose.sidecar.yml` into your Laravel project's `docker-compose.yml` (or mount your project folder to `/workspace`) to inspect and run code inside your app's network and PHP runtime.

> **Docker hardening:** the image intentionally runs as root because it is a development tool that mounts your project and optionally the Docker socket; mounting `/var/run/docker.sock` is effectively host-level access, so only do it on trusted machines. The compose files bind the published port to `127.0.0.1`, cap memory/CPU, and the container requires an access token (see above). For shared deployments, pin the base image by digest and run as a non-root user with matching volume ownership.

## Keyboard Shortcuts

| Action | macOS | Windows / Linux |
| :--- | :--- | :--- |
| **Run Code** | `⌘ + Enter` | `Ctrl + Enter` |
| **Run Selected Code** | `⌘ + ⇧ + Enter` | `Ctrl + ⇧ + Enter` |
| **Trigger IntelliSense** | `⌘ + I` or `⌥ + Space` or `⌥ + Esc` | `Ctrl + Space` |
| **Command Palette** | `⌘ + K` | `Ctrl + K` |
| **Toggle Line Comment** | `⌘ + /` | `Ctrl + /` |
| **Indent / Outdent** | `Tab` / `Shift + Tab` | `Tab` / `Shift + Tab` |

## Project Structure

```text
better-tinker/
├── bin/better-tinker          # CLI server launcher (multi-worker built-in PHP server)
├── config/config.php          # Studio configuration & env overrides
├── docs/assets/               # README banners, screenshots, and social preview
├── public/                    # Zero-build Islands Web UI & IntelliSense engine
│   ├── index.html             # App shell & modals (Palette, Environment, Snippet, About)
│   ├── favicon.svg            # Browser mark
│   └── assets/
│       ├── app.js             # Studio state, tabs, modals, and execution controller
│       ├── autocomplete.js    # Context-aware PHP & Laravel IntelliSense engine
│       ├── brand/             # Master mark and theme-specific wordmarks
│       ├── monaco-setup.js    # PHP language, Islands themes, and hover providers
│       ├── output.js          # Result trees, tabular exports, and SQL filters
│       ├── snippets.js        # Built-in recipes for Command Palette
│       ├── style.css          # Islands Dark/Light styling & responsive layout
│       └── vendor/monaco/     # Vendored offline Monaco Editor
├── .github/
│   ├── ISSUE_TEMPLATE/        # Bug reports and feature requests
│   ├── PULL_REQUEST_TEMPLATE.md
│   └── workflows/ci.yml       # Continuous integration checks
├── CONTRIBUTING.md            # Development and contribution guide
├── README.md                  # English documentation
├── README.fa.md               # Persian (فارسی) documentation
├── router.php                 # Built-in PHP server router, auth gate & ETag/gzip assets
├── src/
│   ├── Engine/                # AST/Token transformer, Introspector, Local & Docker runners
│   ├── Http/                  # JSON API controller
│   └── Support/               # Auth, Cache, EnvFinder, HTTP validators & Storage
├── tests/run.php              # Zero-dependency PHP, HTTP & JS syntax test suite
├── Dockerfile                 # Container image definition
├── docker-compose.yml         # Standalone Docker setup
└── docker-compose.sidecar.yml # Sidecar template for Laravel projects
```

## Testing

Run the built-in zero-dependency test suite:

```bash
php tests/run.php
```

## Contributing

See [CONTRIBUTING.md](CONTRIBUTING.md) for local setup, architecture guidelines, and checks before opening a pull request.

## Author

Created by **Saeed Ahmadi** ([@codingwithsaeed](https://github.com/codingwithsaeed)) · [github.com/codingwithsaeed/better-tinker](https://github.com/codingwithsaeed/better-tinker).

## License

Released under the [MIT License](LICENSE).
