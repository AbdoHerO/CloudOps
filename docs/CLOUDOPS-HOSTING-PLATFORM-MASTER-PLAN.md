# CloudOps — Hosting Platform Expansion
## Master Autonomous Implementation Prompt

You are working on the CloudOps project.

Repository:

E:\CloudOps

GitHub repository:

https://github.com/AbdoHerO/CloudOps

Your mission is to evolve the existing CloudOps system into a complete browser-based hosting platform for non-technical users.

The final product must allow a normal hosting customer to manage and deploy supported PHP/Laravel websites without SSH, FTP, SFTP, FileZilla, terminal access, direct Nginx administration, direct PHP-FPM administration, direct MySQL administration, or direct Cloudflare dashboard interaction.

The customer should be able to perform supported hosting operations entirely from the CloudOps web panel.

---

# 1. OPERATING MODE

Work autonomously.

Do not stop after producing a plan.

Inspect the existing repository and implementation first.

Then:

1. Understand the current architecture.
2. Identify what already exists.
3. Identify what is missing.
4. Update the authoritative roadmap.
5. Design contracts and data models.
6. Implement the work phase by phase.
7. Run tests after every meaningful milestone.
8. Fix failures.
9. Update documentation.
10. Commit changes.
11. Push to GitHub when appropriate.
12. Continue to the next phase.

Do not repeatedly ask the user for confirmation.

You are authorized to modify the CloudOps repository, implementation, tests, documentation, and configuration necessary to complete this project.

Stop only for a genuine blocker such as:

- missing credential that cannot safely be generated
- CloudForge-only operation requiring user interaction
- destructive action without a safe rollback
- wrong VPS
- fundamental architecture conflict
- security boundary violation
- unavailable external dependency
- action outside CloudOps ownership

Do not stop merely because a task is large.

Break large work into phases and continue.

---

# 2. PRODUCT VISION

CloudOps must eventually provide a hosting experience similar in capability to:

- cPanel
- CloudPanel
- Hostinger hPanel

while preserving the existing CloudOps architecture and security model.

The target experience is:

    Add Domain
        ↓
    Verify Domain
        ↓
    Connect Cloudflare
        ↓
    Configure DNS
        ↓
    Create Website
        ↓
    Upload ZIP / Git Repository
        ↓
    Detect Application
        ↓
    Configure PHP
        ↓
    Create Database
        ↓
    Configure Environment
        ↓
    Configure Domain
        ↓
    Issue SSL
        ↓
    Deploy
        ↓
    Health Check
        ↓
    Website ONLINE

After deployment, the user must be able to manage the application through:

    Websites
    Domains
    Subdomains
    File Manager
    Databases
    Environment
    Deployments
    SSL
    Workers
    Cron / Scheduler
    Logs
    Backups
    Settings

without requiring terminal access.

---

# 3. EXISTING ARCHITECTURE — DO NOT BREAK IT

CloudOps is a separate project from CloudForge.

CloudForge remains the infrastructure layer.

CloudOps remains the hosting/application control plane.

Do not turn CloudOps into a CloudForge replacement.

CloudForge owns:

- VPS lifecycle
- infrastructure provisioning
- network/firewall
- Docker
- Jenkins
- infrastructure-level Nginx
- CloudForge Nginx bridge
- Cloudflare infrastructure-level resources where already owned
- infrastructure credentials

CloudOps owns:

- PHP applications
- application users
- application directories
- PHP-FPM
- CloudOps application Nginx configuration
- domains/hostnames assigned to CloudOps applications
- certificates for CloudOps applications
- MySQL application databases
- Git deployments
- Composer
- npm/build steps
- environment variables
- releases
- rollback
- workers
- cron
- logs
- application backups
- browser-based file management

NEVER violate this ownership boundary.

---

# 4. CLOUDOPS SECURITY ARCHITECTURE

Preserve:

    Laravel Panel
          |
          | Unix socket
          v
    Privileged Go Agent
          |
          v
    Allowlisted operations

The Laravel panel is NOT root.

The Go agent is the privileged boundary.

The agent MUST NOT expose arbitrary shell execution.

Never create an API such as:

    execute(command)

Never allow:

    command: "rm -rf ..."

Never allow arbitrary root commands from the panel.

Every privileged operation must be represented by an explicit operation contract.

Examples:

    filesystem.list
    filesystem.read
    filesystem.write
    filesystem.mkdir
    filesystem.rename
    filesystem.move
    filesystem.copy
    filesystem.delete
    filesystem.upload
    filesystem.download
    filesystem.archive
    filesystem.extract

Every operation must:

- validate inputs
- enforce authorization
- enforce application ownership
- enforce filesystem boundaries
- prevent path traversal
- prevent symlink escapes
- produce structured results
- produce safe audit information
- never leak secrets

---

# 5. CURRENT STATE — INSPECT, DO NOT ASSUME

Before implementing anything, inspect the actual repository.

Read:

- CLAUDE.md
- README.md
- docs/
- contracts/
- agent/
- panel/
- scripts/
- existing tests
- CI configuration

Inspect the current implementation of:

- applications
- domains
- hostnames
- DNS
- Cloudflare
- certificates
- Nginx
- PHP-FPM
- deployments
- rollback
- databases
- workers
- scheduler
- backups
- logs
- authentication
- authorization
- agent contracts
- Unix socket communication
- audit logging

Do NOT rebuild features that already exist.

Create a gap analysis before modifying the architecture.

---

# 6. CURRENT HOSTING CAPABILITIES

The existing CloudOps implementation already has substantial hosting functionality.

Preserve and extend it.

Existing capabilities include:

- application provisioning
- per-application Linux user
- application directories
- PHP-FPM pools
- Nginx application configuration
- application domains/hostnames
- MySQL database provisioning
- Git deployment
- Composer
- npm build support
- environment management
- APP_KEY generation
- releases/current
- deployment rollback
- workers
- scheduler
- logs
- backups
- health checks
- application deletion
- capacity limits
- deployment validation
- panel-agent communication
- HTTPS/certificate automation
- Cloudflare integration for the current managed domain

Do not duplicate these capabilities.

Extend their abstractions where necessary.

---

# 7. MAJOR NEW OBJECTIVE

Introduce a generalized hosting platform architecture consisting of:

    Managed Domains
    Hostnames
    Applications
    Files
    Databases
    Deployments
    Certificates
    DNS
    Workers
    Cron
    Backups
    Jobs
    Audit Events

The system must support multiple completely independent domains.

Example:

    abdocloud.com
    myshop.com
    client.ma
    example.fr

Each domain must be independent.

---

# 8. PHASE M4 — MULTIPLE INDEPENDENT DOMAINS

Create a first-class Managed Domain resource.

Conceptually:

    ManagedDomain
        |
        +-- Hostnames
        |
        +-- DNS
        |
        +-- Certificates
        |
        +-- Applications

A domain such as:

    myshop.com

must not be treated as merely a subdomain of:

    abdocloud.com

---

## 8.1 Managed Domain model

Design an appropriate model containing information such as:

    id
    name
    status
    cloudflare_zone_id
    cloudflare_account_id
    verification_status
    nameserver_status
    dns_status
    ssl_status
    created_at
    updated_at

Use the project's existing database conventions.

Do not blindly copy this schema if the existing architecture suggests a better normalized design.

---

## 8.2 Domain states

Support clear states such as:

    pending
    verifying
    active
    dns_error
    cloudflare_error
    ssl_error
    suspended

