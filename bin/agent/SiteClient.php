<?php
declare(strict_types=1);

require_once __DIR__ . '/SiteWorkflow.php';

final class SiteUnavailable extends RuntimeException {}
final class SiteRejected extends RuntimeException {}

function sendSite( array $policy, array $data ): array {

    if ( isset( $policy['path'] ) ) {
        $data['path'] = $policy['path'];
    }
    $curl = curl_init( $policy['url'] );
    curl_setopt_array( $curl, [
        CURLOPT_POST => true, CURLOPT_POSTFIELDS => json_encode( (object) $data, JSON_THROW_ON_ERROR ),
        CURLOPT_HTTPHEADER => [ 'Content-Type: application/json', 'Authorization: Bearer ' . $policy['token'] ],
        CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 15, CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_PROTOCOLS => CURLPROTO_HTTPS, CURLOPT_FOLLOWLOCATION => false,
    ] );
    $response = curl_exec( $curl );
    $code = curl_getinfo( $curl, CURLINFO_RESPONSE_CODE );
    if ( $code >= 500 || in_array( $code, [ 0, 408, 429 ], true ) || ( $code === 200 && $response === false ) ) {
        throw new SiteUnavailable( 'Ryšio su dashboard klaida.' );
    }
    if ( $code !== 200 ) {
        throw new SiteRejected( "Suvestinė atmetė užklausą (HTTP $code)." );
    }
    $reply = json_decode( $response, true, 12 );
    if ( !is_array( $reply ) ) {
        throw new SiteUnavailable( 'Nepavyko perskaityti suvestinės atsakymo.' );
    }
    return $reply;
}

// Persist receipts only. A worker restart must never replay checkout, installs or migrations.
final class SiteProgress {

    private array $pending = [];
    private string $file;

    public function __construct( private array $policy, private Closure $send ) {

        $home = realpath( getenv( 'HOME' ) ?: '.' );
        $dir = $home . '/.project-dashboard-progress';
        $root = realpath( $policy['root'] );
        if ( !$home || !$root || str_starts_with( $dir . '/', $root . '/' ) || is_link( $dir )
            || ( !is_dir( $dir ) && !@mkdir( $dir, 0700 ) && !is_dir( $dir ) ) || ( fileperms( $dir ) & 0077 ) !== 0 ) {
            throw new RuntimeException( 'Nepavyko paruošti privataus diegimo eigos katalogo.' );
        }
        $this->file = self::path( $policy );
        if ( is_file( $this->file ) ) {
            $this->pending = json_decode( file_get_contents( $this->file ), true, 8, JSON_THROW_ON_ERROR );
        }
    }

    public static function path( array $policy ): string {

        $key = hash( 'sha256', $policy['url'] . "\n" . $policy['root'] );
        return realpath( getenv( 'HOME' ) ?: '.' ) . '/.project-dashboard-progress/' . $key . '.json';
    }

    private function save(): void {

        if ( !$this->pending ) {
            unlink( $this->file );
            return;
        }
        $json = json_encode( $this->pending, JSON_THROW_ON_ERROR );
        $temp = $this->file . '.' . bin2hex( random_bytes( 8 ) );
        if ( file_put_contents( $temp, $json ) !== strlen( $json ) || !rename( $temp, $this->file ) ) {
            throw new RuntimeException( 'Nepavyko išsaugoti diegimo eigos.' );
        }
    }

    public function record( array $message ): void {

        $this->pending[] = $message;
        $this->save();
        $this->flush();
    }

    public function flush(): void {

        while ( $this->pending ) {
            $message = $this->pending[0];
            if ( !is_int( $message['job'] ?? null ) || ( $message['stage'] ?? null ) !== 'deploying' ) {
                throw new RuntimeException( 'Netinkamas diegimo eigos įrašas.' );
            }
            try {
                $reply = ( $this->send )( $this->policy, $message );
                if ( ( $reply['accepted'] ?? null ) !== true ) {
                    throw new SiteRejected( 'Užduotis nebegalioja.' );
                }
            } catch ( SiteUnavailable ) {
                return;
            } catch ( SiteRejected $error ) {
                $this->pending = [];
                $this->save();
                throw $error;
            }
            array_shift( $this->pending );
            $this->save();
        }
    }
}

function runSite( array $policy, ?Closure $send = null, ?array $resume = null ): void {

    $send ??= sendSite(...);
    if ( is_file( SiteProgress::path( $policy ) ) ) {
        ( new SiteProgress( $policy, $send ) )->flush();
        return;
    }
    $request = [ 'autonomous_version' => 1, 'direct_version' => 1 ];
    if ( $resume ) {
        $request['continueJob'] = $resume['job'];
    }
    $task = $send( $policy, $request )['task'];
    if ( !$task ) {
        return;
    }
    if ( $resume && ( $task['stage'] !== 'deploying' || $task['job'] !== $resume['job']
        || $task['revision'] !== $resume['revision'] || $task['from'] !== $resume['from'] ) ) {
        throw new SiteRejected( 'Pasikeitė patvirtintas diegimas.' );
    }
    $identity = [ 'job' => $task['job'], 'stage' => $task['stage'] ];
    $journal = null;
    $current = null;
    $started = 0;
    // Measure locally so replaying a journal cannot compress several steps into one second.
    $elapsed = static function () use ( &$current, &$started ): array {
        return $current === null ? [] : [ 'completedStep' => $current, 'durationMs' => (int) ( ( hrtime( true ) - $started ) / 1e6 ) ];
    };
    try {
        if ( $task['stage'] === 'deploying' && ( $task['autonomous_deploy'] ?? false ) === true ) {
            $journal = new SiteProgress( $policy, $send );
        }
        $result = ( new SiteWorkflow( $policy ) )->execute( $task, static function ( $step, bool $restored = false ) use (
            $identity, $policy, $journal, $send, $elapsed, &$current, &$started
        ) {
            $message = $identity + compact( 'step', 'restored' );
            if ( $current !== $step ) {
                $message += $elapsed();
                $current = $step;
                $started = hrtime( true );
            }
            if ( $journal ) {
                $journal->record( $message );
            } elseif ( empty( $send( $policy, $message )['accepted'] ) ) {
                throw new SiteRejected( 'Užduotis nebegalioja.' );
            }
            echo $step, PHP_EOL;
        }, $resume !== null );
    } catch ( SiteRejected $error ) {
        throw $error;
    } catch ( Throwable $error ) {
        $result = [ 'error' => $error instanceof RuntimeException && strlen( $error->getMessage() ) <= 240
            ? $error->getMessage() : 'Patikrinkite serverio vykdytojo konfigūraciją.' ];
    }
    $result += $elapsed();
    if ( $journal ) {
        $journal->record( $identity + $result );
    } else {
        $reply = $send( $policy, $identity + $result );
        if ( $task['stage'] === 'inspecting' && isset( $result['from'] )
            && !empty( $reply['accepted'] ) && ( $reply['continue'] ?? false ) === true ) {
            runSite( $policy, $send, [
                'job' => $task['job'], 'revision' => $result['base'] ?? $task['revision'], 'from' => $result['from'],
            ] );
        }
    }
}
