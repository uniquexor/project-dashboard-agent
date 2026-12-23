#!/bin/bash
set -euo pipefail
export WORKFLOW=${1:-"$(realpath "$(dirname "$0")/../bin/agent/SiteWorkflow.php")"}
temp=$(mktemp -d)
trap 'rm -rf -- "$temp"' EXIT
cd "$temp"
mkdir -p home/.npm/_cacache home/.cache/composer tools
export HOME="$temp/home" PATH="$temp/tools:$PATH"
git init -q -b main source
echo '{}' > source/agent-workflows.json
git -C source add .
git -C source -c user.email=test@example.org -c user.name=test commit -qm base
git clone -q source live
cat > tools/npm <<'SH'
#!/bin/bash
set -eu
test "$PWD" = /
test "$*" = "cache clean --force --cache=$HOME/.npm"
echo npm >> "$HOME/calls"
SH
cat > tools/composer <<'SH'
#!/bin/bash
set -eu
test "$PWD" = /
test "$COMPOSER_CACHE_DIR" = "$HOME/.cache/composer"
test "$*" = "clear-cache --no-plugins --no-scripts --no-interaction"
echo composer >> "$HOME/calls"
SH
chmod +x tools/*
cd live
php <<'PHP'
<?php
require getenv( 'WORKFLOW' );
$policy = [
    'repo' => realpath( '../source' ), 'branch' => 'main', 'vcs' => 'git',
    'workflows' => [ 'deploy' ], 'allow' => [ 'checkout', 'composer', 'npm', 'report' ],
];
$site = new SiteWorkflow( $policy );
$rev = trim( shell_exec( 'git rev-parse HEAD' ) );
$task = $policy + [
    'workflow' => 'deploy', 'locks' => [], 'base' => $rev, 'revision' => $rev, 'optional_report' => true, 'choices' => true,
];
$progress = static function () {};
$inspect = [ 'stage' => 'inspecting' ];
$default = $site->execute( $task + $inspect, $progress );
if ( isset( $default['options']['packageCache'] ) ) throw new Exception( 'Unexpected default cleanup' );
$task['package_cache'] = true;
$plan = $site->execute( $task + $inspect, $progress );
if ( $plan['options']['packageCache']['enabled'] !== false || $plan['steps'] !== [ 'checkout' ] ) {
    throw new Exception( 'Cleanup must be off by default' );
}
$deploy = [ 'stage' => 'deploying', 'from' => $rev, 'steps' => [ 'checkout', 'packageCache' ], 'selection' => [ 'packageCache' ] ];
if ( is_file( '../home/calls' ) ) throw new Exception( 'Cleanup during inspection' );
$site->execute( $task + $deploy, $progress );
if ( file_get_contents( '../home/calls' ) !== "npm\ncomposer\n" ) throw new Exception( 'Expected both tools' );
echo "Package cache workflow OK\n";
PHP
