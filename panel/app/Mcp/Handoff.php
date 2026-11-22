<?php

declare(strict_types=1);

namespace App\Mcp;

use App\Models\McpToken;

/**
 * What an AI agent is told: the short instructions sent when it connects, the detailed guide
 * (cloudops_guide) and the prompt the owner gives it with a new token (Settings → MCP access).
 */
final class Handoff
{
    /**
     * Where agents connect: the dedicated MCP hostname when there is one (install-panel.sh
     * --mcp-hostname), otherwise the panel's own address.
     */
    public static function endpoint(): string
    {
        $host = (string) config('cloudops.mcp.hostname');

        return $host !== '' ? "https://{$host}/mcp" : rtrim((string) config('app.url'), '/').'/mcp';
    }

    /**
     * Whether Cloudflare Access stands in front of the agents' address (an agent then needs a bypass
     * for /mcp or an Access service token). Never with a dedicated MCP hostname (its site is not
     * behind Access: the MCP token is the authentication) nor in direct mode (branch
     * no-cloudflare-access).
     */
    public static function behindAccess(): bool
    {
        return (string) config('cloudops.mcp.hostname') === ''
            && config('cloudops.access.mode') !== 'direct' && (string) config('cloudops.access.team_domain') !== '';
    }

    public static function instructions(): string
    {
        return <<<'TXT'
CloudOps is a hosting panel on one Linux server: it hosts websites (Laravel, PHP, static, Next.js, Node.js) from Git or a ZIP, with their addresses, Cloudflare DNS, HTTPS, MySQL databases, environment, files, workers, logs and backups. Every tool is a panel action run as the token's account, with the same permission checks and confirmations as the panel's buttons.
Start with cloudops_whoami and cloudops_guide. Ask the owner before anything that deletes, restores, reverts, suspends or replaces something. Deployments and jobs run in the background: follow them with deployments_wait and jobs_wait. There is no shell: change files with the files_* tools and settings with their tools. Never repeat the token or secret values (environment, keys) in your messages.
TXT;
    }

