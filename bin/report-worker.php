<?php
declare(strict_types=1);

// Run from the project directory as the site user. The dashboard cannot supply a command or a path.
if ( PHP_SAPI !== 'cli' || !is_file( 'yii' ) || !is_file( 'vendor/autoload.php' ) ) {
    exit( 1 );
}
require 'vendor/autoload.php';

function pollDashboard( string $url, string $token, array $body = [] ): ?string {

    $curl = curl_init( $url );
    curl_setopt_array( $curl, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => json_encode( (object) $body, JSON_THROW_ON_ERROR ),
        CURLOPT_HTTPHEADER => [ 'Content-Type: application/json', 'Authorization: Bearer ' . $token ],
        CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 15, CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_PROTOCOLS => CURLPROTO_HTTPS, CURLOPT_FOLLOWLOCATION => false,
    ] );
    $response = curl_exec( $curl );
    if ( $response === false || curl_getinfo( $curl, CURLINFO_RESPONSE_CODE ) !== 200 ) {
        throw new RuntimeException();
    }
    $reply = json_decode( $response, true, 4, JSON_THROW_ON_ERROR );
    if ( !is_array( $reply ) || !array_key_exists( 'task', $reply )
        || ( $reply['task'] !== null && !preg_match( '/^[a-f0-9]{32}$/D', $reply['task'] ) ) ) {
        throw new RuntimeException();
    }
    return $reply['task'];
}

try {
    $file = Dotenv\Dotenv::createArrayBacked( getcwd() )->safeLoad();
    $settings = [];
    if ( in_array( '--params', $argv, true ) ) {
        defined( 'YII_ENV' ) || define( 'YII_ENV', 'prod' );
        defined( 'YII_DEBUG' ) || define( 'YII_DEBUG', false );
        require 'vendor/yiisoft/yii2/Yii.php';
        $_ENV += $file;
        $settings = ( require 'config/params.php' )['projectReporter'] ?? [];
    }
    $url = $settings['url'] ?? getenv( 'PROJECT_REPORTER_URL' ) ?: ( $file['PROJECT_REPORTER_URL'] ?? '' );
    $token = $settings['token'] ?? getenv( 'PROJECT_REPORTER_TOKEN' ) ?: ( $file['PROJECT_REPORTER_TOKEN'] ?? '' );
    if ( !preg_match( '~^https://[a-z0-9.-]+(?::[0-9]+)?/api/reports/submit\?id=([0-9]+)$~iD', $url, $match )
        || !preg_match( '/^[a-f0-9]{64}$/D', $token ) ) {
        fwrite( STDERR, "Check reporter URL and token configuration.\n" );
        exit( 1 );
    }
    $endpoint = str_replace( '/submit?', '/poll?', $url );
    if ( ( $argv[1] ?? '' ) === 'check' ) {
        echo 'Project #', $match[1], PHP_EOL;
        exit;
    }
    $task = pollDashboard( $endpoint, $token );
    if ( $task !== null ) {
        $process = proc_open( [ PHP_BINARY, 'yii', 'reporter/send' ], [
            [ 'file', PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null', 'r' ],
            [ 'file', PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null', 'w' ],
            [ 'redirect', 1 ],
        ], $pipes );
        if ( !is_resource( $process ) || proc_close( $process ) !== 0 ) {
            pollDashboard( $endpoint, $token, [ 'failed' => $task ] );
            fwrite( STDERR, "reporter/send failed.\n" );
            exit( 1 );
        }
        echo "reporter/send finished.\n";
    }
} catch ( Throwable ) {
    fwrite( STDERR, "Reporter worker could not complete its request.\n" );
    exit( 1 );
}
