#!/bin/bash
set -euo pipefail
export CLIENT=${1:-"$(realpath "$(dirname "$0")/../bin/agent/SiteClient.php")"}
temp=$(mktemp -d)
trap 'rm -rf -- "$temp"' EXIT
cd "$temp"
mkdir home tools
export HOME="$temp/home" PATH="$temp/tools:$PATH"
git init -q -b main source
cd source
git config user.email test@example.org
git config user.name test
echo '{}' > package.json
echo '{}' > package-lock.json
echo '{"migrations":true}' > agent-workflows.json
echo '<?php file_put_contents("../calls", "migration\n", FILE_APPEND);' > yii
git add .
git commit -qm base
cd ..
git clone -q source live
cd live
echo changed > ../source/code
git -C ../source add code
git -C ../source commit -qm next
printf '#!/bin/sh\necho npm >>../calls\ntest ! -f ../fail\n' > ../tools/npm
chmod +x ../tools/npm
php <<'PHP'
<?php
require getenv( 'CLIENT' );
$policy = [
    'url' => 'https://example.invalid/site', 'root' => getcwd(), 'repo' => realpath( '../source' ),
    'branch' => 'main', 'vcs' => 'git', 'workflows' => [ 'deploy' ], 'allow' => [ 'checkout', 'npm', 'migrations', 'report' ],
];
$rev = trim( shell_exec( 'git -C ../source rev-parse HEAD' ) );
$task = $policy + [
    'job' => 42, 'workflow' => 'deploy', 'locks' => [], 'base' => $rev, 'revision' => $rev,
    'from' => trim( shell_exec( 'git rev-parse HEAD' ) ), 'steps' => $policy['allow'],
    'stage' => 'deploying', 'autonomous_deploy' => true,
];
$offline = static function ( $policy, $message ) use ( &$task ) {
    if ( !isset( $message['job'] ) ) return [ 'task' => $task ];
    if ( ( $message['step'] ?? null ) === 'checkout' ) return [ 'accepted' => true ];
    throw new SiteUnavailable();
};
$received = [];
$online = static function ( $policy, $message ) use ( &$received ) {
    if ( !isset( $message['job'] ) ) throw new Exception( 'Unexpected claim' );
    $received[] = $message;
    return [ 'accepted' => true ];
};
runSite( $policy, $offline );
if ( !is_file( 'code' ) || !is_file( SiteProgress::path( $policy ) ) ) throw new Exception( 'Missing deployment or journal' );
runSite( $policy, $online );
if ( array_column( $received, 'completedStep' ) !== [ 'checkout', 'npm', 'migrations' ]
    || count( array_filter( array_column( $received, 'durationMs' ), 'is_int' ) ) !== 3 ) {
    throw new Exception( 'Missing offline timings' );
}
if ( array_column( $received, 'step' ) !== [ 'npm', 'migrations' ] || $received[2]['installed'] !== $rev
    || file_get_contents( '../calls' ) !== "npm\nmigration\n" || is_file( SiteProgress::path( $policy ) ) ) {
    throw new Exception( 'Expected ordered delivery without re-running commands' );
}
$task['from'] = $rev;
$received = [];
touch( '../fail' );
runSite( $policy, $offline );
runSite( $policy, $online );
if ( ( $received[1]['completedStep'] ?? null ) !== 'npm' || !isset( $received[1]['error'] ) || file_get_contents( '../calls' ) !== "npm\nmigration\nnpm\n" ) {
    throw new Exception( 'Command failure must stop migrations and be reported' );
}
try {
    runSite( $policy, fn( $p, $m ) => isset( $m['job'] ) ? [ 'accepted' => false ] : [ 'task' => $task ] );
    throw new Exception( 'Explicit rejection ignored' );
} catch ( SiteRejected ) {}
$task['autonomous_deploy'] = false;
try {
    runSite( $policy, $offline );
    throw new Exception( 'Ordinary deployment ignored a network error' );
} catch ( SiteUnavailable ) {}
if ( count( file( '../calls' ) ) !== 3 || is_file( SiteProgress::path( $policy ) ) ) throw new Exception( 'Unexpected execution' );
echo "Autonomous deployment OK\n";
PHP
