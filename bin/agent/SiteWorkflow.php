<?php
declare(strict_types=1);

require_once __DIR__ . '/ActionBundle.php';

final class SiteWorkflow {

    public function __construct( private array $policy ) {}

    private function run( array $args, string $error, int $seconds = 90, int $limit = 65536, ?string $cwd = null ): string {

        $log = tmpfile();
        $git = $args[0] === 'git';
        $stderr = $git ? tmpfile() : [ 'file', '/dev/null', 'w' ];
        $process = proc_open( [ 'timeout', '-k', '5', (string) $seconds, ...$args ],
            [ [ 'file', '/dev/null', 'r' ], $log, $stderr ], $pipes, $cwd );
        $code = $process ? proc_close( $process ) : -1;
        if ( $code !== 0 ) {
            if ( $git ) {
                rewind( $stderr );
                // Never send raw Git errors: remote URLs and paths can contain secrets.
                $error .= self::gitHint( stream_get_contents( $stderr, 8192 ), $code );
            }
            throw new RuntimeException( $error . " (kodas $code)", $code );
        }
        rewind( $log );
        $output = stream_get_contents( $log, $limit + 1 );
        if ( strlen( $output ) > $limit ) {
            throw new RuntimeException( $error . ' Output limit exceeded.' );
        }
        return $git && ( in_array( '-z', $args, true ) || $args[1] === 'cat-file' ) ? $output : rtrim( $output );
    }

    public static function gitHint( string $stderr, int $code ): string {

        return match ( true ) {
            $code === 124 => ' Time limit exceeded.',
            stripos( $stderr, 'publickey' ) !== false => ' SSH server rejected the key. Check the project read key on the server.',
            stripos( $stderr, 'Host key verification failed' ) !== false => ' SSH host verification failed. Check known_hosts.',
            stripos( $stderr, "couldn't find remote ref" ) !== false => ' Requested branch not found in the repository.',
            stripos( $stderr, 'repository not found' ) !== false => ' Repository missing or user lacks read access.',
            stripos( $stderr, 'dubious ownership' ) !== false => ' Git does not trust the directory owner. Check which user runs the worker.',
            stripos( $stderr, 'permission denied' ) !== false => ' Access denied. Check worker permissions.',
            stripos( $stderr, 'would be overwritten' ) !== false => ' Local files would be overwritten. Back them up first.',
            stripos( $stderr, 'could not resolve' ) !== false => ' Could not resolve the repository hostname.',
            default => '',
        };
    }

    private function git( string ...$args ): string {

        return $this->run( [ 'git', '-c', 'core.hooksPath=/dev/null', '-c', 'http.followRedirects=false', ...$args ],
            "git $args[0] failed." );
    }

    private function svn( string ...$args ): string {

        return $this->run( [ 'svn', '--non-interactive', '--no-auth-cache', ...$args ],
            'SVN operation failed. Check access and revision.' );
    }

    // Keep glob matching segment-based. Only a complete ** component crosses directories.
    private static function matches( string $pattern, string $path ): bool {

        $parts = explode( '/', $path );
        $positions = [ 0 => true ];
        foreach ( explode( '/', $pattern ) as $part ) {
            if ( $part === '**' ) {
                if ( !$positions ) {
                    return false;
                }
                $start = min( array_keys( $positions ) );
                $positions = array_fill( $start, count( $parts ) + 1 - $start, true );
                continue;
            }
            $next = [];
            foreach ( $positions as $i => $_ ) {
                if ( isset( $parts[$i] ) && fnmatch( $part, $parts[$i], FNM_NOESCAPE ) ) {
                    $next[$i + 1] = true;
                }
            }
            $positions = $next;
        }
        return isset( $positions[count( $parts )] );
    }

    private static function rule( mixed $rule, bool $service ): array {

        if ( !$service && is_bool( $rule ) ) {
            return [ 'auto' => $rule ];
        }
        $keys = $service ? [ 'name', 'label', 'auto', 'onChange' ] : [ 'auto', 'onChange' ];
        if ( !$rule instanceof stdClass || !(array) $rule || array_diff( array_keys( (array) $rule ), $keys )
            || ( property_exists( $rule, 'auto' ) && !is_bool( $rule->auto ) )
            || ( property_exists( $rule, 'onChange' ) && ( !is_array( $rule->onChange ) || !$rule->onChange || count( $rule->onChange ) > 64 ) ) ) {
            throw new RuntimeException( 'Invalid agent-workflows.json rule.' );
        }
        foreach ( $rule->onChange ?? [] as $pattern ) {
            if ( !is_string( $pattern ) || !preg_match( '~^[^/\\\\\x00-\x1f][^\\\\\x00-\x1f]{0,255}$~D', $pattern )
                || array_intersect( explode( '/', $pattern ), [ '', '.', '..' ] ) ) {
                throw new RuntimeException( 'Invalid onChange path.' );
            }
        }
        return (array) $rule + [ 'auto' => true ];
    }