Use a state machine if appropriate.

---

## 8.3 Domain onboarding

Create a guided:

    Add Domain

flow.

User enters:

    myshop.com

CloudOps should:

1. Validate syntax.
2. Check whether the domain already exists.
3. Check Cloudflare.
4. Detect whether the domain is managed.
5. Verify DNS.
6. Display required DNS changes.
7. Configure DNS when permitted.
8. Prepare SSL.
9. Mark the domain ready.

If the domain is not present in Cloudflare, clearly explain what the user must do.

Do not implement domain purchasing/registrar integration unless the architecture specifically supports it.

Domain registration remains outside CloudOps for this phase.

---

# 9. CLOUDFLARE SECURITY

Never reuse CloudForge's broad Cloudflare credentials.

CloudOps must use its own narrow Cloudflare credentials.

The implementation must:

- scope credentials appropriately
- never log tokens
- never store tokens in Git
- never display tokens
- never send tokens to the browser
- never expose them through APIs
- never place them into job metadata
- never place them into normal logs

Where possible, use the smallest permission scope necessary.

The system must support multiple managed zones without creating a giant unrestricted credential.

---

# 10. DNS MANAGEMENT

For each managed domain, provide DNS visibility.

Display:

    A
    AAAA
    CNAME
    TXT
    MX
    CAA

as appropriate.

The user should be able to see:

    Expected
    Current
    Status

Example:

    @
    Expected: 51.170.131.166
    Current: 51.170.131.166
    Status: Correct

If Cloudflare credentials permit modification, allow safe DNS management.

Do not allow CloudOps to modify DNS zones it does not own.

---

# 11. HOSTNAME / SUBDOMAIN MANAGEMENT

A domain must support multiple hostnames.

Example:

    myshop.com
    www.myshop.com
    api.myshop.com
    admin.myshop.com
    blog.myshop.com

Create a clear relationship:

    Managed Domain
          |
          +-- Hostnames
                  |
                  +-- Application

A hostname may be attached to an application.

Provide:

    Add hostname
    Remove hostname
    Change application
    View DNS status
    View SSL status

Prevent hostname conflicts.

---

# 12. MULTI-DOMAIN SSL

Generalize the existing certificate implementation.

For:

    myshop.com

support:

    myshop.com
    *.myshop.com

when appropriate.

The apex must be explicitly included.

Certificates must:

- be generated automatically
- be stored securely
- be root-readable only where necessary
- never expose private keys to the browser
- renew automatically
- validate with nginx -t before replacement
- preserve the previous valid certificate if renewal fails
- be associated with the correct managed domain
- support independent domains

Do not break the existing certificate automation.

---

# 13. DEEP HOSTNAMES

Handle:

    a.b.myshop.com

correctly.

If the current certificate does not cover it, CloudOps must determine whether:

- another certificate is required
- Cloudflare edge requirements apply
- the hostname is unsupported

Do not falsely report SSL as active.

---

# 14. PHASE M5 — FILE MANAGER

Implement a complete browser-based File Manager.

This is a first-class CloudOps module.

The purpose is to eliminate the need for:

- FileZilla
- FTP
- SFTP
- SSH
- terminal file operations

for normal hosting operations.

---

# 15. FILE MANAGER UX

The File Manager must feel like a modern hosting file manager.

It should include:

    breadcrumbs
    folders
    files
    search
    sorting
    selection
    context menu
    upload
    download
    create folder
    create file
    rename
    delete
    move
    copy
    archive
    extract

Avoid an old-fashioned cluttered cPanel-like interface.

Use the existing CloudOps UI design system.

---

# 16. FILESYSTEM SECURITY MODEL

The user must only see files belonging to the application they are authorized to manage.

Example:

    /srv/cloudops/apps/myshop/

may be accessible to MyShop.

The same user must not access:

    /srv/cloudops/apps/another-app/

or:

    /etc/
    /root/
    /var/lib/mysql/
    /etc/cloudops/
    CloudForge-owned files

---

# 17. PATH SANDBOXING

Every filesystem request must be normalized and validated.

Reject:

    ../
    ../../
    absolute paths outside the application
    symlink escapes
    mount escapes
    null-byte tricks
    encoded traversal
    archive traversal

Do not rely only on frontend validation.

Validation MUST occur inside the Go agent.

---

# 18. FILESYSTEM CONTRACTS

Create explicit agent contracts.

At minimum:

    filesystem.list
    filesystem.stat
    filesystem.read
    filesystem.write
    filesystem.mkdir
    filesystem.rename
    filesystem.move
    filesystem.copy
    filesystem.delete
    filesystem.upload
    filesystem.download
    filesystem.archive
    filesystem.extract

Add more only where justified.

Every operation must specify:

- request schema
- response schema
- errors
- authorization requirements
- filesystem scope
- audit behavior
- size limits

Document the contracts.

---

# 19. FILE OPERATIONS

Support:

### Files

    Create
    Read
    Edit
    Rename
    Delete
    Download
    Upload
    Copy
    Move

### Directories

    Create
    Rename
    Delete
    Copy
    Move

### Archives

    ZIP
    UNZIP

---

# 20. FILE UPLOADS

Uploads must be browser-based.

The user should be able to:

    Click Upload
    Select files
    Upload
    See progress
    Continue using the panel

Do not load entire large files into Laravel memory.

Use streaming or temporary storage.

Implement:

    max upload size
    max file size
    allowed file types where appropriate
    temporary upload cleanup
    upload timeout handling
    partial upload cleanup

Make limits configurable.

---

# 21. ZIP SECURITY

ZIP extraction must be secure.

Reject:

    ../
    absolute paths
    symlinks escaping the application
    device files
    oversized decompression
    suspicious archive structures

Protect against zip bombs.

Extraction must remain inside the application's allowed root.

---

# 22. FILE OWNERSHIP

Respect the existing per-application Linux user architecture.

Files should be owned by the correct application user.

Do not solve permission problems by:

    chmod 777

Do not make application files root-owned unnecessarily.

---

# 23. FILE EDITOR

Add a browser-based editor for text files.

Features:

    syntax highlighting
    line numbers
    search
    replace
    save
    unsaved changes warning

Support common:

    PHP
    HTML
    CSS
    JS
    JSON
    YAML
    XML
    Markdown
    .env-like text

Set reasonable file-size limits.

Do not open large binaries in the editor.

---

# 24. PROTECTED FILES

Protect:

    .env
    private keys
    credentials
    CloudOps metadata
    deployment metadata
    internal secrets

Do not casually expose secrets through the File Manager.

Environment variables should primarily be managed through:

    Environment

rather than ordinary file editing.

If .env access is technically necessary, apply explicit protection and auditing.

---

# 25. FILE SEARCH

Implement:

    filename search

first.

Optionally later:

    content search

Do not allow unrestricted recursive search across the entire server.

Search must remain application-scoped.

---

# 26. PHASE M6 — APPLICATION IMPORT

Allow a non-technical user to create a website from:

    ZIP upload
    Git repository

Initial supported sources:

    ZIP
    Git

Future:

    GitHub
    GitLab
    Bitbucket

---

# 27. APPLICATION CREATION WIZARD

Create a guided wizard.

Example:

    Create Website

    Name
    Domain
    Application type
    Source
    PHP version
    Database
    Environment
    Workers
    Scheduler

The wizard must explain technical choices in normal language.

---

