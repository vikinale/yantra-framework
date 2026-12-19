<?php

declare(strict_types=1);

add_action('sample_hello.greet', static function (string $name): void {
    // Listener for the sample event. Keep listeners fail-safe.
});
