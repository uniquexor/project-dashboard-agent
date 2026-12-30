#!/bin/bash
# Real Git fast-forwards and stubbed package managers. No production build or DB changes.
set -euo pipefail
export WORKFLOW=${1:-"$(realpath "$(dirname "$0")/../bin/agent/SiteWorkflow.php")"}
temp=$(mktemp -d)
trap 'rm -rf -- "$temp"' EXIT
cd "$temp"
mkdir home tools
export HOME="$temp/home" PATH="$temp/tools:$PATH"
git init -q -b main source
cd source
git config user.name test
git config user.email test@example.org
echo '{}' >composer.json
echo '{"packages":[]}' >composer.lock
echo '{"scripts":{"build":"test"}}' >package.json
echo '{}' >package-lock.json
echo '<?php file_put_contents("../calls", "migration\n", FILE_APPEND); exit((int)is_file("../fail-migration"));' >yii
git add .
git commit -qm base
cd ..
git clone -q source live
printf '#!/bin/sh\necho "npm $1" >>../calls\ntest ! -f ../fail\n' >tools/npm
printf '#!/bin/sh\necho composer >>../calls\n' >tools/composer
chmod +x tools/*
cd live
mkdir -p vendor/composer node_modules
cp composer.lock vendor/composer/installed.json
php <<'PHP'
<?php
require getenv( 'WORKFLOW' );
$policy = [
    'repo' => realpath( '../source' ), 'branch' => 'main', 'vcs' => 'git',
    'workflows' => [ 'deploy' ], 'allow' => [ 'checkout', 'composer', 'npm', 'build', 'migrations', 'report' ],
];
$site = new SiteWorkflow( $policy );
$deploy = static function ( array $installs, bool $retry = false ) use ( $site, $policy ) {
    $rev = trim( shell_exec( 'git -C ../source rev-parse HEAD' ) );
    $task = $policy + [ 'workflow' => 'deploy', 'locks' => [], 'base' => $rev, 'revision' => $rev, 'optional_report' => true ];
    $plan = $site->execute( $task + [ 'stage' => 'inspecting' ], static fn() => throw new Exception( 'Early checkout' ) );
    $expected = array_merge( [ 'checkout' ], $installs, [ 'build', 'migrations' ], ( $installs || $retry ) ? [ 'report' ] : [] );
    if ( $plan['steps'] !== $expected ) {
        throw new Exception( 'Unexpected plan: ' . implode( ',', $plan['steps'] ) );
    }
    $site->execute( $task + $plan + [ 'stage' => 'deploying' ], static function () {} );
};
shell_exec( 'cd ../source && echo changed >index.vue && git add . && git commit -qm frontend' );
$deploy( [] );
if ( file_get_contents( '../calls' ) !== "npm --ignore-scripts\nmigration\n" ) {
    throw new Exception( 'Frontend-only deploy must still build and migrate' );
}
file_put_contents( '../source/package.json', '{"scripts":{"build":"test"},"version":"2.0.0"}' );
shell_exec( 'git -C ../source commit -qam npm' );
touch( '../fail' );
try {
    $deploy( [ 'npm' ] );
    throw new Exception( 'Failed npm ci ignored' );
} catch ( RuntimeException $error ) {
    if ( !str_contains( $error->getMessage(), 'npm' ) ) throw $error;
}
unlink( '../fail' );
$deploy( [ 'npm' ] );
$site->confirmReport();
$deploy( [] );
file_put_contents( '../source/composer.json', '{"name":"test/example"}' );
shell_exec( 'git -C ../source commit -qam composer' );
touch( '../fail-migration' );
try {
    $deploy( [ 'composer' ] );
    throw new Exception( 'Expected failed migration' );
} catch ( RuntimeException $error ) {
    if ( !str_contains( $error->getMessage(), 'migrations' ) ) throw $error;
}
unlink( '../fail-migration' );
$retryTask = $policy + [ 'workflow' => 'deploy', 'locks' => [], 'base' => $rev = trim( shell_exec( 'git rev-parse HEAD' ) ),
    'revision' => $rev, 'optional_report' => true, 'choices' => true ];
$retryPlan = ( new SiteWorkflow( $policy ) )->execute( $retryTask + [ 'stage' => 'inspecting' ], static fn() => throw new Exception() );
if ( !$retryPlan['options']['report']['enabled'] ) throw new Exception( 'Report missing after restart' );
$site->execute( [ 'stage' => 'deploying', 'selection' => [ 'migrations' ], 'steps' => [ 'checkout', 'migrations' ] ]
    + $retryTask + $retryPlan, static function () {} );
$deploy( [], true );
// Finishing the deployment alone does not confirm delivery.
$deploy( [], true );
$site->confirmReport();
$deploy( [] );
file_put_contents( '../source/agent-workflows.json', '{"build":{"onChange":["**/*.vue"]},"services":[{"name":"queue.service"}]}' );
shell_exec( 'cd ../source && git add . && git commit -qm rules' );
$rev = trim( shell_exec( 'git -C ../source rev-parse HEAD' ) );
$task = $policy + [ 'workflow' => 'deploy', 'locks' => [], 'base' => $rev, 'revision' => $rev, 'optional_report' => true, 'choices' => true ];
$plan = $site->execute( $task + [ 'stage' => 'inspecting' ], static fn() => throw new Exception() );
if ( $plan['steps'] !== [ 'checkout', 'migrations', 'service:queue.service' ] || $plan['options']['build']['enabled'] ) {
    throw new Exception( 'Expected target revision rules' );
}
$manual = [ 'stage' => 'deploying', 'selection' => [ 'build', 'report' ], 'steps' => [ 'checkout', 'build', 'report' ] ];
$calls = file_get_contents( '../calls' );
$site->execute( $manual + $task + $plan, static function () {} );
if ( file_get_contents( '../calls' ) !== $calls . "npm --ignore-scripts\n" ) throw new Exception( 'Manual steps ignored' );
if ( SiteWorkflow::available( $policy['allow'], [] ) !== [ 'build', 'migrations', 'service:queue.service' ] ) {
    throw new Exception( 'Missing actions before launch' );
}
$plan = $site->execute( $task + [ 'stage' => 'inspecting' ], static fn() => throw new Exception() );
if ( $plan['steps'] !== [ 'checkout', 'migrations' ] ) throw new Exception( 'Service should be skipped on unchanged revision' );
try {
    $site->execute( [ 'selection' => [ 'service:unknown.service' ] ] + $manual + $task + $plan, static function () {} );
    throw new Exception( 'Unexpected service accepted' );
} catch ( RuntimeException $error ) {
    if ( !str_contains( $error->getMessage(), 'not allowed' ) ) throw $error;
}
shell_exec( 'cd ../source && echo changed-again > index.vue && git commit -qam vue' );
$task['base'] = $task['revision'] = trim( shell_exec( 'git -C ../source rev-parse HEAD' ) );
$plan = $site->execute( $task + [ 'stage' => 'inspecting' ], static fn() => throw new Exception() );
touch( '../fail' );
try {
    $site->execute( $manual + $task + $plan, static function () {} );
    throw new Exception( 'Expected failed build' );
} catch ( RuntimeException $error ) {
    if ( !str_contains( $error->getMessage(), 'build' ) ) throw $error;
}
unlink( '../fail' );
$plan = $site->execute( $task + [ 'stage' => 'inspecting' ], static fn() => throw new Exception() );
if ( $plan['steps'] !== [ 'checkout', 'build', 'migrations' ] ) throw new Exception( 'Lost failed conditional build' );
$site->execute( $manual + $task + $plan, static function () {} );
$plan = $site->execute( $task + [ 'stage' => 'inspecting' ], static fn() => throw new Exception() );
if ( $plan['options']['build']['enabled'] ) throw new Exception( 'Pending build flag not cleared' );
echo "Selective installs OK\n";
PHP

