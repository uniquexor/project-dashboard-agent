<?php
declare(strict_types=1);

require_once __DIR__ . '/SiteClient.php';

function accountCommand( array $args ): ?string {

    $process = proc_open( $args, [ [ 'file', '/dev/null', 'r' ], [ 'pipe', 'w' ], [ 'file', '/dev/null', 'w' ] ], $pipes );
    if ( !$process ) {
        return null;
    }
    $output = stream_get_contents( $pipes[1], 4096 );
    fclose( $pipes[1] );
    return proc_close( $process ) === 0 ? trim( $output ) : null;
}

function githubName( string $repo ): ?string {

    return preg_match( '~^(?:git@github\.com:|https://github\.com/)([\w.-]+/[\w.-]+)$~D', $repo, $match )
        ? preg_replace( '/\.git$/D', '', $match[1] ) : null;
}

function accountProject( array $config, array $project, array &$status ): ?array {

    $id = (int) $project['id'];
    $path = $project['path'];
    $status = [ 'path' => $path, 'repo' => $project['repo'], 'problem' => 'path' ];
    $local = $config['projects'][$id] ?? [];
    if ( !str_starts_with( $path . '/', $config['root'] . '/' ) || realpath( $path ) !== $path
        || !is_file( "$path/yii" ) || !chdir( $path ) ) {
        return null;
    }
    $status['problem'] = 'report';
    $reporter = [ PHP_BINARY, __DIR__ . '/../report-worker.php' ];
    $params = !empty( $local['params'] ) ? [ '--params' ] : [];
    if ( accountCommand( [ ...$reporter, 'check', ...$params ] ) !== "Project #$id" ) {
        return null;
    }
    $status['problem'] = null;
    $work = [ 'root' => $path, 'reporter' => [ ...$reporter, ...$params ] ];
    $allow = $local['allow'] ?? $config['allow'];
    $status['packageCache'] = !array_diff( [ 'npm', 'composer' ], $allow );
    if ( !$project['deploy'] ) {
        return $work;
    }
    $status['problem'] = 'repo';
    $git = $project['vcs'] === 'git';
    $repo = $project['repo'];
    $github = githubName( $repo );
    $origin = $local['repo'] ?? accountCommand( $git ? [ 'git', 'remote', 'get-url', 'origin' ]
        : [ 'svn', 'info', '--show-item', 'url' ] );
    $branch = $git ? ( $local['branch'] ?? accountCommand( [ 'git', 'branch', '--show-current' ] ) ) : '';
    if ( $branch !== $project['branch'] || ( $origin !== $repo && ( !$github || githubName( (string) $origin ) !== $github ) ) ) {
        return $work;
    }
    $ssh = 'ssh -o BatchMode=yes -o StrictHostKeyChecking=yes';
    $source = $repo;
    if ( $git && $github && empty( $local['existingAccess'] ) ) {
        $status['problem'] = 'key';
        $key = $local['identity'] ?? $config['keys'] . '/' . $id . '-' . hash( 'sha256', $github );
        if ( !is_file( $key ) && ( isset( $local['identity'] )
            || accountCommand( [ 'ssh-keygen', '-q', '-t', 'ed25519', '-N', '', '-C', "dashboard-read-$id", '-f', $key ] ) === null ) ) {
            return $work;
        }
        $public = @file_get_contents( "$key.pub" );
        if ( !$public || !preg_match( '~^(ssh-ed25519 [a-zA-Z0-9+/]{68})(?: |$)~', $public, $match ) ) {
            return $work;
        }
        $status['key'] = $match[1];
        $ssh .= ' -o IdentitiesOnly=yes -i ' . escapeshellarg( $key );
        if ( isset( $config['knownHosts'] ) ) {
            $ssh .= ' -o CheckHostIP=no -o UserKnownHostsFile=' . escapeshellarg( $config['knownHosts'] );
        }
        $source = "git@github.com:$github.git";
    }
    $status['problem'] = null;
    $status['actions'] = SiteWorkflow::available( $local['allow'] ?? $config['allow'], $local['defaults'] ?? [] );
    return $work + [
        'project' => $id, 'ssh' => $ssh, 'url' => $config['dashboard'] . '/api/worker/site?id=' . $id, 'path' => $path, 'token' => $config['token'],
        'repo' => $repo, 'source' => $source, 'vcs' => $project['vcs'], 'branch' => $branch,
        'allow' => $local['allow'] ?? $config['allow'], 'defaults' => $local['defaults'] ?? [],
        'workflows' => $config['workflows'],
    ];
}

