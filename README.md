# Project Dashboard Agent

The Linux per-user agent handles project deployment and reporting. Originally extracted from project-dashboard (ba30104). The project reporter and dependency update agent are separate components.

Since 1.1.0 the agent deploys without ProjectBuilder when dependencies stay unchanged. It continues auto-approved deployments immediately after rechecking revision and local files. Polling intervals range from one second while busy to four seconds when idle.

## Installation

Clone the repository as administrator. Keep configuration and private keys outside it.

```sh
git clone https://github.com/uniquexor/project-dashboard-agent.git /opt/project-dashboard-agent
install -d -m755 /opt/project-dashboard
ln -s /opt/project-dashboard-agent/bin/agent /opt/project-dashboard/agent
```

Use the [systemd template](bin/agent/project-dashboard@.service) for new services. Verify the PHP path. Older servers may symlink /opt/project-dashboard/agent to /opt/project-dashboard-agent/bin/agent. PHP also uses bin/report-worker.php from that repository.

## Updates

Version 1.0.0 reports protocol and capabilities. With Server Updater 1.0.0+ run `bash /opt/project-dashboard-server-updater/manage.sh agent` once as root after initial user pairing. Then use **Components** and **History and progress**. Managed versions use `/opt/project-dashboard-releases/agent/current`. The previous copy remains available for recovery.

### Manual updates for unmanaged installations only

Update code and restart each worker service while idle. Replace demo with the username.

```sh
cd /opt/project-dashboard-agent
git pull --ff-only
php tests/site-workflow.php
systemctl restart project-dashboard@demo
systemctl is-active project-dashboard@demo
```

## Manual package cache clearing

When selected in the dashboard, the worker runs `npm cache clean --force` and `composer clear-cache` after deployment steps and before reporting. Standard caches under the user home directory (`.npm` and `.cache/composer`) are shared across projects. Both `npm` and `composer` permissions are required. This action is unavailable in `agent-workflows.json`. It leaves `node_modules`, `vendor`, Yii cache and `www/assets` untouched.

## User configuration

Use Linux, PHP CLI with curl and proc_open, GNU timeout and Git or SVN. Give each non-root user its own configuration outside the web root (root and user group, 0640) and private key directory (user, 0700). Generate a separate token with `openssl rand -hex 32` for each user. Never reuse reporter keys.

```json
{
    "dashboard": "https://dashboard.example",
    "username": "demo",
    "token": "<64 hex>",
    "root": "/home/demo",
    "keys": "/var/lib/project-dashboard/demo",
    "workflows": ["deploy", "update", "combined"],
    "allow": ["checkout", "composer", "npm", "report"],
    "projects": {
        "23": { "params": true, "allow": ["checkout", "composer", "npm", "build", "migrations", "report"], "defaults": { "build": true } }
    }
}
```

As the selected user run `php /opt/project-dashboard/agent/account.php /etc/project-dashboard/demo.json pair`. On the server card add the same OS username, base directory and returned SHA-256. Start `project-dashboard@demo.service` using the template or run every minute via cron without `serve`. One service handles all projects for that user. pcntl allows separate long-running jobs.

Use a real project directory within scope containing yii, vendor and working reporter/send. The reporter project ID is checked. Use `params` for Yii config/params.php. Repository and branch default to the local Git or SVN copy. Pin `repo` and `branch` in server project settings if needed. A GitHub read key is generated under the user home directory. For existing credentials use `identity` (path with adjacent .pub) or `existingAccess`. Verify GitHub SSH host keys and add to known_hosts or specify `knownHosts`.

### Linux deployment permissions

The administrator command requires Python 3.6+, runuser and Linux acl tools. Use /opt/project-dashboard/agent/permissions.py from the agent repository. Root must own the script and parent directories with writes disabled for other users. Workers need no sudo access.

After adding a project copy the command from **Deployment → Deployment permissions (ACL)**. Verify the OS user and absolute project path. Run as root only while the project is idle and files are unchanged. The user must own the project directory.

```sh
python3 -I /opt/project-dashboard-agent/bin/agent/permissions.py demo '/home/demo/web'
```

Before each batch the command records permissions in before.acl in the indicated directory. A failure may leave earlier batches applied. Review paths before restoring a verified backup with `setfacl -P --restore`.

Permissions cover lockfiles, vendor, node_modules, assets/vue/dist, www/vue/dist, parents of Git-tracked files and Git working metadata. The script skips symlinks, multiply linked files, .env files and Git hooks.

Check project root group and PHP process membership first. A group with read and traversal rights and an ID distinct from zero and the owner’s primary group becomes the shared read group. Otherwise only deployment user ACLs are prepared and group checks are skipped.

