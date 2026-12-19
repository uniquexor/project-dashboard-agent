#!/bin/bash
# Run as an unprivileged user on Linux.
set -euo pipefail
test "$(id -u)" != 0
export WORKFLOW=${1:-"$(realpath "$(dirname "$0")/../bin/agent/SiteWorkflow.php")"}
temp=$(mktemp -d)
trap 'chmod -R u+w "$temp"; rm -rf -- "$temp"' EXIT
cd "$temp"
git init -q -b main source
cd source
git config user.email test@example.org
git config user.name test
echo '{}' >composer.json
echo '{"packages":[{"name":"test/pkg","version":"1"}]}' >composer.lock
git add composer.*
git commit -qm base
cd ..
git clone -q source live
cd live
mkdir -p vendor/composer vendor/test/pkg/src
cp composer.lock vendor/composer/installed.json
chmod u-w vendor/test/pkg/src
php <<'PHP'
<?php
require getenv( 'WORKFLOW' );
$policy = [
    'repo' => realpath( '../source' ), 'branch' => 'main', 'vcs' => 'git',
    'workflows' => [ 'deploy' ], 'allow' => [ 'checkout', 'composer', 'report' ],
];
$site = new SiteWorkflow( $policy );
$from = trim( shell_exec( 'git rev-parse HEAD' ) );
$task = $policy + [
    'workflow' => 'deploy', 'locks' => [], 'base' => $from, 'revision' => $from, 'stage' => 'inspecting',
];
$stop = static fn() => throw new Exception( 'Unexpected checkout' );
$prepared = $site->execute( $task, $stop );
$blocked = static function ( $task ) use ( $site, $stop ) {
    try {
        $site->execute( $task, $stop );
        throw new Exception( 'Accepted read-only directory' );
    } catch ( RuntimeException $e ) {
        if ( !str_contains( $e->getMessage(), 'vendor/test/pkg' ) || strlen( $e->getMessage() ) > 240 ) {
            throw $e;
        }
    }
};
$blocked( $task + [ 'composerChanges' => [ 'test/pkg' ] ] );
file_put_contents( '../source/composer.lock', json_encode( [
    'packages' => [ [ 'name' => 'test/pkg', 'version' => '2' ] ], 'padding' => str_repeat( 'x', 70000 ),
] ) );
$next = trim( shell_exec( 'git -C ../source commit -qam update && git -C ../source rev-parse HEAD' ) );
$task['base'] = $task['revision'] = $next;
$blocked( $task );
$blocked( [ 'stage' => 'deploying' ] + $task + $prepared );
if ( trim( shell_exec( 'git rev-parse HEAD' ) ) !== $from ) {
    throw new Exception( 'HEAD changed' );
}
chmod( 'vendor/test/pkg/src', 0755 );
clearstatcache();
$site->execute( $task, $stop );
echo "Composer permission checks OK\n";
PHP