function accountTask( array $work, bool $deploy ): void {

    if ( !chdir( $work['root'] ) ) {
        throw new RuntimeException();
    }
    if ( $deploy ) {
        putenv( 'GIT_SSH_COMMAND=' . $work['ssh'] );
        runSite( $work );
        return;
    }
    $result = accountCommand( $work['reporter'] );
    if ( $result === null ) {
        throw new RuntimeException();
    }
    // A successful poll with no assigned task produces no output.
    if ( $result === 'reporter/send finished.' ) {
        ( new SiteWorkflow( $work ) )->confirmReport();
    }
}

if ( PHP_SAPI !== 'cli' || !isset( $argv[1] ) || accountCommand( [ '/usr/bin/id', '-u' ] ) === '0' ) {
    exit( 1 );
}
umask( 0077 );
$config = json_decode( file_get_contents( $argv[1] ), true, 8, JSON_THROW_ON_ERROR );
if ( !preg_match( '~^https://[a-z0-9.:-]+$~iD', $config['dashboard'] ) || !preg_match( '/^[a-f0-9]{64}$/D', $config['token'] )
    || accountCommand( [ '/usr/bin/id', '-un' ] ) !== $config['username'] || realpath( $config['root'] ) !== $config['root'] ) {
    exit( 1 );
}
if ( ( $argv[2] ?? '' ) === 'pair' ) {
    echo hash( 'sha256', $config['token'] ), PHP_EOL;
    exit;
}
$lock = fopen( $argv[1], 'r' );
if ( !$lock || !flock( $lock, LOCK_EX | LOCK_NB ) ) {
    exit( 1 );
}
putenv( 'GIT_TERMINAL_PROMPT=0' );
$daemon = ( $argv[2] ?? '' ) === 'serve';
$client = [ 'url' => $config['dashboard'] . '/api/worker/account', 'token' => $config['token'] ];
$status = $running = $cache = [];
$delay = 4;
do {
    try {
        foreach ( $running as $id => $pid ) {
            if ( pcntl_waitpid( $pid, $exit, WNOHANG ) !== 0 ) {
                unset( $running[$id] );
            }
        }
        $reply = sendSite( $client, [ 'status' => $status, 'component' => [
            'version' => '1.2.1', 'protocol' => 2, 'capabilities' => [ 'deploy', 'deploy.direct', 'report', 'cache.clear', 'actions.v1' ],
        ] ] );
        $projects = $reply['projects'];
        $active = !empty( $reply['active'] ) || $running;
        $status = [];
        foreach ( $projects as $project ) {
            $id = (int) $project['id'];
            // A finished deployment can still owe receipts even if its reporter no longer starts.
            if ( $project['deploy'] && !isset( $running[$id] ) ) {
                $receipt = [
                    'url' => $config['dashboard'] . '/api/worker/site?id=' . $id, 'token' => $config['token'],
                    'path' => $project['path'], 'root' => $project['path'],
                ];
                if ( is_file( SiteProgress::path( $receipt ) ) ) {
                    try {
                        ( new SiteProgress( $receipt, sendSite(...) ) )->flush();
                    } catch ( Throwable ) {
                        fwrite( STDERR, "Project #$id could not deliver deployment progress.\n" );
                    }
                    continue;
                }
            }
            $deploy = $project['run'];
            $requested = $deploy || $project['refresh'];
            $active = $active || $requested;
            $signature = json_encode( $project );
            if ( !$requested && ( $cache[$id]['expires'] ?? 0 ) > time() && $cache[$id]['signature'] === $signature ) {
                $status[$id] = $cache[$id]['status'];
                continue;
            }
            $entry = [];
            $work = accountProject( $config, $project, $entry );
            $status[$id] = $entry;
            $cache[$id] = [ 'expires' => time() + 120, 'signature' => $signature, 'status' => $entry ];
            if ( !$requested || isset( $running[$id] ) || !$work || ( $deploy && !isset( $work['ssh'] ) ) ) {
                continue;
            }
            if ( $daemon && function_exists( 'pcntl_fork' ) ) {
                $pid = pcntl_fork();
                if ( $pid < 0 ) {
                    throw new RuntimeException();
                }
                if ( $pid > 0 ) {
                    $running[$id] = $pid;
                    continue;
                }
                try {
                    accountTask( $work, $deploy );
                    exit;
                } catch ( Throwable ) {
                    fwrite( STDERR, "Project #$id could not complete its task.\n" );
                    exit( 1 );
                }
            }
            accountTask( $work, $deploy );
        }
        $delay = $active ? 1 : min( 4, $delay * 2 );
        if ( !$daemon ) {
            sendSite( $client, [ 'status' => $status ] );
        }
    } catch ( Throwable ) {
        $delay = min( 30, max( 4, $delay * 2 ) );
        fwrite( STDERR, "Worker request failed for this user.\n" );
        if ( !$daemon ) {
            exit( 1 );
        }
    }
    if ( $daemon ) {
        sleep( $delay );
    }
} while ( $daemon );