# 28. APPLICATION TYPE DETECTION

When files are uploaded, detect:

    Laravel
    generic PHP
    static website

Laravel detection can use:

    artisan
    composer.json
    Laravel structure

Do not assume every PHP project is Laravel.

---

# 29. DOCUMENT ROOT DETECTION

For Laravel:

    public/

should be preferred.

For generic PHP:

    public/
    web/
    www/
    repository root

may be candidates.

Do not automatically expose sensitive project files if a safer document root exists.

---

# 30. AUTOMATIC COMPOSER

If composer.json exists:

run Composer as the application user.

Never run Composer as root.

Handle:

    composer install

and existing project configuration.

Do not automatically run arbitrary composer scripts as root.

---

# 31. AUTOMATIC NODE BUILD

If package.json exists, detect the application requirements.

Support controlled:

    npm install
    npm run build

as appropriate.

Do not blindly run arbitrary scripts as root.

Run builds under the application user.

---

# 32. DATABASE AUTOMATION

Provide:

    Create database
    Create database user
    Generate password
    Configure environment
    Test connection

The user should not need phpMyAdmin or MySQL CLI for normal operations.

Preserve the existing database isolation model.

Each application must have only the privileges it needs.

---

# 33. ENVIRONMENT WIZARD

Provide a browser UI for environment variables.

Example:

    APP_NAME
    APP_ENV
    APP_URL
    DB_DATABASE
    DB_USERNAME
    DB_PASSWORD

Sensitive values must be masked.

Never return secrets unnecessarily.

---

# 34. AUTOMATIC APP_KEY

Preserve the existing behavior:

APP_KEY is generated once during application creation.

Never regenerate it automatically during deployment.

---

# 35. AUTOMATIC DEPLOYMENT

The deployment pipeline should remain:

    Lock
      ↓
    Prepare release
      ↓
    Checkout/upload
      ↓
    Link shared files
      ↓
    Composer
      ↓
    npm build if required
      ↓
    Storage link
      ↓
    Migrations if configured
      ↓
    Optimize
      ↓
    Pre-switch health check
      ↓
    Atomic switch
      ↓
    Restart workers
      ↓
    Post-switch health check
      ↓
    Rollback if required
      ↓
    Cleanup
      ↓
    Record result

Do not weaken the existing rollback architecture.

---

# 36. ONE-CLICK DEPLOYMENT FROM FILE MANAGER

After uploading a project ZIP:

detect the application.

If Laravel is detected:

show:

    Laravel application detected.

    Domain:
    [myshop.com]

    PHP:
    [8.3]

    Document root:
    [public]

    Database:
    [Create database]

    Environment:
    [Configure]

    [Deploy]

The user should not need to know what Composer, PHP-FPM, Nginx, or migrations are.

---

# 37. PHASE M7 — HOSTING JOB SYSTEM

Long operations should become jobs.

Examples:

    application.deploy
    application.delete
    file.upload
    file.extract
    certificate.issue
    certificate.renew
    dns.sync
    backup.create
    backup.restore

Each job should have:

    id
    type
    status
    progress
    resource
    started_at
    finished_at
    error
    safe metadata

Do not store secrets in job metadata.

---

# 38. JOB STATES

Use clear states:

    queued
    running
    successful
    failed
    cancelled

Support progress where meaningful.

---

# 39. REAL-TIME UI

The panel should show:

    Uploading
    Extracting
    Installing dependencies
    Configuring website
    Issuing SSL
    Running health check

with progress.

Avoid making the user stare at a blank loading screen.

---

# 40. PHASE M8 — HOSTING DASHBOARD

Create a simplified user-facing dashboard.

For each website:

    Website
    Online

    Domain
    Secure

    Database
    Connected

    SSL
    Active

    Deployment
    Successful

    Workers
    Running

Technical details can be available under:

    Advanced

---

# 41. ERROR UX

Do not expose raw infrastructure errors as the primary message.

Instead of:

    systemctl failed

show:

    Website could not be activated.

    PHP configuration could not be applied.

Then allow:

    View technical details

for administrators.

---

# 42. PHASE M9 — AUDIT LOG

Record important actions.

Examples:

    Domain added
    DNS changed
    Certificate issued
    File uploaded
    File deleted
    File edited
    Database created
    Deployment started
    Deployment completed
    Deployment rolled back
    Environment changed
    Backup restored

Never record secrets.

---

# 43. PHASE M10 — MULTI-TENANT PREPARATION

Even if full multi-user SaaS is not immediately implemented, design the resources so they can later belong to:

    Organization
    Hosting account
    User

The authorization architecture must not assume:

    one user = entire server

Prepare for:

    customer A
    customer B
    customer C

sharing the same hosting platform safely.

---

# 44. APPLICATION ISOLATION

Every application must have:

    own Linux user
    own directory
    own PHP-FPM pool
    own database/user
    own logs
    own deployment state

Application A must never be able to manipulate application B.

---

# 45. DOMAIN ISOLATION

A user managing:

    myshop.com

must not automatically receive access to:

    client.ma

unless authorization explicitly permits it.

---

# 46. BACKUP INTEGRATION

Extend existing backups.

Support:

    Files
    Database
    Environment metadata

Provide:

    Create backup
    List backups
    Restore backup
    Delete backup

Preserve the existing backup validation and checksum behavior.

---

# 47. RESTORE SAFETY

A restore must:

1. Validate backup.
2. Verify application ownership.
3. Create a safety snapshot/backup when appropriate.
4. Restore.
5. Verify.
6. Roll back if validation fails.

Never blindly overwrite production without a recovery path.

---

# 48. FILE MANAGER PERFORMANCE

Do not load huge directories into memory.

Support:

    pagination
    lazy loading
    directory limits

Do not recursively calculate every file size unless requested.

For large directories, use efficient metadata operations.

---

# 49. SECURITY TESTING

Create dedicated tests for:

### Path traversal

    ../
    ../../
    encoded traversal
    absolute paths

### Symlink escape

Application symlink → outside application

must fail.

### ZIP traversal

must fail.

### Cross-application access

must fail.

### Cross-domain access

must fail.

### Secret leakage

must fail.

### Root command injection

must be impossible through contracts.

---

# 50. MULTI-DOMAIN TEST MATRIX

At minimum test:

    abdocloud.com
    myshop.com

with:

    www
    api
    admin

Verify:

- DNS isolation
- certificate isolation
- Nginx isolation
- hostname conflicts
- application binding
- deletion
- SSL renewal
- Cloudflare failures
- unmanaged domain behavior

---

# 51. FILE MANAGER TEST MATRIX

Test:

    create
    read
    edit
    rename
    copy
    move
    delete
    upload
    download
    mkdir
    zip
    unzip

Then:

    traversal
    symlink escape
    ZIP traversal
    cross-app access
    permissions
    large files
    invalid encoding
    binary files
    concurrent operations

---

# 52. NON-TECHNICAL USER ACCEPTANCE TEST

Create a complete end-to-end acceptance test.

Pretend the operator knows nothing about Linux.

Starting with only:

    domain
    ZIP file

the operator must be able to:

1. Add domain.
2. Verify domain.
3. Configure DNS.
4. Create website.
5. Upload ZIP.
6. Detect Laravel.
7. Create database.
8. Configure environment.
9. Deploy.
10. Receive SSL.
11. Open HTTPS website.
12. Open File Manager.
13. Edit a file.
14. Upload an image.
15. Delete an image.
16. Create a folder.
17. Deploy another release.
18. Roll back.
19. View logs.
20. Create a backup.
21. Restore backup.