    public static function steps( string $json, array $files, array $allow, string $workflow, ?string $package = null, array &$rules = [] ): array {

        $config = json_decode( $json );
        if ( !$config instanceof stdClass || strlen( $json ) > 16384
            || array_diff( array_keys( (array) $config ), [ 'build', 'migrations', 'cache', 'services', 'actions' ] )
            || ( property_exists( $config, 'services' ) && ( !is_array( $config->services ) || count( $config->services ) > 16 ) ) ) {
            throw new RuntimeException( 'Invalid agent-workflows.json. Only build, migrations, cache, services and actions are supported.' );
        }
        $steps = [ 'checkout' ];
        foreach ( [ 'composer' => [ 'composer.json', 'composer.lock' ], 'npm' => [ 'package.json', 'package-lock.json' ] ] as $step => [ $manifest, $lock ] ) {
            if ( in_array( $manifest, $files, true ) || in_array( $lock, $files, true ) ) {
                if ( array_diff( [ $manifest, $lock ], $files ) ) {
                    throw new RuntimeException( "Both $manifest and $lock are required." );
                }
                $steps[] = $step;
            }
        }
        if ( in_array( 'npm', $steps, true ) ) {
            $manifest = json_decode( $package ?? '' );
            if ( !$manifest instanceof stdClass ) {
                throw new RuntimeException( 'Invalid package.json.' );
            }
            $script = $manifest->scripts->build ?? null;
            $hasBuild = is_string( $script ) && trim( $script ) !== '';
            if ( !property_exists( $config, 'build' ) ) {
                $config->build = $hasBuild;
            } elseif ( $config->build !== false && !$hasBuild ) {
                throw new RuntimeException( 'Build enabled but package.json lacks scripts.build.' );
            }
        }
        if ( !property_exists( $config, 'migrations' ) ) {
            $config->migrations = in_array( 'migrations', $allow, true );
        }
        $rules = [];
        foreach ( [ 'build', 'migrations', 'cache' ] as $step ) {
            if ( property_exists( $config, $step ) && $config->$step !== false ) {
                $rule = self::rule( $config->$step, false );
                if ( $workflow !== 'update' || $step !== 'migrations' ) {
                    $rules[$step] = $rule;
                    $steps[] = $step;
                }
            }
        }
        foreach ( $config->services ?? [] as $service ) {
            $rule = self::rule( $service, true );
            $name = $rule['name'] ?? null;
            if ( !is_string( $name ) || !preg_match( '/^[a-zA-Z0-9][a-zA-Z0-9_.-]{0,118}\.service$/D', $name )
                || isset( $rules["service:$name"] ) || ( array_key_exists( 'label', $rule )
                    && ( !is_string( $rule['label'] ) || strlen( $rule['label'] ) > 100 ) ) ) {
                throw new RuntimeException( 'Invalid or duplicate service name.' );
            }
            $rules["service:$name"] = $rule;
        }
        if ( property_exists( $config, 'actions' ) && ( !is_array( $config->actions ) || count( $config->actions ) > 16 ) ) {
            throw new RuntimeException( 'Invalid deployment actions.' );
        }
        foreach ( $config->actions ?? [] as $action ) {
            if ( !$action instanceof stdClass || array_diff( array_keys( (array) $action ),
                [ 'id', 'command', 'timeout', 'watch', 'onChange', 'auto', 'label' ] ) ) {
                throw new RuntimeException( 'Invalid action fields.' );
            }
            $definition = ActionBundle::definition( (array) $action );
            $key = 'action:' . $definition['id'];
            $label = $action->label ?? '';
            if ( isset( $rules[$key] ) || !is_string( $label ) || strlen( $label ) > 100 ) {
                throw new RuntimeException( 'Duplicate action or invalid label.' );
            }
            $condition = array_intersect_key( (array) $action, [ 'auto' => true, 'onChange' => true ] );
            $rules[$key] = self::rule( $condition ? (object) $condition : true, false )
                + [ 'label' => $label, 'definition' => $definition ];
        }
        if ( $workflow === 'update' ) {
            // Dependency-only jobs never restart services or run migrations.
            $rules = array_intersect_key( $rules, array_flip( $steps ) );
        }
        if ( in_array( 'build', $steps, true ) && !in_array( 'npm', $steps, true ) ) {
            throw new RuntimeException( 'Build requires an npm project.' );
        }
        $steps[] = 'report';
        if ( $blocked = array_diff( $steps, $allow ) ) {
            throw new RuntimeException( 'Server disallows these actions: ' . implode( ', ', $blocked ) );
        }
        return $steps;
    }

    // Advisory only. Deployment always rebuilds the plan from the target revision.
    public static function available( array $allow, array $defaults ): ?array {

        $files = [];
        $contents = [];
        foreach ( [ 'composer.json', 'composer.lock', 'package.json', 'package-lock.json', 'agent-workflows.json' ] as $file ) {
            if ( is_link( $file ) ) {
                return null;
            }
            if ( is_file( $file ) ) {
                $files[] = $file;
                if ( $file === 'package.json' || $file === 'agent-workflows.json' ) {
                    $limit = $file === 'package.json' ? 4194304 : 16384;
                    $value = @file_get_contents( $file, false, null, 0, $limit + 1 );
                    if ( $value === false || strlen( $value ) > $limit ) {
                        return null;
                    }
                    $contents[$file] = $value;
                }
            }
        }
        try {
            $rules = [];
            self::steps( $contents['agent-workflows.json'] ?? json_encode( (object) $defaults ), $files,
                $allow, 'deploy', $contents['package.json'] ?? null, $rules );
            return array_keys( $rules );
        } catch ( RuntimeException ) {
            return null;
        }
    }

    public static function options( array $rules, array $changed, bool $installed ): array {

        $options = [];
        foreach ( $rules as $step => $rule ) {
            $enabled = $rule['auto'];
            $reason = $enabled ? 'Always' : 'Manual only';
            if ( $enabled && isset( $rule['onChange'] ) ) {
                $enabled = false;
                $reason = 'No relevant files changed';
                foreach ( $rule['onChange'] as $pattern ) {
                    foreach ( $changed as $path ) {
                        if ( self::matches( $pattern, (string) $path ) ) {
                            $enabled = true;
                            $reason = 'Matched ' . $pattern;
                            break 2;
                        }
                    }
                }
            } elseif ( $enabled && isset( $rule['name'] ) ) {
                $enabled = $changed || $installed;
                $reason = $enabled ? 'Code or packages changed' : 'No changes';
            }
            $label = $rule['label'] ?? '';
            $options[$step] = compact( 'enabled', 'reason', 'label' );
        }
        return $options;
    }

