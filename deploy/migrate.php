<?php

use Illuminate\Contracts\Console\Kernel as ConsoleKernel;

require __DIR__.'/../vendor/autoload.php';

$app = require __DIR__.'/../bootstrap/app.php';
$kernel = $app->make(ConsoleKernel::class);
$kernel->bootstrap();
$database = $app->make('db')->connection();
$migrationLockId = 73190426011;

// Prevent concurrent Vercel cold starts from applying the same migration together.
$database->select('SELECT pg_advisory_lock(?)', [$migrationLockId]);

try {
    $status = $kernel->call('migrate', ['--force' => true]);
    fwrite(STDOUT, $kernel->output());

    $bootstrapUsername = getenv('OGAMI_BOOTSTRAP_USERNAME');
    if ($status === 0 && is_string($bootstrapUsername) && $bootstrapUsername !== '' && getenv('OGAMI_BOOTSTRAP_PASSWORD')) {
        $status = $kernel->call('ogami:user', [
            'username' => $bootstrapUsername,
            '--name' => getenv('OGAMI_BOOTSTRAP_NAME') ?: $bootstrapUsername,
            '--from-env' => true,
        ]);
        fwrite(STDOUT, $kernel->output());
    }
} finally {
    $database->select('SELECT pg_advisory_unlock(?)', [$migrationLockId]);
}

exit($status);