For shared access the script prepares vendor, assets/vue/dist and www/vue/dist. Missing outputs with existing parents are created as project owner. Files receive group read access. Directories also receive traversal, setgid and inherited ACLs. A named inherited group entry preserves access if setgid is lost. Rerun setup on older projects missing this entry. Restoring before.acl leaves new directories in place.

After Git fast-forward and lockfile restoration the worker runs `permissions.py --git` as the project user. With a shared group it checks changed or new application files, their directories and restored lockfiles. It grants missing group read and directory traversal without widening access for unrelated file groups. Hidden paths, private directories, symlinks and types outside `application_file` are skipped. Keep secrets out of tracked application files. A conflicting ACL mask stops deployment and leaves Git changes in place. Update SiteWorkflow.php and permissions.py together.

During planning and before revision changes, `permissions.py --preflight` checks planned Composer and build outputs. For shared groups it checks read access and inheritance on vendor and existing Vue dist directories without traversing trees. If neither dist exists, it checks known paths with existing parents. Update SiteWorkflow.php, SiteClient.php and permissions.py together.

Step durations include communication between start messages. Offline logs preserve durations. Report time runs from deployment confirmation to final dashboard status.

For outputs inheriting a shared group with read and traversal access, Composer and build temporarily use umask 0027. Afterwards the user runs permissions.py with `--check composer` or `--check build`. Checks evaluate ACLs and masks without changing permissions or verifying PHP process membership. Failure stops deployment and leaves prior changes in place. Review permissions and repeat ACL setup if necessary.

### Reports

The dashboard requests nightly reports between 03:00 and 04:00 dashboard time and after dependency installation. Verify connectivity before removing matching reporter/send cron jobs and disabling individual dashboard-site and dashboard-refresh services. Retain any local reporter queue worker and inventory/check for registry checks. Server inventory runs separately once per server.

### Project deployment settings

An optional `agent-workflows.json` in the target revision root fully replaces server project `defaults`. All fields are optional.

```json
{
    "build": { "onChange": ["assets/vue/**", "vite.config.js", "package.json", "package-lock.json"] },
    "migrations": true,
    "cache": { "auto": false },
    "services": [
        { "name": "example-queue.service", "label": "Job queue", "onChange": ["**/*.php", "composer.lock"] },
        { "name": "example-worker.service" }
    ]
}
```

`true` includes a step in every eligible plan. `false` disables it. `{"auto":false}` allows manual selection only. `onChange` matches any relative Git or SVN path including deletions, planned and restored lockfiles. `*` and `?` match within a path component. A standalone `**` matches zero or more directories. Allow up to 64 patterns per action. Include lockfiles for package migrations or keep `true`.

List up to 16 explicit .service names. Without `onChange`, changes or package installation trigger restarts during deployment. Dependency-only updates skip restarts. Order is revision, required packages, build, migrations, Yii cache, services in declared order and version report after package installation. Per-user agents report installed revision actions with status. Individual and batch selections are saved at launch and applied to the target revision without further approval. A missing selected service stops the job before package commits. Unfinished conditional steps return in the next plan. Retry manually disabled automation yourself.

#### Approved deployment commands

Dashboard migration m261228_140000_deployment_actions and account agent 1.2.0 are required.
Apply the migration, update the Dashboard UI and API, then update the account agent.
Keep ActionBundle.php alongside SiteWorkflow.php. No builder change is required.

A Git project with a managed account may add this field to its root agent-workflows.json.

```json
{
    "actions": [{
        "id": "publish",
        "label": "Publish files",
        "command": ["/bin/sh", "deploy/publish.sh"],
        "timeout": 90,
        "watch": ["deploy/publish.sh", "deploy/input.txt"],
        "onChange": ["deploy/**"]
    }]
}
```

Deploy and combined jobs inspect up to 16 actions. Dependency-only updates skip them.
The executable must be an absolute path in /bin or /usr/bin. Arguments are passed directly.
The working directory and HOME are a temporary directory containing only the watched Git blobs.
List all scripts and inputs explicitly. Use UTF-8 files of at most 64 KiB each, 32 paths per command
and 192 KiB total encoded snapshots. Keep credentials outside Git. The project account runs
approved commands with its ordinary OS privileges. This directory is not a sandbox.
Review external programs, absolute paths and network dependencies separately.

The server card shows pending approvals after inspection. Open Deployment commands to compare
files and approve or revoke a command. An unapproved selected command fails the job before checkout.
Run a new deployment after approval. Changes to argv, timeout, watched paths or contents, repository,
branch or deployment identity require approval. Labels and triggers do not affect approval.
Omitting onChange runs the command on every deployment. Use a timeout from 1 to 600 seconds.
Selected commands require online verification before checkout and a single-use receipt before execution.
DASHBOARD_RECEIPT contains a JSON message and detached Ed25519 signature valid for 120 seconds.
A remote installer must pin the Dashboard public key, check purpose, target and file hashes,
and reject repeated jobs. Approved commands run after services and before reporting.