    private function service( string $name, int $job, bool $restart ): void {

        $socket = @stream_socket_client( 'unix:///run/project-dashboard-restart.sock', $errno, $error, 3 );
        if ( !$socket ) {
            throw new RuntimeException( 'project-dashboard-restart.socket is unavailable. Install the service restart helper.' );
        }
        stream_set_timeout( $socket, 135 );
        $project = $this->policy['project'] ?? 0;
        $path = getcwd();
        fwrite( $socket, json_encode( compact( 'project', 'job', 'path', 'name', 'restart' ), JSON_THROW_ON_ERROR ) . "\n" );
        $result = fgets( $socket, 64 );
        fclose( $socket );
        if ( $result !== "ok\n" ) {
            throw new RuntimeException( "Service $name. " . match ( trim( (string) $result ) ) {
                'policy' => 'Check WorkingDirectory, User and systemd file permissions.',
                'approval' => 'Could not confirm the job with the dashboard.',
                default => 'Could not check or restart the service.',
            } );
        }
    }

    private function inspectGit( array &$task, bool $continuation ): array {

        $ref = 'refs/heads/' . $this->policy['branch'];
        if ( $this->git( 'rev-parse', '--show-toplevel' ) !== getcwd() || $this->git( 'symbolic-ref', 'HEAD' ) !== $ref ) {
            throw new RuntimeException( 'Invalid Git branch or directory on the server.' );
        }
        $from = $this->git( 'rev-parse', 'HEAD' );
        $source = $this->policy['source'] ?? $this->policy['repo'];
        if ( $continuation ) {
            // The same worker just fetched this commit. Check the remote ref without downloading it again.
            $head = $this->git( 'ls-remote', '--exit-code', '--refs', '--', $source, $ref );
            if ( $head !== $task['revision'] . "\t" . $ref ) {
                throw new RuntimeException( 'Branch revision changed. Prepare a new plan.' );
            }
        } else {
            $this->git( 'fetch', '--no-tags', '--no-recurse-submodules', '--', $source, $ref );
        }
        $fetched = $this->git( 'rev-parse', '--verify', 'FETCH_HEAD^{commit}' );
        if ( !empty( $task['direct'] ) ) {
            $task['base'] = $task['revision'] = $fetched;
        }
        $rev = $task['revision'];
        $base = $task['base'];
        if ( $fetched !== $rev ) {
            throw new RuntimeException( 'Branch revision changed. Prepare a new plan.' );
        }
        try {
            $this->git( 'merge-base', '--is-ancestor', $from, $rev );
        } catch ( RuntimeException $error ) {
            if ( $error->getCode() !== 1 ) {
                throw $error;
            }
            $pair = substr( $from, 0, 8 ) . ' → ' . substr( $rev, 0, 8 );
            if ( $this->git( 'rev-parse', '--is-shallow-repository' ) === 'true' ) {
                throw new RuntimeException( "Git ($pair): insufficient history to verify a fast-forward. Check for a shallow clone on the server." );
            }
            $counts = $this->git( 'rev-list', '--left-right', '--count', "$from...$rev" );
            [ $local, $remote ] = preg_split( '/\s+/', $counts );
            $reason = $remote === '0' ? 'Server branch is ahead' : 'Branches have diverged';
            throw new RuntimeException( "$reason ($pair). Server only: $local, repository only: $remote. Cannot fast-forward. Save local changes and reconcile the histories." );
        }
        if ( $rev !== $base ) {
            $paths = explode( "\n", $this->git( 'diff', '--name-only', '--no-renames', $base, $rev, '--' ) );
            if ( $this->git( 'rev-list', '--parents', '-1', $rev ) !== "$rev $base"
                || array_diff( $paths, $task['locks'] ) || array_diff( $task['locks'], $paths ) ) {
                throw new RuntimeException( 'Commit does not match approved lockfiles.' );
            }
        }
        $files = explode( "\n", $this->git( 'ls-tree', '--name-only', $rev, '--',
            'agent-workflows.json', 'composer.json', 'composer.lock', 'package.json', 'package-lock.json' ) );
        $json = in_array( 'agent-workflows.json', $files, true ) ? $this->git( 'show', "$rev:agent-workflows.json" ) : null;
        return [ $from, $files, $json ];
    }

