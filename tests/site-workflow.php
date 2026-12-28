<?php
    require __DIR__ . '/../bin/agent/SiteWorkflow.php';

    foreach ( [
        'private-path: Permission denied (publickey).' => 'SSH',
        'fatal: couldn\'t find remote ref private-path' => 'branch',
        'fatal: detected dubious ownership in private-path' => 'owner',
        'Host key verification failed. private-path' => 'known_hosts',
    ] as $stderr => $expected ) {
        $hint = SiteWorkflow::gitHint( $stderr, 128 );
        if ( !str_contains( $hint, $expected ) || str_contains( $hint, 'private-path' ) || strlen( $hint ) > 180 ) {
            throw new Exception( 'Unsafe or incorrect Git hint' );
        }
    }
    if ( SiteWorkflow::gitHint( 'private-path', 128 ) !== '' ) {
        throw new Exception( 'Unexpected Git diagnostic' );
    }

    $files = [ 'composer.json', 'composer.lock', 'package.json', 'package-lock.json' ];
    $all = [ 'checkout', 'composer', 'npm', 'build', 'migrations', 'cache', 'report' ];
    $config = '{"build":true,"migrations":true,"cache":true}';
    $package = '{"scripts":{"build":"vite build"}}';
    $basic = [ 'checkout', 'composer', 'npm', 'report' ];
    foreach ( [ 'update', 'deploy', 'combined' ] as $workflow ) {
        $steps = SiteWorkflow::steps( $config, $files, $all, $workflow, $package );
        $expected = $workflow === 'update' ? array_values( array_diff( $all, [ 'migrations' ] ) ) : $all;
        if ( $steps !== $expected ) {
            throw new Exception( $workflow );
        }
        $automatic = array_values( array_diff( $expected, [ 'cache' ] ) );
        if ( SiteWorkflow::steps( '{}', $files, $all, $workflow, $package ) !== $automatic
            || SiteWorkflow::steps( '{"cache":true}', $files, $all, $workflow, $package ) !== $expected
            || SiteWorkflow::steps( '{"migrations":false}', $files, $all, $workflow, $package ) !== [ 'checkout', 'composer', 'npm', 'build', 'report' ] ) {
            throw new Exception( "Wrong migration plan: $workflow" );
        }
        if ( SiteWorkflow::steps( '{"build":false}', $files, $basic, $workflow, $package ) !== $basic
            || SiteWorkflow::steps( '{}', $files, $basic, $workflow, '{}' ) !== $basic
            || SiteWorkflow::steps( '{}', $files, $basic, $workflow, '{"scripts":{"build":" "}}' ) !== $basic ) {
            throw new Exception( "Wrong automatic build plan: $workflow" );
        }
        try {
            SiteWorkflow::steps( '{}', $files, $basic, $workflow, $package );
            throw new Exception( 'Automatic build bypassed local permission' );
        } catch ( RuntimeException $error ) {
            if ( !str_contains( $error->getMessage(), 'disallows these actions: build' ) ) {
                throw $error;
            }
        }
    }
    foreach ( [ [ '{}', '{' ], [ '{"build":true}', '{}' ], [ '{"build":null}', $package ], [ '{"migrations":null}', $package ] ] as [ $json, $manifest ] ) {
        try {
            SiteWorkflow::steps( $json, $files, $all, 'deploy', $manifest );
            throw new Exception( 'Invalid workflow configuration accepted' );
        } catch ( RuntimeException ) {
        }
    }
    foreach ( [ '[]', '{', '{"afterDeploy":["yii cache/flush-all"]}', '{"build":"true"}',
        '{"cache":"rm"}', '{"build":true}', '{"migrations":true}' ] as $json ) {
        try {
            SiteWorkflow::steps( $json, $files, $basic, 'deploy', '{}' );
            throw new Exception( "Unexpected acceptance of $json" );
        } catch ( RuntimeException ) {
        }
    }
    $rules = [];
    $json = '{"build":{"onChange":["assets/**","*.js"]},"migrations":{"auto":false},"cache":false,
        "services":[{"name":"queue.service","label":"Queue","onChange":["**/*.php"]},{"name":"ws.service"}]}';
    SiteWorkflow::steps( $json, $files, $all, 'deploy', $package, $rules );
    foreach ( [
        [ [], false, [] ],
        [ [], true, [ 'service:ws.service' ] ],
        [ [ 'assets/vue/main.js', 'src/jobs/worker.php' ], false, [ 'build', 'service:queue.service', 'service:ws.service' ] ],
        [ [ 'file.php', 'deep/main.js' ], false, [ 'service:queue.service', 'service:ws.service' ] ],
        [ [ 'vite.config.js' ], false, [ 'build', 'service:ws.service' ] ],
    ] as [ $paths, $installed, $expected ] ) {
        $options = SiteWorkflow::options( $rules, $paths, $installed );
        if ( array_keys( array_filter( $options, static fn( $rule ) => $rule['enabled'] ) ) !== $expected
            || !isset( $options['migrations'] ) || isset( $options['cache'] ) ) {
            throw new Exception( 'Incorrect conditional steps' );
        }
    }
    SiteWorkflow::steps( $json, $files, $all, 'update', $package, $rules );
    if ( array_keys( $rules ) !== [ 'build' ] ) {
        throw new Exception( 'Dependency update included a deployment-only step' );
    }
    foreach ( [ '{"build":{"onChange":[]}}', '{"cache":{"onChange":["../file"]}}', '{"build":{"auto":null}}',
        '{"services":[{"name":"*.service"}]}', '{"services":[{"name":"foo.service","exec":"abc"}]}',
        '{"services":[{"name":"one.service"},{"name":"one.service"}]}', '{"services":[{"name":"../foo.service"}]}' ] as $json ) {
        try {
            SiteWorkflow::steps( $json, $files, $all, 'deploy', $package );
            throw new Exception( 'Unsafe rule accepted' );
        } catch ( RuntimeException ) {
        }
    }
    $action = [ 'id' => 'upload', 'command' => [ '/bin/sh', 'publish.sh' ], 'watch' => [ 'publish.sh' ],
        'onChange' => [ 'worker.py' ] ];
    $json = json_encode( [ 'actions' => [ $action ] ] );
    SiteWorkflow::steps( $json, [], $all, 'deploy', null, $rules );
    $key = 'action:upload';
    if ( SiteWorkflow::options( $rules, [ 'other' ], true )[$key]['enabled']
        || !SiteWorkflow::options( $rules, [ 'worker.py' ], false )[$key]['enabled'] ) {
        throw new Exception( 'Command condition ignored' );
    }
    $bundle = $rules[$key]['definition'] + [ 'files' => [ 'publish.sh' => "exit 0\n" ] ];
    $digest = ActionBundle::digest( $bundle );
    if ( PHP_OS_FAMILY === 'Linux' ) {
        ActionBundle::run( $bundle, $digest );
    }
    $bundle['files']['publish.sh'] .= "\n";
    try {
        ActionBundle::run( $bundle, $digest );
        throw new Exception( 'Modified command ran' );
    } catch ( RuntimeException ) {}
    SiteWorkflow::steps( $json, [], $all, 'update', null, $rules );
    if ( isset( $rules[$key] ) ) {
        throw new Exception( 'Command enabled on dependency update' );
    }
    foreach ( [ [ 'watch' => [ '../out' ] ], [ 'timeout' => 0 ], [ 'command' => 'shell string' ] ] as $invalid ) {
        try {
            ActionBundle::definition( $invalid + $action );
            throw new Exception( 'Invalid command accepted' );
        } catch ( RuntimeException ) {}
    }
    echo "Workflow policy OK\n";
