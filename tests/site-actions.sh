#!/bin/bash
# Exercise a real fast-forward without running a project build or contacting Dashboard.
set -euo pipefail
export WORKFLOW="$(realpath "$(dirname "$0")/../bin/agent/SiteWorkflow.php")"
work=$(mktemp -d)
trap 'rm -rf -- "$work"' EXIT
cd "$work"
mkdir home
export HOME="$work/home"
git init -q -b main source
git -C source config user.name test
git -C source config user.email test@example.org
git -C source commit -q --allow-empty -m base
git clone -q source live
mkdir source/scripts
echo '{"actions":[{"id":"test","command":["/bin/sh","scripts/run.sh"],"watch":["scripts/run.sh"],"onChange":["scripts/**"]}]}' > source/agent-workflows.json
printf 'test "$DASHBOARD_RECEIPT" = "[1]" || exit 4\nexit 0\n' >source/scripts/run.sh
git -C source add .
git -C source commit -qm add
cd live
php <<'PHP'
<?php
require getenv( 'WORKFLOW' );
function sendSite( $policy, $request ) {
    global $approved, $calls, $hash;
    $calls[] = $request['consume'];
    return [ 'allowed' => $approved && $request['hash'] === $hash, 'receipt' => [ 1 ] ];
}
$policy = [
    'repo' => realpath( '../source' ), 'branch' => 'main', 'vcs' => 'git', 'path' => getcwd(),
    'workflows' => [ 'deploy' ], 'allow' => [ 'checkout', 'report' ],
];
$site = new SiteWorkflow( $policy );
$rev = trim( shell_exec( 'git -C ../source rev-parse HEAD' ) );
$task = $policy + [ 'workflow' => 'deploy', 'locks' => [], 'base' => $rev, 'revision' => $rev,
    'optional_report' => true, 'choices' => true, 'job' => 42, 'action_version' => 1 ];
$plan = $site->execute( $task + [ 'stage' => 'inspecting' ], static fn() => throw new Exception( 'Early checkout' ) );
if ( $plan['steps'] !== [ 'checkout', 'action:test' ]
    || $plan['bundles']['action:test']['files']['scripts/run.sh'] !== file_get_contents( '../source/scripts/run.sh' ) ) {
    throw new Exception( 'Wrong action plan or bytes' );
}
$hash = ActionBundle::digest( $plan['bundles']['action:test'] );
$approved = false;
$deploy = $task + $plan + [ 'stage' => 'deploying' ];
try {
    $site->execute( $deploy, static fn() => throw new Exception( 'Unapproved checkout' ) );
    throw new Exception( 'Approval required' );
} catch ( RuntimeException $error ) {
    if ( !str_contains( $error->getMessage(), 'Unapproved' ) || file_exists( 'scripts/run.sh' ) ) throw $error;
}
$approved = true;
$site->execute( $deploy, static function ( $step ) {
    if ( $step === 'action:test' ) file_put_contents( 'scripts/run.sh', 'exit 1' );
} );
if ( $calls !== [ false, false, true ] ) throw new Exception( 'Missing verification' );
echo "Immutable action execution OK\n";
PHP