    private function checkLocalFiles( string $from, string $rev, array $steps, bool $allowRestore ): array {

        $protected = [ 'agent-workflows.json' ];
        $restore = [];
        $outputs = [];
        if ( in_array( 'composer', $steps, true ) ) {
            array_push( $protected, 'composer.json', 'composer.lock' );
            $outputs[] = 'vendor/';
        }
        if ( in_array( 'npm', $steps, true ) ) {
            array_push( $protected, 'package.json', 'package-lock.json', 'npm-shrinkwrap.json', '.npmrc' );
            $outputs[] = 'node_modules/';
        }
        if ( in_array( 'build', $steps, true ) ) {
            array_push( $outputs, 'assets/vue/dist/', 'www/vue/dist/', 'dist/' );
        }
        if ( array_intersect( $steps, [ 'migrations', 'cache' ] ) ) {
            $protected[] = 'yii';
        }

        // Keep both sides of renames and preserve whitespace in Git paths.
        $incoming = explode( "\0", $this->git( 'diff', '--name-status', '-z', '--no-renames', $from, $rev, '--' ) );
        $changed = $blocked = [];
        for ( $i = 0; isset( $incoming[$i + 1] ); $i += 2 ) {
            $changed[$incoming[$i + 1]] = $incoming[$i];
        }
        foreach ( $changed as $path => $change ) {
            if ( $change === 'A' ) {
                // Include ignored and untracked obstacles without scanning all untracked files.
                $parts = explode( '/', (string) $path );
                $prefix = '';
                foreach ( $parts as $part ) {
                    $prefix = $prefix === '' ? $part : "$prefix/$part";
                    if ( ( $changed[$prefix] ?? null ) === 'D' ) {
                        break;
                    }
                    if ( is_link( $prefix ) || ( file_exists( $prefix ) && !is_dir( $prefix ) ) ) {
                        $blocked[$prefix] = true;
                        break;
                    }
                    if ( $prefix === (string) $path && is_dir( $prefix )
                        && $this->git( 'ls-files', '-z', '--others', '--', ':(literal)' . $prefix ) !== '' ) {
                        $blocked[$prefix] = true;
                    }
                }
            }
        }
        $status = $this->git( 'status', '--porcelain=v1', '-z', '--no-renames', '--untracked-files=no' );
        foreach ( explode( "\0", $status ) as $entry ) {
            if ( $entry === '' ) {
                continue;
            }
            $path = substr( $entry, 3 );
            $state = substr( $entry, 0, 2 );
            $manager = [ 'composer.lock' => 'composer', 'package-lock.json' => 'npm' ][$path] ?? null;
            if ( $allowRestore && $state === ' M' && in_array( $manager, $steps, true )
                && !is_link( $path ) && is_file( $path ) && $this->git( 'diff', '--summary', '--', $path ) === '' ) {
                $hash = hash_file( 'sha256', $path );
                if ( $hash !== false ) {
                    $restore[$path] = $hash;
                    continue;
                }
            }
            if ( isset( $changed[$path] ) || in_array( $path, $protected, true )
                || str_contains( $state, 'U' ) || in_array( $state, [ 'AA', 'DD' ], true ) ) {
                $blocked[$path] = true;
            }
            foreach ( $outputs as $prefix ) {
                if ( str_starts_with( $path, $prefix ) ) {
                    $blocked[$path] = true;
                }
            }
        }
        if ( $blocked ) {
            $message = 'Deployment blocked by local changes: ';
            $names = implode( ', ', array_keys( $blocked ) );
            $names = preg_replace( '/[\p{C}\p{Zl}\p{Zp}]/u', '?', $names ) ?? preg_replace( '/[^ -~]/', '?', $names );
            if ( strlen( $message . $names ) > 240 ) {
                $names = substr( $names, 0, 237 - strlen( $message ) );
                while ( !preg_match( '//u', $names ) ) {
                    $names = substr( $names, 0, -1 );
                }
                $names .= '…';
            }
            throw new RuntimeException( $message . $names );
        }
        return [ $restore, array_keys( $changed ) ];
    }

    private function deploymentDirectory( bool $create ): string {

        $home = realpath( getenv( 'HOME' ) ?: '.' );
        $root = getcwd();
        $error = 'Could not initialize deployment state. Check the worker home directory.';
        if ( !$home || !$root || str_starts_with( $home . '/', $root . '/' ) ) {
            throw new RuntimeException( $error );
        }
        $dir = $home;
        $parts = [ '.project-dashboard-locks', hash( 'sha256', $root ) ];
        if ( !$create ) {
            return $dir . '/' . implode( '/', $parts );
        }
        foreach ( $parts as $part ) {
            $dir .= '/' . $part;
            if ( str_starts_with( $dir . '/', $root . '/' ) || is_link( $dir )
                || ( !is_dir( $dir ) && !@mkdir( $dir, 0700 ) ) || ( fileperms( $dir ) & 0077 ) !== 0 ) {
                throw new RuntimeException( $error );
            }
        }
        return $dir;
    }

    private function markPending( string $action ): string {

        $path = $this->deploymentDirectory( true ) . '/pending-' . $action;
        if ( is_link( $path ) || ( !is_dir( $path ) && !@mkdir( $path, 0700 ) ) ) {
            throw new RuntimeException( 'Could not mark the operation as incomplete.' );
        }
        return $path;
    }

    public function confirmReport(): void {

        $path = $this->deploymentDirectory( false ) . '/pending-report';
        if ( is_dir( $path ) && !@rmdir( $this->deploymentDirectory( true ) . '/pending-report' ) ) {
            throw new RuntimeException( 'Could not confirm version report.' );
        }
    }