No SSH.

No FileZilla.

No terminal.

No Cloudflare dashboard.

No phpMyAdmin.

If this cannot be done, the hosting platform is not complete.

---

# 53. DOCUMENTATION

Update:

    README.md
    CLAUDE.md
    architecture documentation
    roadmap
    contracts
    security documentation
    File Manager documentation
    Domain documentation
    Deployment documentation

Create if appropriate:

    docs/MULTI-DOMAIN.md
    docs/FILE-MANAGER.md
    docs/HOSTING-PLATFORM.md
    docs/SECURITY-MODEL.md

Documentation must describe actual implemented behavior, not planned behavior.

---

# 54. ROADMAP

Update the authoritative roadmap.

Do not create competing roadmaps.

Add explicit milestones:

    M4 Multi-Domain
    M5 File Manager
    M6 Application Import
    M7 Hosting Jobs
    M8 Hosting UX
    M9 Audit
    M10 Isolation
    M11 Backup Integration
    M12 Full Hosting Acceptance

Each milestone must have:

    Goal
    Dependencies
    Contracts
    Implementation
    Tests
    Acceptance criteria
    Documentation

---

# 55. CI REQUIREMENTS

All new functionality must be tested in CI.

Do not rely only on manual tests.

At minimum:

    unit tests
    integration tests
    contract tests
    security tests
    panel tests
    agent tests
    end-to-end hosting tests

Keep CI green.

Never knowingly commit broken tests.

---

# 56. COMMIT STRATEGY

Use small logical commits.

Examples:

    feat(domains): add managed domain model
    feat(domains): add multi-zone Cloudflare support
    feat(files): add filesystem contracts
    feat(files): add secure path sandbox
    feat(files): add browser file manager
    feat(upload): add streaming uploads
    feat(import): add ZIP application import
    feat(hosting): add guided application creation
    feat(jobs): add hosting job system
    test(files): add traversal security suite
    test(domains): add multi-domain isolation suite
    docs(hosting): document browser-only hosting model

Do not create one enormous opaque commit.

---

# 57. GIT SAFETY

Never commit:

    tokens
    passwords
    API keys
    private keys
    Cloudflare credentials
    SSH keys
    .env files containing secrets

Before committing, run the existing secret scanning.

Never print secret values.

---

# 58. CLOUDFORGE SAFETY

Do not modify CloudForge code to implement these features unless an existing documented integration explicitly requires it.

Do not modify:

    CloudForge Docker
    Jenkins
    CloudForge firewall
    CloudForge credentials
    CloudForge infrastructure provisioning

CloudOps must remain independently deployable.

---

# 59. VPS SAFETY

The current CloudOps VPS is the intended target.

Do not install:

    Docker
    Jenkins
    Apache

unless explicitly required by the existing architecture.

Do not weaken firewall/security boundaries.

Do not expose the Go agent over TCP.

Keep the Unix socket model.

---

# 60. RESOURCE LIMITS

Respect the existing capacity model.

Applications have limits.

Workers have limits.

Extend capacity accounting for:

    disk
    uploads
    backups
    applications
    databases
    domains

Do not allow a user to exhaust the VPS accidentally through unlimited uploads or archives.

---

# 61. USER EXPERIENCE PRINCIPLE

Every technical action must have a human-readable explanation.

Instead of:

    nginx reload failed

show:

    We couldn't activate your website.

    Your previous version is still online.

    [View details]

Instead of:

    DNS mismatch

show:

    Your domain is not pointing to this hosting server yet.

    Expected:
    51.170.131.166

    Current:
    1.2.3.4

    [Check again]

---

# 62. AUTOMATION PRINCIPLE

If CloudOps can safely automate an operation, do it.

The user should not have to:

    copy IP addresses
    create Nginx configs
    generate SSL certificates
    create PHP-FPM pools
    create MySQL users
    edit .env manually
    restart workers
    configure cron
    use FileZilla
    use SSH

The panel should orchestrate these actions.

---

# 63. DO NOT OVER-AUTOMATE DANGEROUS OPERATIONS

Automation must still have safety gates.

For example:

    Database destructive operation
    Application deletion
    Domain removal
    Backup restoration
    Mass file deletion

must require explicit confirmation.

For destructive operations:

    explain impact
    show affected resource
    provide confirmation
    create recovery point when appropriate

---

# 64. FINAL PRODUCT MODEL

The final conceptual hierarchy should be:

    CloudOps
    │
    ├── Hosting Accounts
    │
    ├── Managed Domains
    │     ├── Hostnames
    │     ├── DNS
    │     └── Certificates
    │
    ├── Applications
    │     ├── Files
    │     ├── Deployments
    │     ├── Environment
    │     ├── Database
    │     ├── Workers
    │     ├── Scheduler
    │     ├── Logs
    │     └── Backups
    │
    └── Jobs / Audit

This should become the foundation of the hosting platform.

---

# 65. DEFINITION OF DONE

The project is NOT considered complete merely because the File Manager exists.

The hosting platform is complete when a non-technical operator can start with:

    Domain
    ZIP file

and finish with:

    Secure HTTPS website online

without:

    SSH
    FTP
    FileZilla
    terminal
    Nginx configuration
    PHP-FPM configuration
    MySQL CLI
    phpMyAdmin
    Cloudflare dashboard

The operator must also be able to maintain the website afterward through CloudOps.

That includes:

    files
    deployments
    domains
    DNS
    SSL
    environment
    database
    workers
    scheduler
    logs
    backups
    restore
    rollback

---

# 66. AUTONOMOUS EXECUTION INSTRUCTIONS

Start by auditing the repository.

Do NOT immediately modify code.

Produce an internal gap analysis:

    Existing
    Missing
    Needs extension
    Needs refactor

Then update the roadmap.

Then begin implementation.

At the end of each milestone:

1. Run tests.
2. Run security checks.
3. Review ownership boundaries.
4. Update documentation.
5. Commit.
6. Push if appropriate.
7. Continue.

Do not stop after the first milestone.

Do not ask the user to manually perform routine development steps.

Do not ask the user to inspect code that you can inspect yourself.

Do not claim a feature is implemented until it has been tested.

Do not claim an end-to-end flow works unless it has actually been verified.

---

# 67. FINAL REPORT

When the complete work is finished, provide a concise final report containing:

## Implemented

List all completed capabilities.

## Existing functionality preserved

List important existing systems that were not broken.

## Security

Explain:

- filesystem sandbox
- application isolation
- domain isolation
- Cloudflare credential separation
- secret protection
- root boundary
- archive security

## Tests

Provide exact results.

Example:

    File Manager: 85/85
    Multi-domain: 62/62
    Security: 41/41
    Hosting E2E: 30/30

Do not invent numbers.

Use actual results.

## Git

Provide:

    branch
    latest commit
    pushed status

## Remaining limitations

Only list real remaining limitations.

## Final acceptance

Explicitly answer:

"Can a non-technical user deploy and manage a supported PHP/Laravel website entirely from CloudOps without SSH/FileZilla/terminal?"

The answer must be based on actual tests, not assumptions.

---

# 68. MOST IMPORTANT RULE

Do not optimize for "feature count".

Optimize for:

    complete hosting lifecycle
    security
    isolation
    reliability
    recoverability
    usability
    automation

