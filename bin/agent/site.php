<?php
declare(strict_types=1);

require __DIR__ . '/SiteClient.php';
if ( PHP_SAPI !== 'cli' || !isset( $argv[1] ) ) {
    exit( 1 );
}
umask( 0077 );
$policy = json_decode( file_get_contents( $argv[1] ), true, 8, JSON_THROW_ON_ERROR );
if ( !preg_match( '~^https://[a-z0-9.:-]+/api/worker/site\?id=[1-9][0-9]*$~iD', $policy['url'] )
    || !preg_match( '/^[a-f0-9]{64}$/D', $policy['token'] ) || !chdir( $policy['root'] ) ) {
    exit( 1 );
}
if ( ( $argv[2] ?? '' ) === 'pair' ) {
    echo hash( 'sha256', $policy['token'] ), PHP_EOL;
    exit;
}
$lock = fopen( $argv[1], 'r' );
if ( !$lock || !flock( $lock, LOCK_EX | LOCK_NB ) ) {
    exit( 1 );
}
putenv( 'GIT_TERMINAL_PROMPT=0' );
try {
    runSite( $policy );
} catch ( Throwable ) {
    fwrite( STDERR, "Site poll or acknowledgement failed. Check dashboard status.\n" );
    exit( 1 );
}
