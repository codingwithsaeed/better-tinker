# Contributing to Better Tinker

Clone the repository and start the studio from its root with PHP 8.1 or newer.

```sh
./bin/better-tinker --no-open
```

Open the URL printed by the launcher. Edit the PHP, JavaScript, CSS, or HTML directly and refresh the browser. No build step is required.

## Project boundaries

- Keep the studio free of runtime package dependencies.
- Keep the entire frontend usable offline, including Monaco, fonts, icons, and workers. Serve assets locally and avoid CDN requests.
- Leave target Laravel projects untouched. Run snippets through the existing local or Docker driver without writing files or installing packages in the target.

## Before opening a pull request

Run the suite from the repository root.

```sh
php tests/run.php
```

Describe the behavior you changed and how you tested it. For UI changes, check both themes and include a screenshot. For runner changes, identify the execution mode and PHP or Laravel versions you exercised.
