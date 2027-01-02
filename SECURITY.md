# Security Policy

## Supported Versions

Only the latest stable release and the current `master` branch of this fork are supported with security updates.

| Version | Supported          |
| ------- | ------------------ |
| Latest  | :white_check_mark: |
| < Latest| :x:                |

## Reporting a Vulnerability

**Please do not report security vulnerabilities through public GitHub issues.**

If you have discovered a security vulnerability in this project, please report it privately. This gives us time to work with you to fix the issue before public exposure, reducing the chance that the exploit will be used before a patch is released.

### How to Report

Please use GitHub's private vulnerability reporting feature:

1. Navigate to the [Report a vulnerability](https://github.com/LordArrin/rss-bridge/security/advisories/new) page.
2. Fill in the form with as much detail as possible.
3. We will acknowledge receipt of your report within **3 business days**.

### What to Include in Your Report

To help us understand and triage the issue quickly, please include the following:
- Type of issue (e.g., SSRF, RCE, XSS, authentication bypass, etc.)
- Step-by-step instructions to reproduce the issue.
- Proof-of-concept or exploit code (if applicable).
- Potential impact on the application and its users.

## Scope

The following areas are considered in-scope for security reporting:
- The core library (`lib/`, `middlewares/`, `proxies/`).
- Official bridges shipped with the repository (`bridges-v2/`).
- The Docker build process, entrypoint scripts, and configuration handling.
- Authentication bypass and Remote Code Execution (RCE) vectors.

### Out of Scope

- Vulnerabilities in third-party dependencies (unless you have a patch or a mitigation strategy for this project).
- Issues related to specific external websites being scraped by the bridges.
- Social engineering or phishing attacks against users of this software.
- Custom bridges added by the end-user in their own environment (`/config/bridges-v2/`), unless the vulnerability stems from a flaw in the `SafeBridgeLoader` or core execution environment.

## Security Best Practices for Deployment

Since RSS-Bridge is a web scraper that handles user-defined parameters, please follow these guidelines when deploying the application:

1. **Volume Permissions**: Ensure the mounted `/config` directory and especially `bridges-v2/` are strictly read-only or only writable by trusted administrators. A compromised write-access to `bridges-v2/` will lead to Remote Code Execution (RCE) inside the container as the unprivileged `nginx` user — the startup compile-check drops privileges, so it never grants root.
2. **Network Isolation**: Run the container behind a reverse proxy and restrict access via IP whitelisting or OAuth (e.g., Authentik, Authelia) if you do not use the built-in authentication.
3. **Environment Variables**: Do not commit your `config.ini.php` or environment variables containing sensitive tokens/proxy credentials to version control.
4. **Ephemeral `/tmp`**: Mount `/tmp` as a size-limited tmpfs with `noexec,nosuid,nodev` (see `docker-compose.yml`). It holds the bridge compile-check sandbox scripts and the Trawl CA bundle; keeping it in RAM removes a disk persistence spot and wipes it on every restart. PHP scripts there are interpreted by `/usr/bin/php`, so `noexec` does not break the sandbox.
5. **Writable cache / opcache**: `/app/cache` is mounted as a `noexec,nosuid,nodev` tmpfs, so a compromised worker can neither plant nor execute a native binary there, and the opcache file cache is wiped on restart. The code tree (`/app`, `bridges-v2/`, `vendor/`) stays root-owned and read-only (W^X). A full `read_only: true` rootfs is intentionally not used: `bin/load-env` and the entrypoint generate configs under `/etc` and import custom bridges at startup.
6. **No process spawning in FPM**: `exec()` is disabled in the PHP-FPM pool. Bridge compile-checks run once at container startup in PHP subprocesses dropped to the `nginx` user (`s6-setuidgid`) and write a root-owned verdict map (`/app/bridge-verdicts.json`); workers only read it and load a bridge when its sha256 and PHP version match a positive verdict, failing closed otherwise. Adding or changing a custom bridge therefore requires a container restart. This removes the last process-spawn primitive from a PHP-level RCE inside the worker.
7. **Secret exposure boundary**: nginx and memcached start with an empty environment (`emptyenv`), so an RCE in those daemons cannot read application credentials. Secret env files (`AUTHENTICATION_*`, `PROXY_*`) under `/run/s6/container_environment` are written mode 0600 (root-only). PHP-FPM workers still receive the application environment by design (`clear_env = no`); prefer `AUTHENTICATION_PASSWORD_HASH` over a plaintext password.
8. **Writable paths**: only `/tmp` and `/app/cache` are worker-writable, both `noexec,nosuid,nodev` tmpfs. nginx scratch lives in `/tmp/nginx` (parent root-owned, created by the entrypoint); socket directories (`/run/php`, `/var/run/memcached`) are root-owned / mode 0750 — workers connect but cannot create files there. Logs go to stderr/stdout. `/run` is intentionally not `noexec`: s6-overlay executes its binaries from `/run/s6/basedir` (root-owned).  

## Response Timeline

- We will acknowledge receipt of your vulnerability report within **3 business days**.
- We will provide a detailed response and triage status within **14 days**.
- We will work on a patch and coordinate the release with you.
- We believe in **Responsible Disclosure** and will publicly credit researchers who report valid vulnerabilities (unless you prefer to remain anonymous).
