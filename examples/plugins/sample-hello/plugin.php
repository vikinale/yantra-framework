<?php

declare(strict_types=1);

/*
 * Sample plugin: adds one web page, one view, one hook listener and one
 * service. Copy this folder into plugins/ of a Yantra project, then run
 * `yantra plugin:install sample-hello` and `yantra plugin:enable sample-hello`.
 */
return [
    'slug'        => 'sample-hello',
    'name'        => 'Sample Hello',
    'version'     => '1.0.0',
    'description' => 'Minimal plugin that shows every contribution point.',
    'namespace'   => 'SampleHello\\',

    'requires' => [
        'yantra' => '>=0.1.0',
        'php'    => '>=8.0',
    ],

    'routes'  => ['web' => 'routes/web.php'],
    'di'      => 'config/di.php',
    'hooks'   => 'hooks.php',
    'views'   => ['sample-hello' => 'views'],
    'lang'    => 'lang',

    'install'   => 'SampleHello\\Lifecycle\\Install',
    'enable'    => 'SampleHello\\Lifecycle\\Enable',
    'disable'   => 'SampleHello\\Lifecycle\\Disable',
    'uninstall' => 'SampleHello\\Lifecycle\\Uninstall',

    'extra' => [
        'nav' => [['label' => 'Hello', 'href' => '/sample-hello']],
    ],
];