if command -v svnadmin >/dev/null && command -v svn >/dev/null; then
    cd "$temp"
    svnadmin create repo
    export REPO="file://$temp/repo"
    svn checkout -q "$REPO" svn-source
    cp source/{composer.json,composer.lock,package.json,package-lock.json} svn-source/
    svn add -q svn-source/*
    svn commit -q -m base svn-source
    svn checkout -q "$REPO" svn-live
    cd svn-live
    mkdir -p vendor/composer node_modules
    cp composer.lock vendor/composer/installed.json
    echo frontend >../svn-source/index.vue
    svn add -q ../svn-source/index.vue
    svn commit -q -m frontend ../svn-source
    php <<'PHP'
<?php
require getenv( 'WORKFLOW' );
$policy = [
    'repo' => getenv( 'REPO' ), 'branch' => '', 'vcs' => 'svn',
    'workflows' => [ 'deploy' ], 'allow' => [ 'checkout', 'composer', 'npm', 'build', 'report' ],
];
$site = new SiteWorkflow( $policy );
foreach ( [ 2 => [ 'checkout', 'build' ], 3 => [ 'checkout', 'npm', 'build', 'report' ] ] as $revision => $expected ) {
    if ( $revision === 3 ) {
        file_put_contents( '../svn-source/package-lock.json', '{"changed":true}' );
        shell_exec( 'svn commit -q -m change ../svn-source' );
    }
    $task = $policy + [ 'workflow' => 'deploy', 'locks' => [], 'base' => (string) $revision,
        'revision' => (string) $revision, 'optional_report' => true, 'stage' => 'inspecting' ];
    $plan = $site->execute( $task, static fn() => throw new Exception( 'Early SVN update' ) );
    if ( $plan['steps'] !== $expected ) throw new Exception( 'Incorrect SVN plan' );
}
echo "Selective SVN installs OK\n";
PHP
fi
