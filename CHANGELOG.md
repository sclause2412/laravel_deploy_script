# Changelog

## [v3.0.1]

### 🐞 Bugfix

- Fix Composer detection and execution in environments with a restricted or empty `PATH`.
- Resolve process executables reliably before running Composer and deployment commands.
- Validate and acknowledge GitHub webhook ping events without starting a deployment.

---

## [v3.0.0]

### ✨ New

- Add session-authenticated and CSRF-protected installer access, with optional deletion of installer files at completion.
- Replace shell-string command execution with argument-array process execution.
- Validate GitHub repository, branch, webhook event, signature, and commit.
- Add exclusive deployment lock files with authenticated stale-lock cleanup, stage history, health checks, and best-effort code rollback.
- Preserve existing `.env` files and reject unsafe repository path/configuration cases.
- Document Direct deployment and hosting limitations.
- Finish Apache per-directory rewrites to keep subdirectory Laravel public paths internal and prevent rewrite rules from reprocessing them.
- Offer to move the installer and its authentication file into Laravel's `public` directory after checkout.
- Detect the web server in the initial overview, skip `.htaccess` generation on Nginx, and show a path-specific Nginx configuration example.

### ⛔ Limitations

- Deployments still update the working directory in place; release-based activation and hosting-matrix integration tests are not included.

---

## [v2.0.3]

### ♻️ Change

- Using --no-dev and --optimize-autoloader for composer commands

---

## [v2.0.2]

### 🐞 Bugfix

- Fix issue if posix functions are not installed (in deploy file)
- Fix issue with home path for Windows

---

## [v2.0.1]

### 🐞 Bugfix

- Fix issue if posix functions are not installed

---

## [v2.0.0]

### ✨ New

- Support setups where rights are limited to current folder
- Support setups where app need to run in subfolder
- Add more checks

### ♻️ Change

- Improve deploy.php folder detection
- Improve writing of .env settings

---


## [v1.1.0]

### ✨ New

- Check prerequisites

### 🐞 Bugfix

- Layout issues with buttons
- Support windows environment

---

## [v1.0.0]

**First release**

### ✨ New

- Automatic SSH keypair generation
- Checkout of public and private repository
- Installation of dependencies for your project (Composer & npm)
- Live creation / modification of .env file
- Run migrations
- Run npm build
- Create storage link
- Optimize project (artisan optimize)
- Creation of deploy file
- Instructions for setting up GitHub