    public static function guide(): string
    {
        return <<<'TXT'
# CloudOps — how to work with it through MCP

## What CloudOps is
One Linux server (Ubuntu, Nginx, PHP 8.3, MySQL 8, Node.js 24) run by a privileged agent; this panel drives it. Each website ("application", identified by a slug such as `shop`) gets its own Linux user `co-<slug>`, folders under /srv/cloudops/apps/<slug> (releases/, shared/ with its .env and storage, current -> live release), its Nginx site, its addresses (hostnames) and optionally a MySQL database `co_<slug>`.

Website types:
- laravel: PHP 8.3 + Composer; document root public/; optional migrations on deploy, queue workers and the scheduler.
- php: plain PHP 8.3; document root public/ or the repository root.
- static: built files served by Nginx (a build folder such as dist/, build/, out/ or the root; optional single-page-app fallback). From Git (npm build on the server when package.json has a build script) or from a ZIP of built files.
- nextjs: `next build` then `next start`, two slots with zero-downtime switching; `.env` read at build and at start (NEXT_PUBLIC_* are compiled in: change them, then deploy again).
- node: any Node.js server started with `npm start`, listening on the PORT given to it (and HOST), behind Nginx.

## Permissions
The token acts as one panel account. Platform administrators can do everything; otherwise the role in the website's hosting account decides: viewer (look), developer (operate: deploy, environment, files, logs, database, workers, backups), owner (also delete, suspend, restore over). A website outside the account answers "not found". Tools reserved to administrators are not even listed for others; a read-only token lists only tools that change nothing.

## Deploy an application from Git
1. websites_create: slug, type, primary_domain (e.g. app.example.com), optional additional_domains, repository_url (SSH form git@github.com:owner/repo.git for a private repository; https for a public one) and branch; for laravel/php the PHP version and document root; optional database, environment lines (KEY=value per line), workers, scheduler, memory for Node/Next.js. It answers with the redirect to the website; websites_show then gives the website's **deploy key** (public half).
2. Give the repository read access: add that deploy key to the repository as a read-only deploy key (GitHub: Settings → Deploy keys). If you cannot, ask the owner to do it.
3. Addresses and DNS: if the address is under a managed domain whose Cloudflare DNS is connected (domains_show), CloudOps creates its DNS record itself; otherwise tell the owner which A record to create (the server's IP, proxied). HTTPS: under a managed domain secured with HTTPS, the address is served over HTTPS automatically; certificates_issue forces it for one address.
4. Environment: environment_set / environment_update before deploying (build-time variables for Next.js and static builds, APP_* and others for Laravel). The database's DB_* values are written automatically when the website has a database.
5. deployments_deploy, then deployments_wait with the deployment id from its redirect (/deployments/{id}) until it is successful or failed. On failure read the failed step and the log (deployments_show), fix (environment, code, settings) and deploy again. deployments_revert goes back to an earlier release.
6. Check: websites_show (health), logs_show, and the address itself.

## Create a website from a ZIP (laravel, php or static, without Git)
1. websites_import_upload_start with the archive's file name (.zip) and exact size in bytes: it answers {upload, chunk_bytes}.
2. websites_import_upload_chunk for each piece, in order: offset = bytes already sent (0 first), chunk = the piece in base64. Keep pieces at most about 6 MiB before base64 (a request is limited to about 12 MB). On a 409 answer, resume from its `received`.
3. websites_import_upload_finish: the panel checks the archive and detects its type; then websites_import_review shows what it found.
4. websites_import_zip with the upload id, slug, type (as detected), document root and address: it queues the import job (extract, then first deployment). Follow it with jobs_wait.

## Everyday work
- Settings of a website: settings_show; settings_update (name, health path, repository and branch...); settings_hosting (document root, memory of Next.js/Node.js, single-page-app fallback); settings_restart. The PHP version is 8.3.
- Addresses: hostnames_list, hostnames_add, hostnames_set_primary, hostnames_remove.
- Files: files_list, files_read, files_download, files_write, files_create, files_mkdir, files_rename, files_move, files_operation; files_upload for small files, files_upload_start / files_upload_chunk / files_upload_finish for large ones. Only inside the website's areas (source, live, storage; logs read only).
- Database: database_show (name and user; the password is only in the website's .env as DB_PASSWORD), database_create, database_rotate (new password written to .env), database_delete.
- Workers and scheduler (Laravel): workers_show, workers_set, workers_restart, workers_scheduler.
- Logs: logs_show (Nginx, PHP, application and runtime logs).
- Backups: backups_list, backups_create, backups_restore and backups_delete (ask the owner first), off-server copies (backups_remote_*) when R2 storage is configured.
- Managed domains: domains_list, domains_add, domains_show, domains_secure (HTTPS), domains_dns_connect (a Cloudflare DNS token for that domain only), domains_record_set, domains_hostname_add... HTTPS of the server: https_status.
- Jobs and history: jobs_list, jobs_active, jobs_show, jobs_status, jobs_wait, jobs_cancel, audit_log.
- Administrators also have accounts_*, invitations_*, kept_backups_* and backup_storage_*.

## Rules
- Ask the owner and wait for a clear yes before anything that deletes, restores, reverts, suspends, rotates a password or replaces something. Some tools need a typed confirmation (the slug or name) exactly as the panel asks: give it only after the owner agreed.
- Long work is queued: never call the same deployment or job twice while one is running; wait for it.
- A call that runs longer than about 100 seconds may be cut by Cloudflare while the work goes on: check the result with the matching read tool before retrying.
- There is no shell and no root access: everything goes through these tools. If something cannot be done with them, say so and tell the owner what is needed.
- Never show the token, passwords, keys or .env values in your answers unless the owner asks for one value.
TXT;
    }

    /**
     * The prompt to give an AI agent, with its token.
     */
    public static function prompt(string $token, string $scope): string
    {
        $endpoint = self::endpoint();
        $access = $scope === McpToken::FULL
            ? 'full access: it can create, change, deploy and delete websites, files, databases, domains and backups, with my account\'s permissions'
            : 'read-only access: it can look at everything my account can see, and change nothing';
        $headers = "Authorization: Bearer {$token}";
        $cloudflare = '';
        $extraHeaders = '';
        $extraJson = '';
        if (self::behindAccess()) {
            $cloudflare = "\nThe panel is behind Cloudflare Access. If I gave you a Cloudflare Access service token, also send its two headers on every request:\nCF-Access-Client-Id: <client id>\nCF-Access-Client-Secret: <client secret>\n(Without them, I must have added a Cloudflare Access bypass for /mcp.)\n";
            $extraHeaders = ' --header "CF-Access-Client-Id: <client id>" --header "CF-Access-Client-Secret: <client secret>"';
            $extraJson = ', "CF-Access-Client-Id": "<client id>", "CF-Access-Client-Secret": "<client secret>"';
        }

        return <<<TXT
You will manage my web hosting server through its CloudOps panel, using the CloudOps MCP server. This token gives you {$access}.

## Connect to the MCP server
- Transport: Streamable HTTP (MCP), JSON responses
- URL: {$endpoint}
- Header: {$headers}
{$cloudflare}
Claude Code:
claude mcp add --transport http cloudops {$endpoint} --header "{$headers}"{$extraHeaders}

Clients that take a JSON configuration with HTTP servers (Cursor, VS Code, Windsurf...):
{"mcpServers": {"cloudops": {"type": "http", "url": "{$endpoint}", "headers": {"Authorization": "Bearer {$token}"{$extraJson}}}}}

Clients that can only start local servers (Claude Desktop...), through the mcp-remote bridge (Node.js needed):
{"mcpServers": {"cloudops": {"command": "npx", "args": ["-y", "mcp-remote", "{$endpoint}", "--header", "Authorization:\${CLOUDOPS_AUTH}"], "env": {"CLOUDOPS_AUTH": "Bearer {$token}"}}}}

Check the connection: list the tools, then call cloudops_whoami. The complete reference of the tools is in the CloudOps repository, docs/MCP-API.md.

## How to work
1. First call cloudops_whoami (who you act as) and cloudops_guide (how CloudOps hosts websites and the exact steps to deploy each kind of application).
2. Every tool is a button of my panel: same permissions, same checks, same confirmations. There is no shell: use the tools.
3. Before anything that deletes, restores, reverts, suspends, rotates a password or replaces something, ask me and wait for my yes.
4. Deployments and jobs run in the background: follow them with deployments_wait and jobs_wait; read the failed step and the logs when something fails, fix it, and try again.
5. To deploy an application: websites_create (with its Git repository, type and address), give the repository read access with the website's deploy key, set its environment, deployments_deploy, deployments_wait, then check the website. Without Git (laravel, php or static): the websites_import_upload_* tools, then websites_import_zip.
6. Keep this token secret: never write it in files, commits, logs or answers. Do not repeat passwords, keys or .env values unless I ask for one.
7. If something cannot be done with the tools (there is no shell on the server), tell me what is needed instead of looking for another way in.
TXT;
    }
}
