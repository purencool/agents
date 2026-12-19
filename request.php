<?php

/**
 * Agent Command Shim
 *
 * A PHP bridge that reads a JSON payload from stdin, extracts a Laravel
 * artisan command and its configuration, then executes the command and
 * returns structured JSON output.
 *
 * Design Goals:
 *   - Single entry point for all pnc:agent:* commands
 *   - Command-agnostic: add new commands without changing this file
 *   - Structured JSON output for easy parsing by other services
 *   - Reads JSON from stdin, writes JSON to stdout
 *
 * Usage:
 *   # Write your payload to a file
 *   cat > /tmp/payload.json << 'EOF'
 *   {
 *     "command": "pnc:agent:social:generate",
 *     "config": {
 *       "title": "Water Boy Movie Post",
 *       "description": "...",
 *       ...
 *     }
 *   }
 *   EOF
 *
 *   # Run the shim
 *   php request.php < /tmp/payload.json
 *
 * Output (success):
 *   {
 *     "success": true,
 *     "exit_code": 0,
 *     "output": "Social content generated and saved."
 *   }
 *
 * Output (failure):
 *   {
 *     "success": false,
 *     "exit_code": 1,
 *     "error": "Missing \"command\" field."
 *   }
 *
 * Payload Schema:
 *   {
 *     "command": string,   // Required. The artisan command to run (e.g., "pnc:agent:blog:generate")
 *     "config": object     // Required. The configuration object passed to the artisan command.
 *   }
 *
 */

require __DIR__ . '/vendor/autoload.php';

$app = require __DIR__ . '/bootstrap/app.php';

$kernel = $app->make(Illuminate\Contracts\Console\Kernel::class);

// --------------------------------------------------------------------------
// Read and parse JSON payload from stdin
// --------------------------------------------------------------------------
$raw = file_get_contents('php://stdin');
$payload = json_decode($raw, true);

if (json_last_error() !== JSON_ERROR_NONE || empty($payload)) {
    echo json_encode([
        'success'   => false,
        'exit_code' => 1,
        'error'     => 'Invalid JSON on stdin.'
    ]) . PHP_EOL;
    exit(1);
}

// --------------------------------------------------------------------------
// Validate required fields
// --------------------------------------------------------------------------
$command = $payload['command'] ?? null;
$config  = $payload['config']  ?? null;

if (!$command) {
    echo json_encode([
        'success'   => false,
        'exit_code' => 1,
        'error'     => 'Missing "command" field.'
    ]) . PHP_EOL;
    exit(1);
}

if ($config === null) {
    echo json_encode([
        'success'   => false,
        'exit_code' => 1,
        'error'     => 'Missing "config" field.'
    ]) . PHP_EOL;
    exit(1);
}

// --------------------------------------------------------------------------
// Serialize config and execute the artisan command
// --------------------------------------------------------------------------
$configJson = json_encode($config, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

$output = new Symfony\Component\Console\Output\BufferedOutput;
$exitCode = $kernel->handle(
    new Symfony\Component\Console\Input\ArrayInput([
        'command' => $command,
        'config'  => $configJson,
    ]),
    $output
);

// --------------------------------------------------------------------------
// Return structured JSON response
// --------------------------------------------------------------------------
echo json_encode([
    'success'   => $exitCode === 0,
    'exit_code' => $exitCode,
    'output'    => trim($output->fetch()),
]);

$kernel->terminate(
    new Symfony\Component\Console\Input\ArrayInput(['command' => $command]),
    $exitCode
);
exit($exitCode);
