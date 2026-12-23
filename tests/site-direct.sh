#!/bin/bash
set -euo pipefail
export CLIENT=$(realpath "$(dirname "$0")/../bin/agent/SiteClient.php")
temp=$(mktemp -d)
trap 'rm -rf -- "$temp"' EXIT
cd "$temp"
mkdir home tools
export HOME="$temp/home" PATH="$temp/tools:$PATH"
git init -q -b main source
git -C source config user.name test
git -C source config user.email test@example.org
echo base >source/code
echo '{"scripts":{"build":"test"}}' >source/package.json
echo '{}' >source/package-lock.json
git -C source add .
git -C source commit -qm base
git clone -q source live
mkdir live/node_modules
printf '#!/bin/sh\necho build >>../calls\n' >tools/npm
chmod +x tools/npm
cd live
export GIT_TRACE="$temp/trace"
php <<'PHP'
<?php
require getenv( 'CLIENT' );
$policy = [
    'url' => 'https://example.invalid/site', 'root' => getcwd(), 'repo' => realpath( '../source' ),
    'branch' => 'main', 'vcs' => 'git', 'workflows' => [ 'deploy' ], 'allow' => [ 'checkout', 'npm', 'build', 'report' ],
];
$commit = static function ( $text ) {
    file_put_contents( '../source/code', $text );
    exec( 'git -C ../source commit -qam change', $out, $status );
    if ( $status ) throw new Exception( 'Commit failed' );
    return trim( shell_exec( 'git -C ../source rev-parse HEAD' ) );
};
foreach ( [ 'review', 'changed', 'dirty', 'deploy' ] as $mode ) {
    $revision = $commit( $mode );
    $before = trim( shell_exec( 'git rev-parse HEAD' ) );
    $task = $policy + [
        'job' => 17, 'stage' => 'inspecting', 'direct' => true, 'base' => null, 'revision' => null,
        'workflow' => 'deploy', 'locks' => [], 'choices' => true, 'optional_report' => true, 'inspect_build' => true,
    ];
    $result = null;
    $claims = 0;
    runSite( $policy, static function ( $policy, $body ) use ( &$task, &$result, &$claims, $revision, $mode, $commit ) {
        if ( !isset( $body['job'] ) ) {
            if ( ++$claims > 1 && ( $body['continueJob'] ?? null ) !== 17 ) throw new Exception( 'Wrong continuation' );
            return compact( 'task' );
        }
        if ( $body['stage'] === 'inspecting' ) {
            if ( ( $body['base'] ?? null ) !== $revision ) throw new Exception( json_encode( $body ) );
            if ( $mode === 'review' ) return [ 'accepted' => true ];
            $task = [ 'stage' => 'deploying', 'direct' => false, 'base' => $revision, 'revision' => $revision,
                'from' => $body['from'], 'selection' => [ 'build' ], 'steps' => [ 'checkout', 'build' ] ] + $task;
            if ( $mode === 'changed' ) $commit( 'another commit' );
            if ( $mode === 'dirty' ) file_put_contents( 'code', 'local' );
            return [ 'accepted' => true, 'continue' => true ];
        }
        $result = $body;
        return [ 'accepted' => true ];
    } );
    if ( $claims !== ( $mode === 'review' ? 1 : 2 ) ) throw new Exception( 'Wrong claim count' );
    if ( $mode === 'deploy' ) {
        if ( ( $result['installed'] ?? null ) !== $revision || file_get_contents( '../calls' ) !== "build\n" ) {
            throw new Exception( json_encode( $result ) );
        }
    } elseif ( trim( shell_exec( 'git rev-parse HEAD' ) ) !== $before || is_file( '../calls' )
        || ( $mode !== 'review' && empty( $result['error'] ) ) ) {
        throw new Exception( 'Unapproved checkout' );
    }
    if ( $mode === 'dirty' ) {
        if ( file_get_contents( 'code' ) !== 'local' ) throw new Exception( 'Local change lost' );
        file_put_contents( 'code', shell_exec( 'git show HEAD:code' ) );
    }
}
PHP
test "$(grep -c 'built-in: git fetch ' ../trace)" = 4
echo 'Direct deployment OK'