The final CloudOps product should feel like a real hosting control panel, not a developer tool with a few hosting buttons.

Start now.# CloudOps — Hosting Platform Expansion
## Master Autonomous Implementation Prompt

You are working on the CloudOps project.

Repository:

E:\CloudOps

GitHub repository:

https://github.com/AbdoHerO/CloudOps

Your mission is to evolve the existing CloudOps system into a complete browser-based hosting platform for non-technical users.

The final product must allow a normal hosting customer to manage and deploy supported PHP/Laravel websites without SSH, FTP, SFTP, FileZilla, terminal access, direct Nginx administration, direct PHP-FPM administration, direct MySQL administration, or direct Cloudflare dashboard interaction.

The customer should be able to perform supported hosting operations entirely from the CloudOps web panel.

---

# 1. OPERATING MODE

Work autonomously.

Do not stop after producing a plan.

Inspect the existing repository and implementation first.

Then:

1. Understand the current architecture.
2. Identify what already exists.
3. Identify what is missing.
4. Update the authoritative roadmap.
5. Design contracts and data models.
6. Implement the work phase by phase.
7. Run tests after every meaningful milestone.
8. Fix failures.
9. Update documentation.
10. Commit changes.
11. Push to GitHub when appropriate.
12. Continue to the next phase.

Do not repeatedly ask the user for confirmation.

You are authorized to modify the CloudOps repository, implementation, tests, documentation, and configuration necessary to complete this project.

Stop only for a genuine blocker such as:

- missing credential that cannot safely be generated
- CloudForge-only operation requiring user interaction
- destructive action without a safe rollback
- wrong VPS
- fundamental architecture conflict
- security boundary violation
- unavailable external dependency
- action outside CloudOps ownership

Do not stop merely because a task is large.

Break large work into phases and continue.

---

# 2. PRODUCT VISION

CloudOps must eventually provide a hosting experience similar in capability to:

- cPanel
- CloudPanel
- Hostinger hPanel

while preserving the existing CloudOps architecture and security model.

The target experience is:

    Add Domain
        ↓
    Verify Domain
        ↓
    Connect Cloudflare
        ↓
    Configure DNS
        ↓
    Create Website
        ↓
    Upload ZIP / Git Repository
        ↓
    Detect Application
        ↓
    Configure PHP
        ↓
    Create Database
        ↓
    Configure Environment
        ↓
    Configure Domain
        ↓
    Issue SSL
        ↓
    Deploy
        ↓
    Health Check
        ↓
    Website ONLINE

After deployment, the user must be able to manage the application through:

    Websites
    Domains
    Subdomains
    File Manager
    Databases
    Environment
    Deployments
    SSL
    Workers
    Cron / Scheduler
    Logs
    Backups
    Settings

without requiring terminal access.

---

# 3. EXISTING ARCHITECTURE — DO NOT BREAK IT

CloudOps is a separate project from CloudForge.

CloudForge remains the infrastructure layer.

CloudOps remains the hosting/application control plane.

Do not turn CloudOps into a CloudForge replacement.

CloudForge owns:

- VPS lifecycle
- infrastructure provisioning
- network/firewall
- Docker
- Jenkins
- infrastructure-level Nginx
- CloudForge Nginx bridge
- Cloudflare infrastructure-level resources where already owned
- infrastructure credentials

CloudOps owns:

- PHP applications
- application users
- application directories
- PHP-FPM
- CloudOps application Nginx configuration
- domains/hostnames assigned to CloudOps applications
- certificates for CloudOps applications
- MySQL application databases
- Git deployments
- Composer
- npm/build steps
- environment variables
- releases
- rollback
- workers
- cron
- logs
- application backups
- browser-based file management

NEVER violate this ownership boundary.

---

# 4. CLOUDOPS SECURITY ARCHITECTURE

Preserve:

    Laravel Panel
          |
          | Unix socket
          v
    Privileged Go Agent
          |
          v
    Allowlisted operations

The Laravel panel is NOT root.

The Go agent is the privileged boundary.

The agent MUST NOT expose arbitrary shell execution.

Never create an API such as:

    execute(command)

Never allow:

    command: "rm -rf ..."

Never allow arbitrary root commands from the panel.

Every privileged operation must be represented by an explicit operation contract.

Examples:

    filesystem.list
    filesystem.read
    filesystem.write
    filesystem.mkdir
    filesystem.rename
    filesystem.move
    filesystem.copy
    filesystem.delete
    filesystem.upload
    filesystem.download
    filesystem.archive
    filesystem.extract

Every operation must:

- validate inputs
- enforce authorization
- enforce application ownership
- enforce filesystem boundaries
- prevent path traversal
- prevent symlink escapes
- produce structured results
- produce safe audit information
- never leak secrets

---

# 5. CURRENT STATE — INSPECT, DO NOT ASSUME

Before implementing anything, inspect the actual repository.

Read:

- CLAUDE.md
- README.md
- docs/
- contracts/
- agent/
- panel/
- scripts/
- existing tests
- CI configuration

Inspect the current implementation of:

- applications
- domains
- hostnames
- DNS
- Cloudflare
- certificates
- Nginx
- PHP-FPM
- deployments
- rollback
- databases
- workers
- scheduler
- backups
- logs
- authentication
- authorization
- agent contracts
- Unix socket communication
- audit logging

Do NOT rebuild features that already exist.

Create a gap analysis before modifying the architecture.

---

# 6. CURRENT HOSTING CAPABILITIES

The existing CloudOps implementation already has substantial hosting functionality.

Preserve and extend it.

Existing capabilities include:

- application provisioning
- per-application Linux user
- application directories
- PHP-FPM pools
- Nginx application configuration
- application domains/hostnames
- MySQL database provisioning
- Git deployment
- Composer
- npm build support
- environment management
- APP_KEY generation
- releases/current
- deployment rollback
- workers
- scheduler
- logs
- backups
- health checks
- application deletion
- capacity limits
- deployment validation
- panel-agent communication
- HTTPS/certificate automation
- Cloudflare integration for the current managed domain

Do not duplicate these capabilities.

Extend their abstractions where necessary.

---

# 7. MAJOR NEW OBJECTIVE

Introduce a generalized hosting platform architecture consisting of:

    Managed Domains
    Hostnames
    Applications
    Files
    Databases
    Deployments
    Certificates
    DNS
    Workers
    Cron
    Backups
    Jobs
    Audit Events

The system must support multiple completely independent domains.

Example:

    abdocloud.com
    myshop.com
    client.ma
    example.fr

Each domain must be independent.

---

# 8. PHASE M4 — MULTIPLE INDEPENDENT DOMAINS

Create a first-class Managed Domain resource.

Conceptually:

    ManagedDomain
        |
        +-- Hostnames
        |
        +-- DNS
        |
        +-- Certificates
        |
        +-- Applications

A domain such as:

    myshop.com

must not be treated as merely a subdomain of:

    abdocloud.com

---

## 8.1 Managed Domain model

Design an appropriate model containing information such as:

    id
    name
    status
    cloudflare_zone_id
    cloudflare_account_id
    verification_status
    nameserver_status
    dns_status
    ssl_status
    created_at
    updated_at

Use the project's existing database conventions.

Do not blindly copy this schema if the existing architecture suggests a better normalized design.

---

## 8.2 Domain states

Support clear states such as:

    pending
    verifying
    active
    dns_error
    cloudflare_error
    ssl_error
    suspended

Use a state machine if appropriate.