#### Enable service restarts once per server

Update the dashboard and idle per-user agents via Git first. Root must own worker code, parent directories and systemd files with writes disabled for others. Use a separate `/opt/project-dashboard-agent` repository. Run as administrator after `git pull --ff-only`.

```sh
cd /opt/project-dashboard-agent
install -m 0644 bin/agent/project-dashboard-restart.socket bin/agent/project-dashboard-restart@.service /etc/systemd/system/
systemctl daemon-reload
systemctl enable --now project-dashboard-restart.socket
systemctl restart project-dashboard@demo
```

Replace demo with your user. Restart the service for each user after upgrades. The socket is optional for deployments without service restarts. Disable with `systemctl disable --now project-dashboard-restart.socket`. Retain `NoNewPrivileges=yes`.

The local socket identifies the user via Linux SO_PEERCRED and reads root-controlled `/etc/project-dashboard/<account>.json`. All selected services are checked before revision changes. Before each restart the helper gets one-time HTTPS authorization for the current approved step, checking project ID, server, user, path, job and service. Even offline deployment requires dashboard connectivity here. Failure stops deployment without reverting earlier changes.

Require exact user-owned `WorkingDirectory` and `User` matching that user or www-data. Load `/etc/systemd/system/<name>.service` directly without drop-ins, symlinks, RootDirectory or RootImage. Root services, aliases and templates are forbidden. Check is-active after restart. Dedicate a directory per project. Projects sharing a Linux user lack isolation. Administrators must inspect unit privileges and dependencies.

#### Defaults and checks

Deployments with or without dependency updates run migrations by default when `allow` contains `migrations`. No extra file is needed. Without permission migrations are skipped unless explicitly enabled with `"migrations": true`, which rejects the plan.

Disable with `{"migrations":false}` in `agent-workflows.json` or set `defaults.migrations` to `false` when the file is absent. Cache clearing (`cache`) defaults to off.

Before approval and deployment Git checks index and working tree. Unrelated changes remain. Conflicts with target files, unresolved merges, modified tracked agent-workflows.json, affected manifests and protected paths block deployment. Only fast-forward is allowed. No automatic stash. Errors list relative paths. Review custom build scripts for other local inputs. SVN checks remain strict.

Compare working and target Git or SVN revisions. Composer watches composer.json and composer.lock. npm watches root package.json, package-lock.json, npm-shrinkwrap.json and .npmrc. Planned and restored lockfiles count. Missing vendor/composer/installed.json or node_modules triggers installation. Before revision changes the worker creates pending-composer or pending-npm directories in private project backups. Each successful step removes its marker so retries address unfinished work.

Without a build rule all three workflows run npm run build when the target package.json defines nonempty scripts.build, even if npm ci is skipped. Disable with `{"build":false}` in agent-workflows.json. Explicit builds without scripts fail planning. Required builds need local build permission in allow before revision changes.

Local permissions are verified before approval and deployment. Tracked manifests and lockfiles determine Composer and npm use. Composer plugins and scripts and npm install scripts are disabled. Build runs npm run build, migrations run noninteractive Yii migrate and cache runs Yii cache/flush-all. Simple updates skip migrations. Unknown fields and command lines are rejected. Approve only trusted revisions because build and Yii execute repository code. Keep root and Docker access away from websites.

### Offline deployment

Provide a private writable directory outside the project. Unconfirmed progress and final results stay in `$HOME/.project-dashboard-progress/`. The worker for this user resends on reconnect. Standalone `site.php` retries at next startup. Stored messages never replay commands. Two hours without acknowledgment requires manual review of uncertain status.

Review existing projects with `migrations` in `allow` before deploying because migrations now default to enabled for them.

### Restore local lockfiles

Ensure worker `HOME` is writable and outside the public directory.

When enabled, the worker sends SHA-256 hashes of modified files for planning. Before Git merge it backs up and restores only required `composer.lock` and `package-lock.json` files from the current server revision. Deleted, staged or subsequently changed files block deployment. Backup failure prevents restoration. Planned `composer install` and `npm ci` run after merge even at the same revision.

Backups live in `$HOME/.project-dashboard-locks/<SHA-256>`. Run `printf %s "$(pwd -P)" | sha256sum` in the project root to identify the directory. Each file retains five latest copies with UTC timestamps and original Git revisions. Progress shows planned and confirmed restores.

Deployment modifies the existing working copy. Back up before migrations. Failure stops execution without automatic rollback. Check the server and repository after uncertain results. Agent 1.2.1 remembers a selected version report once Composer or npm succeeds. If a later step fails, the next automatic deployment plan includes the report even when no packages need installation. Explicitly skipping the retry leaves it pending. A successful reporter/send through the account agent clears the marker, including manual and nightly requests. For deployments interrupted before upgrading, run Refresh version report once.
