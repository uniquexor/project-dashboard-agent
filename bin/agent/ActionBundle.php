<?php
declare(strict_types=1);

// Both ends hash exactly the same ordered argv, timeout and Git blob bytes.
final class ActionBundle {

    public static function definition( array $rule ): array {

        $id = $rule['id'] ?? null;
        $argv = $rule['command'] ?? null;
        $timeout = $rule['timeout'] ?? 90;
        $watch = $rule['watch'] ?? [];
        if ( !is_string( $id ) || !preg_match( '/^[a-z][a-z0-9_-]{0,62}$/D', $id )
            || !is_int( $timeout ) || $timeout < 1 || $timeout > 600
            || !is_array( $argv ) || !array_is_list( $argv ) || !$argv || count( $argv ) > 64
            || !is_array( $watch ) || !array_is_list( $watch ) || count( $watch ) > 32 ) {
            throw new RuntimeException( 'Invalid deployment action.' );
        }
        foreach ( $argv as $arg ) {
            if ( !is_string( $arg ) || strlen( $arg ) > 4096 || str_contains( $arg, "\0" ) ) {
                throw new RuntimeException( "Invalid command argument for $id." );
            }
        }
        if ( !preg_match( '~^/(?:usr/)?bin/[a-zA-Z0-9_.+-]+$~D', $argv[0] ) ) {
            throw new RuntimeException( "Use an absolute executable in /bin or /usr/bin for $id." );
        }
        foreach ( $watch as $path ) {
            if ( !is_string( $path ) || !preg_match( '~^[a-zA-Z0-9_][a-zA-Z0-9_./-]{0,239}$~D', $path )
                || array_intersect( explode( '/', $path ), [ '', '.', '..', '.git' ] ) ) {
                throw new RuntimeException( "Invalid watched path for $id." );
            }
        }
        sort( $watch, SORT_STRING );
        if ( $watch !== array_unique( $watch ) ) {
            throw new RuntimeException( "Duplicate watched file for $id." );
        }
        return [ 'id' => $id, 'command' => $argv, 'timeout' => $timeout, 'watch' => $watch ];
    }

    public static function digest( array $bundle ): string {

        $definition = self::definition( $bundle );
        $files = $bundle['files'] ?? null;
        if ( !is_array( $files ) || array_map( 'strval', array_keys( $files ) ) !== $definition['watch'] ) {
            throw new RuntimeException( 'Incomplete deployment action.' );
        }
        foreach ( $files as $body ) {
            if ( !is_string( $body ) || str_contains( $body, "\0" ) || !preg_match( '//u', $body ) ) {
                throw new RuntimeException( 'Only UTF-8 text files may be reviewed.' );
            }
        }
        return hash( 'sha256', json_encode( [ $definition, $files ], JSON_THROW_ON_ERROR ) );
    }

    public static function run( array $bundle, string $approved, array $receipt = [] ): void {

        if ( !hash_equals( $approved, self::digest( $bundle ) ) ) {
            throw new RuntimeException( 'Action changed after approval.' );
        }
        // Never execute the mutable working tree. PrivateTmp isolates the systemd worker.
        $dir = '/tmp/dashboard-action-' . bin2hex( random_bytes( 16 ) );
        if ( !mkdir( $dir, 0700 ) ) {
            throw new RuntimeException( 'Could not create action directory.' );
        }
        try {
            foreach ( $bundle['files'] as $name => $body ) {
                $file = "$dir/$name";
                if ( !is_dir( dirname( $file ) ) && !mkdir( dirname( $file ), 0700, true ) ) {
                    throw new RuntimeException( 'Cannot create action directory.' );
                }
                if ( file_put_contents( $file, $body ) !== strlen( $body ) ) {
                    throw new RuntimeException( 'Cannot stage action.' );
                }
            }
            $proc = proc_open( [ '/usr/bin/timeout', '-k', '5', (string) $bundle['timeout'], ...$bundle['command'] ],
                [ [ 'file', '/dev/null', 'r' ], [ 'file', '/dev/null', 'w' ], [ 'file', '/dev/null', 'w' ] ],
                $pipes, $dir, [ 'PATH' => '/usr/bin:/bin', 'HOME' => $dir, 'LANG' => 'C.UTF-8',
                    'DASHBOARD_RECEIPT' => json_encode( $receipt, JSON_THROW_ON_ERROR ) ] );
            $status = $proc ? proc_close( $proc ) : -1;
            if ( $status !== 0 ) {
                throw new RuntimeException( "Action {$bundle['id']} failed (exit $status)." );
            }
        } finally {
            $cleanup = proc_open( [ '/bin/rm', '-rf', '--', $dir ], [], $pipes, '/' );
            if ( $cleanup ) {
                proc_close( $cleanup );
            }
        }
    }
}