---

## 8.3 Domain onboarding

Create a guided:

    Add Domain

flow.

User enters:

    myshop.com

CloudOps should:

1. Validate syntax.
2. Check whether the domain already exists.
3. Check Cloudflare.
4. Detect whether the domain is managed.
5. Verify DNS.
6. Display required DNS changes.
7. Configure DNS when permitted.
8. Prepare SSL.
9. Mark the domain ready.

If the domain is not present in Cloudflare, clearly explain what the user must do.

Do not implement domain purchasing/registrar integration unless the architecture specifically supports it.

Domain registration remains outside CloudOps for this phase.

---

# 9. CLOUDFLARE SECURITY

Never reuse CloudForge's broad Cloudflare credentials.

CloudOps must use its own narrow Cloudflare credentials.

The implementation must:

- scope credentials appropriately
- never log tokens
- never store tokens in Git
- never display tokens
- never send tokens to the browser
- never expose them through APIs
- never place them into job metadata
- never place them into normal logs

Where possible, use the smallest permission scope necessary.

The system must support multiple managed zones without creating a giant unrestricted credential.

---

# 10. DNS MANAGEMENT

For each managed domain, provide DNS visibility.

Display:

    A
    AAAA
    CNAME
    TXT
    MX
    CAA

as appropriate.

The user should be able to see:

    Expected
    Current
    Status

Example:

    @
    Expected: 51.170.131.166
    Current: 51.170.131.166
    Status: Correct

If Cloudflare credentials permit modification, allow safe DNS management.

Do not allow CloudOps to modify DNS zones it does not own.

---

# 11. HOSTNAME / SUBDOMAIN MANAGEMENT

A domain must support multiple hostnames.

Example:

    myshop.com
    www.myshop.com
    api.myshop.com
    admin.myshop.com
    blog.myshop.com

Create a clear relationship:

    Managed Domain
          |
          +-- Hostnames
                  |
                  +-- Application

A hostname may be attached to an application.

Provide:

    Add hostname
    Remove hostname
    Change application
    View DNS status
    View SSL status

Prevent hostname conflicts.

---

# 12. MULTI-DOMAIN SSL

Generalize the existing certificate implementation.

For:

    myshop.com

support:

    myshop.com
    *.myshop.com

when appropriate.

The apex must be explicitly included.

Certificates must:

- be generated automatically
- be stored securely
- be root-readable only where necessary
- never expose private keys to the browser
- renew automatically
- validate with nginx -t before replacement
- preserve the previous valid certificate if renewal fails
- be associated with the correct managed domain
- support independent domains

Do not break the existing certificate automation.

---

# 13. DEEP HOSTNAMES

Handle:

    a.b.myshop.com

correctly.

If the current certificate does not cover it, CloudOps must determine whether:

- another certificate is required
- Cloudflare edge requirements apply
- the hostname is unsupported

Do not falsely report SSL as active.

---

# 14. PHASE M5 — FILE MANAGER

Implement a complete browser-based File Manager.

This is a first-class CloudOps module.

The purpose is to eliminate the need for:

- FileZilla
- FTP
- SFTP
- SSH
- terminal file operations

for normal hosting operations.

---

# 15. FILE MANAGER UX

The File Manager must feel like a modern hosting file manager.

It should include:

    breadcrumbs
    folders
    files
    search
    sorting
    selection
    context menu
    upload
    download
    create folder
    create file
    rename
    delete
    move
    copy
    archive
    extract

Avoid an old-fashioned cluttered cPanel-like interface.

Use the existing CloudOps UI design system.

---

# 16. FILESYSTEM SECURITY MODEL

The user must only see files belonging to the application they are authorized to manage.

Example:

    /srv/cloudops/apps/myshop/

may be accessible to MyShop.

The same user must not access:

    /srv/cloudops/apps/another-app/

or:

    /etc/
    /root/
    /var/lib/mysql/
    /etc/cloudops/
    CloudForge-owned files

---

# 17. PATH SANDBOXING

Every filesystem request must be normalized and validated.

Reject:

    ../
    ../../
    absolute paths outside the application
    symlink escapes
    mount escapes
    null-byte tricks
    encoded traversal
    archive traversal

Do not rely only on frontend validation.

Validation MUST occur inside the Go agent.

---

# 18. FILESYSTEM CONTRACTS

Create explicit agent contracts.

At minimum:

    filesystem.list
    filesystem.stat
    filesystem.read
    filesystem.write
    filesystem.mkdir
    filesystem.rename
    filesystem.move
    filesystem.copy
    filesystem.delete
    filesystem.upload
    filesystem.download
    filesystem.archive
    filesystem.extract

Add more only where justified.

Every operation must specify:

- request schema
- response schema
- errors
- authorization requirements
- filesystem scope
- audit behavior
- size limits

Document the contracts.

---

# 19. FILE OPERATIONS

Support:

### Files

    Create
    Read
    Edit
    Rename
    Delete
    Download
    Upload
    Copy
    Move

### Directories

    Create
    Rename
    Delete
    Copy
    Move

### Archives

    ZIP
    UNZIP

---

# 20. FILE UPLOADS

Uploads must be browser-based.

The user should be able to:

    Click Upload
    Select files
    Upload
    See progress
    Continue using the panel

Do not load entire large files into Laravel memory.

Use streaming or temporary storage.

Implement:

    max upload size
    max file size
    allowed file types where appropriate
    temporary upload cleanup
    upload timeout handling
    partial upload cleanup

Make limits configurable.

---

# 21. ZIP SECURITY

ZIP extraction must be secure.

Reject:

    ../
    absolute paths
    symlinks escaping the application
    device files
    oversized decompression
    suspicious archive structures

Protect against zip bombs.

Extraction must remain inside the application's allowed root.

---

# 22. FILE OWNERSHIP

Respect the existing per-application Linux user architecture.

Files should be owned by the correct application user.

Do not solve permission problems by:

    chmod 777

Do not make application files root-owned unnecessarily.

---

# 23. FILE EDITOR

Add a browser-based editor for text files.

Features:

    syntax highlighting
    line numbers
    search
    replace
    save
    unsaved changes warning

Support common:

    PHP
    HTML
    CSS
    JS
    JSON
    YAML
    XML
    Markdown
    .env-like text

Set reasonable file-size limits.

Do not open large binaries in the editor.

---

# 24. PROTECTED FILES

Protect:

    .env
    private keys
    credentials
    CloudOps metadata
    deployment metadata
    internal secrets

Do not casually expose secrets through the File Manager.

Environment variables should primarily be managed through:

    Environment

rather than ordinary file editing.

If .env access is technically necessary, apply explicit protection and auditing.

---

# 25. FILE SEARCH

Implement:

    filename search

first.

Optionally later:

    content search

Do not allow unrestricted recursive search across the entire server.

Search must remain application-scoped.

---

# 26. PHASE M6 — APPLICATION IMPORT

Allow a non-technical user to create a website from:

    ZIP upload
    Git repository

Initial supported sources:

    ZIP
    Git

Future:

    GitHub
    GitLab
    Bitbucket

---

# 27. APPLICATION CREATION WIZARD

Create a guided wizard.

Example:

    Create Website

    Name
    Domain
    Application type
    Source
    PHP version
    Database
    Environment
    Workers
    Scheduler

The wizard must explain technical choices in normal language.

---

# 28. APPLICATION TYPE DETECTION

When files are uploaded, detect:

    Laravel
    generic PHP
    static website

