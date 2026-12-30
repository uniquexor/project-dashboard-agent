#!/bin/bash
set -euo pipefail
export WORKFLOW=${1:-"$(realpath "$(dirname "$0")/../bin/agent/SiteWorkflow.php")"}
temp=$(mktemp -d)
trap 'rm -rf -- "$temp"' EXIT
cd "$temp"
mkdir home
export HOME="$temp/home"
git init -q -b main source
cd source
git config user.email test@example.org
git config user.name test
for f in composer.json package.json package-lock.json agent-workflows.json; do echo '{}' >"$f"; done
echo '{"packages":[]}' >composer.lock
echo base >local.php
echo base >'another file.php'
echo base >'café menu.php'
git add .
git commit -qm base
cd ..
git clone -q source live
cd source
echo '{"packages":[],"new":1}' >composer.lock
git commit -qam update
cd ../live
mkdir -p ../tools vendor/composer node_modules
cp composer.lock vendor/composer/installed.json
for tool in composer npm; do
    printf '#!/bin/sh\necho "$0 $1" >>../installs\n' >"../tools/$tool"
    chmod +x "../tools/$tool"
done
export PATH="$PWD/../tools:$PATH"
echo staged >local.php
git add local.php
echo unstaged >>local.php
echo local >'another file.php'
echo local >untracked
git config merge.autoStash true
php <<'PHP'
<?php
require getenv( 'WORKFLOW' );
$policy = [
    'repo' => realpath( '../source' ), 'branch' => 'main', 'vcs' => 'git',
    'workflows' => [ 'update', 'deploy', 'combined' ], 'allow' => [ 'checkout', 'composer', 'npm', 'report' ],
];
$site = new SiteWorkflow( $policy );
$task = $policy + [
    'workflow' => 'update', 'optional_report' => true, 'locks' => [ 'composer.lock' ], 'base' => trim( shell_exec( 'git rev-parse HEAD' ) ),
    'revision' => trim( shell_exec( 'git -C ../source rev-parse HEAD' ) ), 'stage' => 'inspecting',
];
$stop = static fn() => throw new Exception( 'Unexpected checkout' );
$blocked = static function ( $task, $file ) use ( $site, $stop ) {
    try {
        $site->execute( $task, $stop );
        throw new Exception( "Not blocked: $file" );
    } catch ( RuntimeException $e ) {
        if ( !str_contains( $e->getMessage(), $file ) || strlen( $e->getMessage() ) > 240 ) {
            throw $e;
        }
    }
};
$prepared = $site->execute( $task, $stop );
if ( $prepared['steps'] !== [ 'checkout', 'composer', 'report' ] ) {
    throw new Exception( 'Only the changed Composer lock requires installation' );
}
$deploy = [ 'stage' => 'deploying' ] + $task + $prepared;
foreach ( [ 'composer.json', 'composer.lock', 'package.json', 'package-lock.json', 'agent-workflows.json' ] as $file ) {
    $old = file_get_contents( $file );
    file_put_contents( $file, 'local' );
    $blocked( $task, $file );
    $blocked( $deploy, $file );
    file_put_contents( $file, $old );
}
$before = shell_exec( 'git status --porcelain' );
$enabled = [ 'restore_lock_files' => true ] + $task;
file_put_contents( 'composer.lock', 'local composer' );
file_put_contents( 'package-lock.json', 'local npm' );
shell_exec( 'git add composer.lock' );
$blocked( $enabled, 'composer.lock' );
shell_exec( 'git restore --staged composer.lock' );
file_put_contents( 'package.json', 'local' );
$blocked( $enabled, 'package.json' );
shell_exec( 'git restore package.json' );
$prepared = $site->execute( $enabled, $stop );
if ( count( $prepared['restore'] ) !== 2 || file_get_contents( 'composer.lock' ) !== 'local composer' ) {
    throw new Exception( 'Inspection must only plan the restore' );
}
$deploy = [ 'stage' => 'deploying' ] + $enabled + $prepared;
$blocked( [ 'restore_lock_files' => false ] + $deploy, 'composer.lock' );
file_put_contents( 'composer.lock', 'later' );
try {
    $site->execute( $deploy, $stop );
    throw new Exception( 'Changed file accepted' );
} catch ( RuntimeException $error ) {
    if ( file_get_contents( 'composer.lock' ) !== 'later' ) throw $error;
}
file_put_contents( 'composer.lock', 'local composer' );
$dir = getenv( 'HOME' ) . '/.project-dashboard-locks';
symlink( getcwd(), $dir );
try {
    $site->execute( $deploy, static function () {} );
    throw new Exception( 'Unsafe backup accepted' );
} catch ( RuntimeException $error ) {
    if ( file_get_contents( 'composer.lock' ) !== 'local composer' || file_get_contents( 'package-lock.json' ) !== 'local npm' ) throw $error;
}
unlink( $dir );
$notified = false;
$site->execute( $deploy, static function ( $step, $restored = false ) use ( &$notified ) {
    $notified = $notified || ( $step === 'checkout' && $restored );
} );
$backups = $dir . '/' . hash( 'sha256', getcwd() );
if ( !$notified || file_get_contents( glob( "$backups/*-composer.lock" )[0] ) !== 'local composer'
    || file_get_contents( glob( "$backups/*-package-lock.json" )[0] ) !== 'local npm'
    || !str_contains( file_get_contents( '../installs' ), 'composer install' )
    || !str_contains( file_get_contents( '../installs' ), 'npm ci' ) ) {
    throw new Exception( 'Restore, backup or install missing' );
}
if ( $before !== shell_exec( 'git status --porcelain' ) || shell_exec( 'git show :local.php' ) !== "staged\n"
    || file_get_contents( 'local.php' ) !== "staged\nunstaged\n" || trim( shell_exec( 'git rev-parse HEAD' ) ) !== $task['revision'] ) {
    throw new Exception( 'Checkout changed local state or failed to advance HEAD' );
}
$same = [ 'base' => $task['revision'], 'locks' => [], 'workflow' => 'deploy' ] + $enabled;
for ( $i = 1; $i <= 6; $i++ ) {
    file_put_contents( 'package-lock.json', "copy $i" );
    $prepared = $site->execute( $same, $stop );
    if ( $prepared['steps'] !== [ 'checkout', 'npm', 'report' ] ) {
        throw new Exception( 'Restoring the npm lock must only reinstall npm' );
    }
    $site->execute( [ 'stage' => 'deploying' ] + $same + $prepared, static function () {} );
}
if ( array_map( 'file_get_contents', glob( "$backups/*-package-lock.json" ) ) !== [ 'copy 2', 'copy 3', 'copy 4', 'copy 5', 'copy 6' ]
    || count( glob( "$backups/*-composer.lock" ) ) !== 1 || count( file( '../installs' ) ) !== 8 ) {
    throw new Exception( 'Expected five copies per file and installs even at the same revision' );
}
$checkPlan = static function ( array $task, array $steps ) use ( $site, $stop ) {
    $prepared = $site->execute( $task, $stop );
    if ( $prepared['steps'] !== $steps ) {
        throw new Exception( 'Unexpected deployment plan: ' . implode( ',', $prepared['steps'] ) );
    }
    return [ 'stage' => 'deploying' ] + $task + $prepared;
};
$checkPlan( $same, [ 'checkout', 'report' ] );
$site->confirmReport();
$checkPlan( $same, [ 'checkout' ] );
$checkPlan( [ 'workflow' => 'combined', 'locks' => [ 'package-lock.json' ] ] + $same, [ 'checkout', 'npm', 'report' ] );
$checkPlan( [ 'workflow' => 'update', 'locks' => [ 'composer.lock' ] ] + $same, [ 'checkout', 'composer', 'report' ] );
shell_exec( "cd ../source && echo incoming >'café menu.php' && echo incoming >untracked && git add . && git commit -qm deploy" );
$task['base'] = $task['revision'] = trim( shell_exec( 'git -C ../source rev-parse HEAD' ) );
$task['workflow'] = 'deploy';
$task['locks'] = [];
$blocked( $task, 'untracked' );
unlink( 'untracked' );
file_put_contents( 'café menu.php', 'local' );
shell_exec( "git add 'café menu.php'" );
$blocked( $task, 'café menu.php' );
echo "Local change checks OK\n";
PHP