    private function restoreLocks( array $restore, string $from ): void {

        $dir = $this->deploymentDirectory( true );
        $error = 'Could not safely back up lockfiles.';
        $stamp = ( new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) ) )->format( 'Ymd-His-u' );
        foreach ( $restore as $file => $hash ) {
            $backup = "$dir/$stamp-$from-$file";
            $handle = @fopen( $backup, 'xb' );
            if ( !$handle ) {
                throw new RuntimeException( $error );
            }
            $source = null;
            try {
                $source = @fopen( $file, 'rb' );
                if ( !$source || !chmod( $backup, 0600 ) || stream_copy_to_stream( $source, $handle ) === false || !fsync( $handle )
                    || hash_file( 'sha256', $backup ) !== $hash ) {
                    throw new RuntimeException( $error );
                }
            } catch ( Throwable $failure ) {
                unlink( $backup );
                throw $failure;
            } finally {
                fclose( $handle );
                if ( is_resource( $source ) ) {
                    fclose( $source );
                }
            }
        }
        clearstatcache();
        foreach ( $restore as $file => $hash ) {
            if ( is_link( $file ) || !is_file( $file ) || hash_file( 'sha256', $file ) !== $hash
                || $this->git( 'status', '--porcelain=v1', '--', $file ) !== " M $file" ) {
                throw new RuntimeException( 'Lockfiles changed during backup. Prepare a new plan.' );
            }
        }
        $this->git( 'restore', '--source=' . $from, '--worktree', '--', ...array_keys( $restore ) );
        $this->gitAccess( $from, $from, array_keys( $restore ) );
        $entries = scandir( $dir, SCANDIR_SORT_DESCENDING ) ?: [];
        foreach ( array_keys( $restore ) as $file ) {
            $pattern = '/^\d{8}-\d{6}-\d{6}-[a-f0-9]{40}(?:[a-f0-9]{24})?-' . preg_quote( $file, '/' ) . '$/D';
            $copies = preg_grep( $pattern, $entries );
            foreach ( array_slice( $copies, 5 ) as $old ) {
                if ( !is_link( "$dir/$old" ) && is_file( "$dir/$old" ) && $old !== "$stamp-$from-$file" ) {
                    unlink( "$dir/$old" );
                }
            }
        }
    }

    private function inspectSvn( array &$task ): array {

        $repo = $this->policy['repo'];
        if ( $this->svn( 'info', '--show-item', 'url' ) !== $repo || $this->svn( 'status', '--quiet', '--ignore-externals' ) !== '' ) {
            throw new RuntimeException( 'SVN directory does not match the project or has local changes.' );
        }
        $from = $this->run( [ 'svnversion', '.' ], 'Could not determine SVN revision.' );
        $head = $this->svn( 'info', '--show-item', 'revision', '-r', 'HEAD', $repo );
        if ( !empty( $task['direct'] ) && preg_match( '/^[1-9][0-9]{0,15}$/D', $head ) ) {
            $task['base'] = $task['revision'] = $head;
        }
        $rev = $task['revision'];
        if ( !ctype_digit( $from ) || (int) $from > (int) $rev || $head !== $rev ) {
            throw new RuntimeException( 'SVN revision changed or the working copy has mixed revisions.' );
        }
        if ( $rev !== $task['base'] ) {
            $diff = $this->svn( 'diff', '--summarize', '-r', $task['base'] . ':' . $rev, $repo );
            $expected = array_map( static fn( $name ) => "$repo/$name", $task['locks'] );
            $changed = array_map( static fn( $line ) => preg_replace( '/^M +/', '', $line ), explode( "\n", $diff ) );
            if ( array_diff( $changed, $expected ) || array_diff( $expected, $changed ) ) {
                throw new RuntimeException( 'SVN changes differ from the plan.' );
            }
        }
        $listing = $this->svn( 'list', '-r', $rev, $repo );
        if ( strlen( $listing ) > 65000 ) {
            throw new RuntimeException( 'SVN file list too large.' );
        }
        $files = explode( "\n", $listing );
        $json = in_array( 'agent-workflows.json', $files, true ) ? $this->svn( 'cat', '-r', $rev, "$repo/agent-workflows.json" ) : null;
        return [ $from, $files, $json ];
    }

    private function revisionFile( array $task, string $file, int $limit ): string {

        $rev = $task['revision'];
        $args = $task['vcs'] === 'git'
            ? [ 'git', 'show', "$rev:$file" ]
            : [ 'svn', '--non-interactive', '--no-auth-cache', 'cat', '-r', $rev, $this->policy['repo'] . '/' . $file ];
        return $this->run( $args, "Could not read $file.", 90, $limit );
    }

    private function svnChanges( string $from, string $revision ): array {

        if ( $from === $revision ) {
            return [];
        }
        $summary = $this->svn( 'diff', '--summarize', '-r', "$from:$revision", $this->policy['repo'] );
        $paths = [];
        foreach ( array_filter( explode( "\n", $summary ), 'strlen' ) as $line ) {
            $url = trim( substr( $line, 8 ) );
            if ( str_starts_with( $url, $this->policy['repo'] . '/' ) ) {
                $paths[] = rawurldecode( substr( $url, strlen( $this->policy['repo'] ) + 1 ) );
            }
        }
        return $paths;
    }

    private function selectInstalls( array $steps, array $task, array $changed, array $restore ): array {

        // Inspection precedes the builder's lock commit. Include both planned and restored locks.
        $inputs = array_merge( $changed, $task['locks'], array_keys( $restore ) );
        $pending = array_intersect( $steps, [ 'composer', 'npm' ] ) ? $this->deploymentDirectory( false ) : null;
        $skip = [];
        if ( in_array( 'composer', $steps, true ) && !array_intersect( $inputs, [ 'composer.json', 'composer.lock' ] )
            && empty( $task['composerChanges'] )
            && is_file( 'vendor/composer/installed.json' ) && !is_dir( "$pending/pending-composer" ) ) {
            $skip[] = 'composer';
        }
        if ( in_array( 'npm', $steps, true )
            && !array_intersect( $inputs, [ 'package.json', 'package-lock.json', 'npm-shrinkwrap.json', '.npmrc' ] )
            && is_dir( 'node_modules' ) && !is_dir( "$pending/pending-npm" ) ) {
            $skip[] = 'npm';
        }
        $steps = array_values( array_diff( $steps, $skip ) );
        return $steps;
    }

    private function checkComposer( array $task ): void {

        $lock = json_decode( $this->revisionFile( $task, 'composer.lock', 16777216 ), true );
        if ( !is_array( $lock['packages'] ?? null ) || !is_array( $lock['packages-dev'] ?? [] ) ) {
            throw new RuntimeException( 'Invalid or oversized composer.lock.' );
        }
        $installed = [];
        if ( is_file( 'vendor/composer/installed.json' ) ) {
            $data = json_decode( file_get_contents( 'vendor/composer/installed.json' ), true );
            $installed = $data['packages'] ?? $data;
            if ( !is_array( $installed ) || !array_is_list( $installed ) ) {
                throw new RuntimeException( 'Could not read vendor/composer/installed.json.' );
            }
        }
        $target = array_column( array_merge( $lock['packages'], $lock['packages-dev'] ?? [] ), null, 'name' );
        $current = array_column( $installed, null, 'name' );
        $changed = $task['composerChanges'] ?? [];
        $version = static fn( $pkg ) => [ $pkg['version'] ?? null, $pkg['source']['reference'] ?? null, $pkg['dist']['reference'] ?? null ];
        foreach ( $target + $current as $name => $package ) {
            if ( isset( $target[$name], $current[$name] ) && !in_array( $name, $changed, true )
                && $version( $target[$name] ) === $version( $current[$name] ) ) {
                continue;
            }
            if ( !preg_match( '~^[a-z0-9][a-z0-9_.-]*/[a-z0-9][a-z0-9_.-]*$~iD', $name ) || strlen( $name ) > 140 ) {
                throw new RuntimeException( 'Invalid Composer package name.' );
            }
            if ( ( $package['type'] ?? null ) === 'metapackage' && !isset( $current[$name] ) ) {
                continue;
            }
            $path = "vendor/$name";
            $error = "Composer cannot modify $path. Check directory write permissions.";
            $parent = dirname( $path );
            while ( $parent !== '.' && !is_dir( $parent ) ) {
                $parent = dirname( $parent );
            }
            if ( !is_writable( $parent ) || !is_executable( $parent ) ) {
                throw new RuntimeException( $error );
            }
            if ( !is_dir( $path ) || is_link( $path ) ) {
                continue;
            }
            try {
                $dirs = new RecursiveDirectoryIterator( $path, FilesystemIterator::SKIP_DOTS );
                $tree = new RecursiveIteratorIterator( $dirs, RecursiveIteratorIterator::SELF_FIRST );
                if ( !is_writable( $path ) || !is_executable( $path ) ) {
                    throw new RuntimeException( $error );
                }
                foreach ( $tree as $entry ) {
                    if ( !$entry->isLink() && $entry->isDir() && ( !$entry->isWritable() || !$entry->isExecutable() ) ) {
                        throw new RuntimeException( $error );
                    }
                }
            } catch ( UnexpectedValueException ) {
                throw new RuntimeException( $error );
            }
        }
    }

    public function execute( array $task, callable $progress, bool $continuation = false ): array {

        foreach ( [ 'repo', 'branch', 'vcs' ] as $key ) {
            if ( $this->policy[$key] !== $task[$key] ) {
                throw new RuntimeException( 'Server repository or branch differs from dashboard settings.' );
            }
        }
        $git = $task['vcs'] === 'git';
        $direct = !empty( $task['direct'] );
        if ( $direct && ( $task['stage'] !== 'inspecting' || $task['workflow'] !== 'deploy' || $task['locks'] !== []
            || isset( $task['base'] ) || isset( $task['revision'] ) ) ) {
            throw new RuntimeException( 'Invalid direct deployment job.' );
        }
        foreach ( $direct ? [] : [ $task['base'], $task['revision'] ] as $revision ) {
            if ( !preg_match( $git ? '/^[a-f0-9]{40}(?:[a-f0-9]{24})?$/D' : '/^[1-9][0-9]{0,15}$/D', $revision ) ) {
                throw new RuntimeException( 'Invalid revision.' );
            }
        }
        if ( !in_array( $task['workflow'], $this->policy['workflows'], true )
            || array_diff( $task['locks'], [ 'composer.lock', 'package-lock.json' ] ) ) {
            throw new RuntimeException( 'Server policy disallows this workflow.' );
        }
        [ $from, $files, $json ] = $git ? $this->inspectGit( $task, $continuation ) : $this->inspectSvn( $task );
        if ( $task['workflow'] === 'update' && $from !== $task['base'] ) {
            throw new RuntimeException( 'Server revision differs. Choose “Update and deploy”.' );
        }
        $package = in_array( 'package.json', $files, true ) ? $this->revisionFile( $task, 'package.json', 4194304 ) : null;
        $rules = [];
        $steps = self::steps( $json ?? json_encode( (object) ( $this->policy['defaults'] ?? [] ) ), $files,
            $this->policy['allow'], $task['workflow'], $package, $rules );
        $bundles = [];
        foreach ( $rules as $step => $rule ) {
            if ( !isset( $rule['definition'] ) ) {
                continue;
            }
            if ( !$git || empty( $this->policy['path'] ) || empty( $task['action_version'] ) ) {
                throw new RuntimeException( 'Actions require Git, a managed account and an updated dashboard.' );
            }
            $bundle = $rule['definition'] + [ 'files' => [] ];
            foreach ( $bundle['watch'] as $path ) {
                $bundle['files'][$path] = $this->run( [ 'git', 'cat-file', 'blob', $task['revision'] . ':' . $path ],
                    "Cannot read action file $path.", 30, 65536 );
            }
            ActionBundle::digest( $bundle );
            $bundles[$step] = $bundle;
            if ( strlen( json_encode( $bundles, JSON_THROW_ON_ERROR ) ) > 196608 ) {
                throw new RuntimeException( 'Deployment actions exceed 192 KiB.' );
            }
        }
        // Keep the advertised options intact while checking only the build outputs we intend to modify.
        $inspectBuild = $task['stage'] === 'inspecting' ? ( $task['inspect_build'] ?? null )
            : ( isset( $task['selection'] ) && is_array( $task['selection'] ) ? in_array( 'build', $task['selection'], true ) : null );
        $protectedSteps = $inspectBuild === false ? array_diff( $steps, [ 'build' ] ) : $steps;
        $allowRestore = ( $task['restore_lock_files'] ?? false ) === true;
        [ $restore, $changed ] = $git
            ? $this->checkLocalFiles( $from, $task['revision'], $protectedSteps, $allowRestore )
            : [ [], $this->svnChanges( $from, $task['revision'] ) ];
        $steps = $this->selectInstalls( $steps, $task, $changed, $restore );
        $installed = (bool) array_intersect( $steps, [ 'composer', 'npm' ] );
        $options = self::options( $rules, array_unique( array_merge( $changed, $task['locks'], array_keys( $restore ) ) ), $installed );
        foreach ( $rules as $key => $rule ) {
            if ( $rule['auto'] && ( isset( $rule['onChange'] ) || isset( $rule['name'] ) )
                && is_dir( $this->deploymentDirectory( false ) . '/pending-' . $key ) ) {
                $options[$key]['enabled'] = true;
                $options[$key]['reason'] = 'Previous deployment incomplete';
            }
        }
        // Caches are shared by all projects for this user. Never enable cleanup through repository defaults or automatic selection.
        if ( ( $task['package_cache'] ?? false ) === true ) {
            if ( array_diff( [ 'npm', 'composer' ], $this->policy['allow'] ) ) {
                throw new RuntimeException( 'Clearing caches requires npm and Composer permissions.' );
            }
            $options['packageCache'] = [ 'enabled' => false, 'label' => '', 'reason' => 'Selected manually' ];
        }
        // Older dashboards require a trailing report in every plan.
        $retryReport = !$installed && is_dir( $this->deploymentDirectory( false ) . '/pending-report' );
        $options['report'] = [ 'enabled' => $installed || $retryReport || ( $task['optional_report'] ?? false ) !== true,
            'label' => '', 'reason' => $installed ? 'Installing packages'
                : ( $retryReport ? 'Previous version report incomplete' : 'Skipping package installation' ) ];
        $selected = $task['selection'] ?? array_keys( array_filter( $options, static fn( $option ) => $option['enabled'] ) );
        if ( !is_array( $selected ) || !array_is_list( $selected ) || count( $selected ) !== count( array_filter( $selected, 'is_string' ) )
            || array_diff( $selected, array_keys( $options ) ) ) {
            throw new RuntimeException( 'Selected action is not allowed.' );
        }
        $steps = array_merge( array_values( array_intersect( $steps, [ 'checkout', 'composer', 'npm' ] ) ),
            array_values( array_intersect( array_keys( $options ), $selected ) ) );
        if ( in_array( 'composer', $steps, true ) ) {
            $this->checkComposer( $task );
        }
        if ( $git && ( $restore || $from !== $task['revision'] ) && !is_file( __DIR__ . '/permissions.py' ) ) {
            throw new RuntimeException( 'Deployment permissions (ACL). Install permissions.py alongside SiteWorkflow.php.' );
        }
        $checks = array_intersect( $steps, [ 'composer', 'build' ] );
        if ( $task['stage'] === 'inspecting' && $inspectBuild !== null && isset( $rules['build'] ) ) {
            $checks = array_values( array_diff( $checks, [ 'build' ] ) );
            if ( $inspectBuild ) {
                $checks[] = 'build';
            }
        }
        if ( $checks && is_file( __DIR__ . '/permissions.py' ) ) {
            $problem = $this->run( [ '/usr/bin/python3', '-I', __DIR__ . '/permissions.py', '--preflight', ...$checks ],
                'Could not verify deployment permissions (ACL).' );
            if ( $problem !== '' ) {
                [ $reason, $path ] = explode( ' ', $problem, 2 ) + [ 1 => '' ];
                $message = match ( $reason ) {
                    'directory' => "Local directory $path is missing or is a symlink.",
                    'read' => "Project group cannot read or enter $path.",
                    'inherit' => "New files in $path may not inherit group read permissions.",
                    default => 'Could not check directories.',
                };
                throw new RuntimeException( "Deployment permissions (ACL). $message" );
            }
        }
        if ( $task['stage'] === 'inspecting' ) {
            return ( !empty( $task['action_version'] ) && $task['workflow'] !== 'update' ? [ 'bundles' => $bundles ] : [] )
                + ( $direct ? [ 'base' => $task['base'] ] : [] ) + compact( 'from', 'steps', 'restore' ) + ( !empty( $task['choices'] ) ? compact( 'options' ) : [] );
        }
        if ( $task['stage'] !== 'deploying' || $steps !== $task['steps'] || $from !== $task['from']
            || $restore !== ( $task['restore'] ?? [] ) ) {
            throw new RuntimeException( 'Server or actions changed after approval.' );
        }
        $authorize = function ( string $step, bool $consume ) use ( $task, $bundles ): array {
            $hash = ActionBundle::digest( $bundles[$step] );
            $response = sendSite( $this->policy, [
                'job' => $task['job'], 'verifyAction' => $step, 'hash' => $hash, 'consume' => $consume,
            ] );
            if ( ( $response['allowed'] ?? false ) !== true ) {
                throw new RuntimeException( "Unapproved command $step. Review server commands and deploy again." );
            }
            return [ $hash, $response['receipt'] ?? [] ];
        };
        $rev = $task['revision'];
        foreach ( $steps as $step ) {
            if ( isset( $bundles[$step] ) ) {
                $authorize( $step, false );
            } elseif ( str_starts_with( $step, 'service:' ) ) {
                $this->service( substr( $step, 8 ), $task['job'], false );
            }
        }
        $pending = [];
        foreach ( $steps as $step ) {
            if ( $step === 'report' ) {
                break;
            }
            $progress( $step );
            if ( $step === 'checkout' ) {
                // HEAD can advance before conditional actions finish. Retry only unfinished actions.
                foreach ( $steps as $action ) {
                    if ( !in_array( $action, [ 'composer', 'npm' ], true ) && !isset( $rules[$action]['onChange'] )
                        && !isset( $rules[$action]['definition'] ) && !isset( $rules[$action]['name'] ) ) {
                        continue;
                    }
                    $pending[$action] = $this->markPending( $action );
                }
                if ( $git ) {
                    if ( $restore ) {
                        if ( $this->git( 'rev-parse', 'HEAD' ) !== $from ) {
                            throw new RuntimeException( 'Server revision changed.' );
                        }
                        $this->restoreLocks( $restore, $from );
                        $progress( 'checkout', true );
                    }
                    $this->git( 'merge', '--ff-only', '--no-autostash', '--no-overwrite-ignore', $rev );
                    if ( $this->git( 'rev-parse', 'HEAD' ) !== $rev ) {
                        throw new RuntimeException( 'Could not verify Git revision.' );
                    }
                    if ( $from !== $rev ) {
                        $this->gitAccess( $from, $rev );
                    }
                } else {
                    $this->svn( 'update', '--ignore-externals', '--accept', 'postpone', '-r', $rev );
                    if ( $this->run( [ 'svnversion', '.' ], 'SVN check failed.' ) !== $rev ) {
                        throw new RuntimeException( 'SVN conflict or revision mismatch.' );
                    }
                }
                continue;
            }
            if ( isset( $bundles[$step] ) ) {
                ActionBundle::run( $bundles[$step], ...$authorize( $step, true ) );
            } elseif ( str_starts_with( $step, 'service:' ) ) {
                $this->service( substr( $step, 8 ), $task['job'], true );
            } elseif ( $step === 'packageCache' ) {
                $this->clearPackageCaches();
            } else {
                $this->executeCommand( $step );
            }
            // The account worker sends the report separately, after all deployment steps succeed.
            if ( in_array( $step, [ 'composer', 'npm' ], true ) && in_array( 'report', $steps, true ) ) {
                $this->markPending( 'report' );
            }
            if ( isset( $pending[$step] ) && !@rmdir( $pending[$step] ) ) {
                throw new RuntimeException( 'Could not confirm completion.' );
            }
        }
        return [ 'installed' => $rev ];
    }

    private function clearPackageCaches(): void {

        $home = getenv( 'HOME' );
        if ( !$home || $home === '/' || realpath( $home ) !== $home ) {
            throw new RuntimeException( 'Could not locate the home directory for this user.' );
        }
        $npm = "$home/.npm";
        $composer = "$home/.cache/composer";
        foreach ( [ $npm, "$npm/_cacache", "$home/.cache", $composer ] as $path ) {
            if ( is_link( $path ) || ( file_exists( $path ) && realpath( $path ) !== $path ) ) {
                throw new RuntimeException( 'Cache path cannot be a symlink.' );
            }
        }
        // Keep project .npmrc and composer.json out of cache path resolution.
        if ( is_dir( "$npm/_cacache" ) ) {
            $this->run( [ 'npm', 'cache', 'clean', '--force', "--cache=$npm" ],
                'Could not clear the npm cache.', 300, cwd: '/' );
        }
        if ( is_dir( $composer ) ) {
            $this->run( [ 'env', "COMPOSER_CACHE_DIR=$composer", 'composer', 'clear-cache', '--no-plugins', '--no-scripts', '--no-interaction' ],
                'Could not clear the Composer cache.', 300, cwd: '/' );
        }
    }

    private function executeCommand( string $step ): void {

        $args = match ( $step ) {
            'composer' => [ 'composer', 'install', '--no-interaction', '--no-progress', '--no-plugins', '--no-scripts' ],
            'npm' => [ 'npm', 'ci', '--ignore-scripts', '--no-audit', '--no-fund' ],
            'build' => [ 'npm', '--ignore-scripts', 'run', 'build' ],
            'migrations' => [ PHP_BINARY, 'yii', 'migrate', '--interactive=0' ],
            'cache' => [ PHP_BINARY, 'yii', 'cache/flush-all', '--interactive=0' ],
        };
        $outputs = match ( $step ) {
            'composer' => [ 'vendor' ],
            'build' => [ 'assets/vue/dist', 'www/vue/dist' ],
            default => [],
        };
        $this->runStep( $step, $args, $outputs );
    }

    private function gitAccess( string $from, string $rev, array $locks = [] ): void {

        $this->run( [ '/usr/bin/python3', '-I', __DIR__ . '/permissions.py', '--git', $from, $rev, ...$locks ],
            'Deployment permissions (ACL). Could not ensure project group read access after Git.' );
    }

    private function runStep( string $step, array $args, array $outputs ): void {

        clearstatcache();
        $previous = null;
        foreach ( $outputs as $path ) {
            if ( is_dir( $path ) && realpath( $path ) === getcwd() . '/' . $path
                && ( fileperms( $path ) & 02050 ) === 02050 && filegroup( $path ) === filegroup( '.' )
                && filegroup( '.' ) && function_exists( 'posix_getegid' ) && filegroup( '.' ) !== posix_getegid() ) {
                // Archive extractors can apply the process umask again after creating files.
                $previous = umask( 0027 );
                break;
            }
        }
        try {
            $this->run( $args, "Step failed: $step. Check the website and server log.", 600 );
        } finally {
            if ( $previous !== null ) {
                umask( $previous );
            }
        }
        if ( $outputs && is_file( __DIR__ . '/permissions.py' ) ) {
            $paths = implode( ', ', $outputs );
            $this->run( [ '/usr/bin/python3', '-I', __DIR__ . '/permissions.py', '--check', $step ],
                "Could not verify project group read access after $step ($paths). Check “Deployment permissions (ACL)”." );
        }
    }
}