Laravel detection can use:

    artisan
    composer.json
    Laravel structure

Do not assume every PHP project is Laravel.

---

# 29. DOCUMENT ROOT DETECTION

For Laravel:

    public/

should be preferred.

For generic PHP:

    public/
    web/
    www/
    repository root

may be candidates.

Do not automatically expose sensitive project files if a safer document root exists.

---

# 30. AUTOMATIC COMPOSER

If composer.json exists:

run Composer as the application user.

Never run Composer as root.

Handle:

    composer install

and existing project configuration.

Do not automatically run arbitrary composer scripts as root.

---

# 31. AUTOMATIC NODE BUILD

If package.json exists, detect the application requirements.

Support controlled:

    npm install
    npm run build

as appropriate.

Do not blindly run arbitrary scripts as root.

Run builds under the application user.

---

# 32. DATABASE AUTOMATION

Provide:

    Create database
    Create database user
    Generate password
    Configure environment
    Test connection

The user should not need phpMyAdmin or MySQL CLI for normal operations.

Preserve the existing database isolation model.

Each application must have only the privileges it needs.

---

# 33. ENVIRONMENT WIZARD

Provide a browser UI for environment variables.

Example:

    APP_NAME
    APP_ENV
    APP_URL
    DB_DATABASE
    DB_USERNAME
    DB_PASSWORD

Sensitive values must be masked.

Never return secrets unnecessarily.

---

# 34. AUTOMATIC APP_KEY

Preserve the existing behavior:

APP_KEY is generated once during application creation.

Never regenerate it automatically during deployment.

---

# 35. AUTOMATIC DEPLOYMENT

The deployment pipeline should remain:

    Lock
      ↓
    Prepare release
      ↓
    Checkout/upload
      ↓
    Link shared files
      ↓
    Composer
      ↓
    npm build if required
      ↓
    Storage link
      ↓
    Migrations if configured
      ↓
    Optimize
      ↓
    Pre-switch health check
      ↓
    Atomic switch
      ↓
    Restart workers
      ↓
    Post-switch health check
      ↓
    Rollback if required
      ↓
    Cleanup
      ↓
    Record result

Do not weaken the existing rollback architecture.

---

# 36. ONE-CLICK DEPLOYMENT FROM FILE MANAGER

After uploading a project ZIP:

detect the application.

If Laravel is detected:

show:

    Laravel application detected.

    Domain:
    [myshop.com]

    PHP:
    [8.3]

    Document root:
    [public]

    Database:
    [Create database]

    Environment:
    [Configure]

    [Deploy]

The user should not need to know what Composer, PHP-FPM, Nginx, or migrations are.

---

# 37. PHASE M7 — HOSTING JOB SYSTEM

Long operations should become jobs.

Examples:

    application.deploy
    application.delete
    file.upload
    file.extract
    certificate.issue
    certificate.renew
    dns.sync
    backup.create
    backup.restore

Each job should have:

    id
    type
    status
    progress
    resource
    started_at
    finished_at
    error
    safe metadata

Do not store secrets in job metadata.

---

# 38. JOB STATES

Use clear states:

    queued
    running
    successful
    failed
    cancelled

Support progress where meaningful.

---

# 39. REAL-TIME UI

The panel should show:

    Uploading
    Extracting
    Installing dependencies
    Configuring website
    Issuing SSL
    Running health check

with progress.

Avoid making the user stare at a blank loading screen.

---

# 40. PHASE M8 — HOSTING DASHBOARD

Create a simplified user-facing dashboard.

For each website:

    Website
    Online

    Domain
    Secure

    Database
    Connected

    SSL
    Active

    Deployment
    Successful

    Workers
    Running

Technical details can be available under:

    Advanced

---

# 41. ERROR UX

Do not expose raw infrastructure errors as the primary message.

Instead of:

    systemctl failed

show:

    Website could not be activated.

    PHP configuration could not be applied.

Then allow:

    View technical details

for administrators.

---

# 42. PHASE M9 — AUDIT LOG

Record important actions.

Examples:

    Domain added
    DNS changed
    Certificate issued
    File uploaded
    File deleted
    File edited
    Database created
    Deployment started
    Deployment completed
    Deployment rolled back
    Environment changed
    Backup restored

Never record secrets.

---

# 43. PHASE M10 — MULTI-TENANT PREPARATION

Even if full multi-user SaaS is not immediately implemented, design the resources so they can later belong to:

    Organization
    Hosting account
    User

The authorization architecture must not assume:

    one user = entire server

Prepare for:

    customer A
    customer B
    customer C

sharing the same hosting platform safely.

---

# 44. APPLICATION ISOLATION

Every application must have:

    own Linux user
    own directory
    own PHP-FPM pool
    own database/user
    own logs
    own deployment state

Application A must never be able to manipulate application B.

---

# 45. DOMAIN ISOLATION

A user managing:

    myshop.com

must not automatically receive access to:

    client.ma

unless authorization explicitly permits it.

---

# 46. BACKUP INTEGRATION

Extend existing backups.

Support:

    Files
    Database
    Environment metadata

Provide:

    Create backup
    List backups
    Restore backup
    Delete backup

Preserve the existing backup validation and checksum behavior.

---

# 47. RESTORE SAFETY

A restore must:

1. Validate backup.
2. Verify application ownership.
3. Create a safety snapshot/backup when appropriate.
4. Restore.
5. Verify.
6. Roll back if validation fails.

Never blindly overwrite production without a recovery path.

---

# 48. FILE MANAGER PERFORMANCE

Do not load huge directories into memory.

Support:

    pagination
    lazy loading
    directory limits

Do not recursively calculate every file size unless requested.

For large directories, use efficient metadata operations.

---

# 49. SECURITY TESTING

Create dedicated tests for:

### Path traversal

    ../
    ../../
    encoded traversal
    absolute paths

### Symlink escape

Application symlink → outside application

must fail.

### ZIP traversal

must fail.

### Cross-application access

must fail.

### Cross-domain access

must fail.

### Secret leakage

must fail.

### Root command injection

must be impossible through contracts.

---

# 50. MULTI-DOMAIN TEST MATRIX

At minimum test:

    abdocloud.com
    myshop.com

with:

    www
    api
    admin

Verify:

- DNS isolation
- certificate isolation
- Nginx isolation
- hostname conflicts
- application binding
- deletion
- SSL renewal
- Cloudflare failures
- unmanaged domain behavior

---

# 51. FILE MANAGER TEST MATRIX

Test:

    create
    read
    edit
    rename
    copy
    move
    delete
    upload
    download
    mkdir
    zip
    unzip

Then:

    traversal
    symlink escape
    ZIP traversal
    cross-app access
    permissions
    large files
    invalid encoding
    binary files
    concurrent operations

---

# 52. NON-TECHNICAL USER ACCEPTANCE TEST

Create a complete end-to-end acceptance test.

Pretend the operator knows nothing about Linux.

Starting with only:

    domain
    ZIP file

the operator must be able to:

1. Add domain.
2. Verify domain.
3. Configure DNS.
4. Create website.
5. Upload ZIP.
6. Detect Laravel.
7. Create database.
8. Configure environment.
9. Deploy.
10. Receive SSL.
11. Open HTTPS website.
12. Open File Manager.
13. Edit a file.
14. Upload an image.
15. Delete an image.
16. Create a folder.
17. Deploy another release.
18. Roll back.
19. View logs.
20. Create a backup.
21. Restore backup.

