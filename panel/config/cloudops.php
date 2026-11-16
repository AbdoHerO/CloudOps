<?php

return [

    /*
    | The CloudOps agent: the only privileged component. The panel reaches it through its Unix
    | socket and never runs privileged commands itself.
    */
    'agent' => [
        'socket' => env('CLOUDOPS_AGENT_SOCKET', '/run/cloudops/agent.sock'),
        'connect_timeout' => (float) env('CLOUDOPS_AGENT_CONNECT_TIMEOUT', 5),
        // Long enough for deploy.run (30 min in the catalogue) plus a margin.
        'timeout' => (int) env('CLOUDOPS_AGENT_TIMEOUT', 1830),
    ],

    'server' => [
        'name' => env('CLOUDOPS_SERVER_NAME', 'local'),
        // The address a domain's A record must point at (DNS instructions and checks on the
        // Domains page). Empty: the instructions say "this server's public IPv4 address".
        'public_ip' => env('CLOUDOPS_PUBLIC_IP', ''),
    ],

    /*
    | Health checks: the health path through Nginx. 127.0.0.1 with each application's Host header
    | until Phase 8 gives the hostnames HTTPS.
    */
    'monitor' => [
        'base_url' => env('CLOUDOPS_MONITOR_BASE_URL', 'http://127.0.0.1'),
    ],

    // The public panel hostname (install-panel.sh --public-hostname), for messages.
    'panel_hostname' => env('CLOUDOPS_PANEL_HOSTNAME', ''),

    /*
    | Cloudflare Access in front of the panel hostname (Phase 8, D-26): the team domain
    | (<team>.cloudflareaccess.com) and the Access application's AUD tag. Empty: not checked
    | (the loopback site is never checked).
    |
    | mode: "cloudflare" (default) or "direct" (no Cloudflare Access: the panel's own password +
    | authenticator sign-in is the gate, see App\Auth\PanelAccess). remember_days: how long
    | "Remember this device" keeps a browser signed in (0: not offered; at most 90). two_factor:
    | "required" (default) or "off" (password only: the owner's choice, see PanelAccess).
    */
    'access' => [
        'mode' => env('CLOUDOPS_ACCESS_MODE', 'cloudflare'),
        'two_factor' => env('CLOUDOPS_TWO_FACTOR', 'required'),
        'remember_days' => (int) env('CLOUDOPS_REMEMBER_DAYS', 0),
        'team_domain' => env('CLOUDOPS_ACCESS_TEAM_DOMAIN', ''),
        'aud' => env('CLOUDOPS_ACCESS_AUD', ''),
        // Who may create the owner account in the browser (comma-separated): the address must
        // also be the one Cloudflare Access verified for the request. Empty: no web setup.
        'owner_emails' => array_values(array_filter(array_map(
            static fn (string $email): string => mb_strtolower(trim($email)),
            explode(',', (string) env('CLOUDOPS_OWNER_EMAILS', '')),
        ))),
    ],

    /*
    | Signed push webhooks (GitHub, GitLab): POST /hooks/{github|gitlab}/{slug}.
    */
    'webhooks' => [
        'per_minute' => (int) env('CLOUDOPS_WEBHOOKS_PER_MINUTE', 30),
    ],

    /*
    | File Manager (M5). Uploads and downloads pass through the transfer folder, private to the
    | panel user (0700), which the agent also checks. Uploads arrive in chunks; abandoned ones
    | are removed after a few hours (cloudops:files-clean).
    */
    'files' => [
        'transfer_dir' => env('CLOUDOPS_TRANSFER_DIR', '/srv/cloudops/panel/shared/transfer'),
        'chunk_bytes' => 8 * 1024 * 1024,
        // Must not exceed the agent's files_max_upload_mb (default 1024).
        'max_upload_bytes' => (int) env('CLOUDOPS_FILES_MAX_UPLOAD_MB', 1024) * 1024 * 1024,
        'editor_bytes' => 2 * 1024 * 1024,
    ],

    /*
    | The video guide (sidebar, "Video guide"). Its files are not in the repository: guide.mp4, guide.vtt
    | (subtitles), chapters.json and poster.jpg are copied into this folder, which on a server is
    | shared/storage/app/guide and so survives every release. Without guide.mp4 the page says so.
    */
    'guide' => [
        'dir' => env('CLOUDOPS_GUIDE_DIR', storage_path('app/guide')),
    ],

];
