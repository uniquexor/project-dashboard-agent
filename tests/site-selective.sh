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
echo '<?php file_put_contents("../calls", "migration\n", FILE_APPEND);' >yii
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
$deploy = static function ( array $installs ) use ( $site, $policy ) {
    $rev = trim( shell_exec( 'git -C ../source rev-parse HEAD' ) );
    $task = $policy + [ 'workflow' => 'deploy', 'locks' => [], 'base' => $rev, 'revision' => $rev, 'optional_report' => true ];
    $plan = $site->execute( $task + [ 'stage' => 'inspecting' ], static fn() => throw new Exception( 'Early checkout' ) );
    $expected = array_merge( [ 'checkout' ], $installs, [ 'build', 'migrations' ], $installs ? [ 'report' ] : [] );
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
$deploy( [] );
file_put_contents( '../source/composer.json', '{"name":"test/example"}' );
shell_exec( 'git -C ../source commit -qam composer' );
$deploy( [ 'composer' ] );
$deploy( [] );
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