No SSH.

No FileZilla.

No terminal.

No Cloudflare dashboard.

No phpMyAdmin.

If this cannot be done, the hosting platform is not complete.

---

# 53. DOCUMENTATION

Update:

    README.md
    CLAUDE.md
    architecture documentation
    roadmap
    contracts
    security documentation
    File Manager documentation
    Domain documentation
    Deployment documentation

Create if appropriate:

    docs/MULTI-DOMAIN.md
    docs/FILE-MANAGER.md
    docs/HOSTING-PLATFORM.md
    docs/SECURITY-MODEL.md

Documentation must describe actual implemented behavior, not planned behavior.

---

# 54. ROADMAP

Update the authoritative roadmap.

Do not create competing roadmaps.

Add explicit milestones:

    M4 Multi-Domain
    M5 File Manager
    M6 Application Import
    M7 Hosting Jobs
    M8 Hosting UX
    M9 Audit
    M10 Isolation
    M11 Backup Integration
    M12 Full Hosting Acceptance

Each milestone must have:

    Goal
    Dependencies
    Contracts
    Implementation
    Tests
    Acceptance criteria
    Documentation

---

# 55. CI REQUIREMENTS

All new functionality must be tested in CI.

Do not rely only on manual tests.

At minimum:

    unit tests
    integration tests
    contract tests
    security tests
    panel tests
    agent tests
    end-to-end hosting tests

Keep CI green.

Never knowingly commit broken tests.

---

# 56. COMMIT STRATEGY

Use small logical commits.

Examples:

    feat(domains): add managed domain model
    feat(domains): add multi-zone Cloudflare support
    feat(files): add filesystem contracts
    feat(files): add secure path sandbox
    feat(files): add browser file manager
    feat(upload): add streaming uploads
    feat(import): add ZIP application import
    feat(hosting): add guided application creation
    feat(jobs): add hosting job system
    test(files): add traversal security suite
    test(domains): add multi-domain isolation suite
    docs(hosting): document browser-only hosting model

Do not create one enormous opaque commit.

---

# 57. GIT SAFETY

Never commit:

    tokens
    passwords
    API keys
    private keys
    Cloudflare credentials
    SSH keys
    .env files containing secrets

Before committing, run the existing secret scanning.

Never print secret values.

---

# 58. CLOUDFORGE SAFETY

Do not modify CloudForge code to implement these features unless an existing documented integration explicitly requires it.

Do not modify:

    CloudForge Docker
    Jenkins
    CloudForge firewall
    CloudForge credentials
    CloudForge infrastructure provisioning

CloudOps must remain independently deployable.

---

# 59. VPS SAFETY

The current CloudOps VPS is the intended target.

Do not install:

    Docker
    Jenkins
    Apache

unless explicitly required by the existing architecture.

Do not weaken firewall/security boundaries.

Do not expose the Go agent over TCP.

Keep the Unix socket model.

---

# 60. RESOURCE LIMITS

Respect the existing capacity model.

Applications have limits.

Workers have limits.

Extend capacity accounting for:

    disk
    uploads
    backups
    applications
    databases
    domains

Do not allow a user to exhaust the VPS accidentally through unlimited uploads or archives.

---

# 61. USER EXPERIENCE PRINCIPLE

Every technical action must have a human-readable explanation.

Instead of:

    nginx reload failed

show:

    We couldn't activate your website.

    Your previous version is still online.

    [View details]

Instead of:

    DNS mismatch

show:

    Your domain is not pointing to this hosting server yet.

    Expected:
    51.170.131.166

    Current:
    1.2.3.4

    [Check again]

---

# 62. AUTOMATION PRINCIPLE

If CloudOps can safely automate an operation, do it.

The user should not have to:

    copy IP addresses
    create Nginx configs
    generate SSL certificates
    create PHP-FPM pools
    create MySQL users
    edit .env manually
    restart workers
    configure cron
    use FileZilla
    use SSH

The panel should orchestrate these actions.

---

# 63. DO NOT OVER-AUTOMATE DANGEROUS OPERATIONS

Automation must still have safety gates.

For example:

    Database destructive operation
    Application deletion
    Domain removal
    Backup restoration
    Mass file deletion

must require explicit confirmation.

For destructive operations:

    explain impact
    show affected resource
    provide confirmation
    create recovery point when appropriate

---

# 64. FINAL PRODUCT MODEL

The final conceptual hierarchy should be:

    CloudOps
    │
    ├── Hosting Accounts
    │
    ├── Managed Domains
    │     ├── Hostnames
    │     ├── DNS
    │     └── Certificates
    │
    ├── Applications
    │     ├── Files
    │     ├── Deployments
    │     ├── Environment
    │     ├── Database
    │     ├── Workers
    │     ├── Scheduler
    │     ├── Logs
    │     └── Backups
    │
    └── Jobs / Audit

This should become the foundation of the hosting platform.

---

# 65. DEFINITION OF DONE

The project is NOT considered complete merely because the File Manager exists.

The hosting platform is complete when a non-technical operator can start with:

    Domain
    ZIP file

and finish with:

    Secure HTTPS website online

without:

    SSH
    FTP
    FileZilla
    terminal
    Nginx configuration
    PHP-FPM configuration
    MySQL CLI
    phpMyAdmin
    Cloudflare dashboard

The operator must also be able to maintain the website afterward through CloudOps.

That includes:

    files
    deployments
    domains
    DNS
    SSL
    environment
    database
    workers
    scheduler
    logs
    backups
    restore
    rollback

---

# 66. AUTONOMOUS EXECUTION INSTRUCTIONS

Start by auditing the repository.

Do NOT immediately modify code.

Produce an internal gap analysis:

    Existing
    Missing
    Needs extension
    Needs refactor

Then update the roadmap.

Then begin implementation.

At the end of each milestone:

1. Run tests.
2. Run security checks.
3. Review ownership boundaries.
4. Update documentation.
5. Commit.
6. Push if appropriate.
7. Continue.

Do not stop after the first milestone.

Do not ask the user to manually perform routine development steps.

Do not ask the user to inspect code that you can inspect yourself.

Do not claim a feature is implemented until it has been tested.

Do not claim an end-to-end flow works unless it has actually been verified.

---

# 67. FINAL REPORT

When the complete work is finished, provide a concise final report containing:

## Implemented

List all completed capabilities.

## Existing functionality preserved

List important existing systems that were not broken.

## Security

Explain:

- filesystem sandbox
- application isolation
- domain isolation
- Cloudflare credential separation
- secret protection
- root boundary
- archive security

## Tests

Provide exact results.

Example:

    File Manager: 85/85
    Multi-domain: 62/62
    Security: 41/41
    Hosting E2E: 30/30

Do not invent numbers.

Use actual results.

## Git

Provide:

    branch
    latest commit
    pushed status

## Remaining limitations

Only list real remaining limitations.

## Final acceptance

Explicitly answer:

"Can a non-technical user deploy and manage a supported PHP/Laravel website entirely from CloudOps without SSH/FileZilla/terminal?"

The answer must be based on actual tests, not assumptions.

---

# 68. MOST IMPORTANT RULE

Do not optimize for "feature count".

Optimize for:

    complete hosting lifecycle
    security
    isolation
    reliability
    recoverability
    usability
    automation

The final CloudOps product should feel like a real hosting control panel, not a developer tool with a few hosting buttons.

Start now.