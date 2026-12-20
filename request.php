<?php

/**
 * Agent Command bridge
 *
 * A PHP bridge that reads a JSON payload from a file or stdin, extracts a
 * Laravel artisan command and its request configuration, validates the
 * request against a doc schema (when specified), then executes the command
 * and returns structured JSON output.
 *
 * -----------------------------------------------------------------------
 * Features
 * -----------------------------------------------------------------------
 *
 *   • Single entry point for all pnc:agent:* commands
 *   • Command-agnostic: add new commands by dropping a folder into docs/requests/
 *   • Structured JSON output for easy parsing by other services
 *   • Built-in help system that reads from docs/ — no hardcoded values
 *   • Schema validation via optional "schema" key in payload
 *   • Extensive request logging to storage/logs/request_build/
 *   • Reads JSON from a file argument or piped stdin
 *
 * -----------------------------------------------------------------------
 * Directory Structure
 * -----------------------------------------------------------------------
 *
 *   docs/
 *   ├── requests/
 *   │   ├── agent_request/
 *   │   │   └── agent-request.json              ← base schema (shared fields)
 *   │   ├── all_workflows/
 *   │   ├── social/
 *   │   │   ├── example/
 *   │   │   │   └── social-payload.json
 *   │   │   ├── social.md
 *   │   │   └── social-request.json
 *   │   └── blog/
 *   │       ├── example/
 *   │       │   └── blog-payload.json
 *   │       ├── blog.md
 *   │       └── blog-request.json
 *   └── schemas/
 *       └── agent-request.json
 *
 *   storage/
 *   └── logs/
 *       └── request_build/
 *           ├── 2026-12-20_0007.log
 *           ├── 2026-12-20_0009.log
 *           └── ...
 *
 * Each command is a self-contained folder under docs/requests/.
 * To add a new command, create a folder with:
 *   - {name}-request.json   (schema)
 *   - {name}.md             (human-readable docs)
 *   - example/{name}-payload.json  (example payload)
 *
 * The help system and validator pick them up automatically.
 *
 * -----------------------------------------------------------------------
 * Logging
 * -----------------------------------------------------------------------
 *
 * Every non-help invocation produces a log file in storage/logs/request_build/
 * named with the format: {Y-m-d}_{Hi}.log
 *
 * Example: 2026-12-20_0007.log
 *
 * Each log file contains:
 *   - Timestamp of the request
 *   - Input source (file path or stdin)
 *   - Raw payload (pretty-printed JSON)
 *   - Schema used for validation (if any)
 *   - Validation result (pass/fail + details)
 *   - Artisan command executed
 *   - Artisan output
 *   - Exit code
 *   - Total execution time
 *
 * -----------------------------------------------------------------------
 * Usage
 * -----------------------------------------------------------------------
 *
 *   # Run a command from a payload file
 *   php request.php ./shim.json
 *
 *   # Run a command via stdin
 *   php request.php < ./shim.json
 *
 *   # Show available commands
 *   php request.php help
 *
 *   # Show docs for a specific command
 *   php request.php help social
 *
 *   # Show the JSON schema for a command
 *   php request.php help social schema
 *
 *   # Show an example payload for a command
 *   php request.php help social example
 *
 * -----------------------------------------------------------------------
 * Payload Schema
 * -----------------------------------------------------------------------
 *
 *   {
 *     "schema":  string,   // Optional. Key to docs/requests/{key}/{key}-request.json
 *     "command": string,   // Required. The artisan command to run.
 *     "request": object    // Required. Configuration for the command.
 *   }
 *
 *   The "schema" key is optional. When present, the request is validated
 *   against docs/requests/{schema}/{schema}-request.json before dispatch.
 *   When absent, validation is skipped and the command dispatches as-is.
 *
 *   The "request" object is passed as the "data" argument to the artisan
 *   command (JSON-encoded string).
 *
 * -----------------------------------------------------------------------
 * Output (success)
 * -----------------------------------------------------------------------
 *
 *   {
 *     "success": true,
 *     "exit_code": 0,
 *     "output": "Content generated and saved."
 *   }
 *
 * -----------------------------------------------------------------------
 * Output (failure — validation)
 * -----------------------------------------------------------------------
 *
 *   {
 *     "success": false,
 *     "exit_code": 1,
 *     "error": "Validation failed:",
 *     "details": [
 *       "Missing required field: 'domains' (in Track)"
 *     ]
 *   }
 *
 * -----------------------------------------------------------------------
 * Output (failure — missing fields)
 * -----------------------------------------------------------------------
 *
 *   {
 *     "success": false,
 *     "exit_code": 1,
 *     "error": "Missing \"command\" field."
 *   }
 *
 * @author  PncAgentics
 * @package Agent Shim
 * @version 2.2.0
 */

require __DIR__ . '/vendor/autoload.php';
$app = require __DIR__ . '/bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Console\Kernel::class);

// --------------------------------------------------------------------------
// Logging
// --------------------------------------------------------------------------

/**
 * Create and return a log file path for the current request.
 *
 * The log file is stored in storage/logs/request_build/ and named with
 * the format {Y-m-d}_{Hi}.log (e.g. 2026-12-20_0007.log).
 *
 * If a file with the same name already exists (two requests in the same
 * minute), a numeric suffix is appended: 2026-12-20_0007_1.log, etc.
 *
 * @param string $baseDir  The project root directory.
 * @return string          Absolute path to the created log file.
 */
function initLogFile(string $baseDir): string
{
    $logDir = "$baseDir/storage/logs/request_build";

    if (!is_dir($logDir)) {
        mkdir($logDir, 0755, true);
    }

    $baseName = date('Y-m-d_Hi');
    $logFile  = "$logDir/{$baseName}.log";

    // Handle collision (two requests in the same minute)
    $counter = 1;
    while (file_exists($logFile)) {
        $logFile = "$logDir/{$baseName}_{$counter}.log";
        $counter++;
    }

    // Write header
    $header  = str_repeat('=', 60) . "\n";
    $header .= "  PncAgentics - Request Log\n";
    $header .= "  Started: " . date('Y-m-d H:i:s') . "\n";
    $header .= str_repeat('=', 60) . "\n\n";

    file_put_contents($logFile, $header, FILE_APPEND);

    return $logFile;
}

/**
 * Append a structured entry to the log file.
 *
 * @param string $logFile  Absolute path to the log file.
 * @param string $section  Section label (e.g. "PAYLOAD", "VALIDATION", "RESULT").
 * @param string $content  The content to log.
 * @return void
 */
function logEntry(string $logFile, string $section, string $content): void
{
    $entry  = str_repeat('-', 60) . "\n";
    $entry .= "  [$section] " . date('H:i:s') . "\n";
    $entry .= str_repeat('-', 60) . "\n";
    $entry .= $content . "\n\n";
    file_put_contents($logFile, $entry, FILE_APPEND);
}

/**
 * Finalise the log file with timing and a closing marker.
 *
 * @param string $logFile    Absolute path to the log file.
 * @param float  $startTime  microtime(true) when the request started.
 * @param int    $exitCode   The final exit code.
 * @return void
 */
function finalizeLog(string $logFile, float $startTime, int $exitCode): void
{
    $elapsed = microtime(true) - $startTime;
    $footer  = str_repeat('=', 60) . "\n";
    $footer .= "  Completed: " . date('Y-m-d H:i:s') . "\n";
    $footer .= "  Exit Code: {$exitCode}\n";
    $footer .= "  Duration:  " . number_format($elapsed, 3) . "s\n";
    $footer .= str_repeat('=', 60) . "\n";
    file_put_contents($logFile, $footer, FILE_APPEND);
}

/**
 * Write a fatal error to the log, finalise, and exit.
 *
 * @param string $logFile    Absolute path to the log file.
 * @param string $message    Error message to log.
 * @param float  $startTime  microtime(true) when the request started.
 * @return void
 */
function logFatal(string $logFile, string $message, float $startTime): void
{
    logEntry($logFile, 'FATAL', $message);
    finalizeLog($logFile, $startTime, 1);
    exit(1);
}

// --------------------------------------------------------------------------
// Validation helpers
// --------------------------------------------------------------------------

/**
 * Validate a request array against a JSON schema definition.
 *
 * Checks:
 *   1. Top-level required fields are present in $request.
 *   2. For each definition, required properties exist (recursively).
 *   3. Enum-constrained properties match one of the allowed values.
 *
 * @param array $request  The decoded "request" object from the payload.
 * @param array $schema   The decoded JSON schema from docs/requests/.
 * @return string[]       List of human-readable error messages. Empty = valid.
 */
function validatePayload(array $request, array $schema): array
{
    $errors = [];

    // Top-level required fields
    foreach ($schema['required'] ?? [] as $field) {
        if (!array_key_exists($field, $request)) {
            $errors[] = "Missing required field: '{$field}'";
        }
    }

    // Walk each definition
    foreach ($schema['definitions'] ?? [] as $defName => $def) {
        foreach ($def['properties'] ?? [] as $propName => $prop) {
            $isRequired = in_array($propName, $def['required'] ?? []);
            $value = findValueByKey($request, $propName);

            // Enum check
            if (!empty($prop['enum']) && $value !== null) {
                if (!in_array($value, $prop['enum'])) {
                    $errors[] = "Field '{$propName}' must be one of: "
                              . implode(', ', $prop['enum'])
                              . " (got: '{$value}')";
                }
            }

            // Required existence check (handles both scalar and object values)
            if ($isRequired && $value === null && !keyExistsAnywhere($request, $propName)) {
                $errors[] = "Missing required field: '{$propName}' (in {$defName})";
            }
        }
    }

    return $errors;
}

/**
 * Recursively search a nested array for the first scalar occurrence of a key.
 *
 * Used for enum validation where we need the actual string value.
 * Returns null for non-scalar values (objects/arrays).
 *
 * @param array  $haystack  The array to search.
 * @param string $key       The key name to find.
 * @return string|null      The scalar value if found, null otherwise.
 */
function findValueByKey(array $haystack, string $key): ?string
{
    if (array_key_exists($key, $haystack)) {
        return is_scalar($haystack[$key]) ? (string) $haystack[$key] : null;
    }
    foreach ($haystack as $value) {
        if (is_array($value)) {
            $found = findValueByKey($value, $key);
            if ($found !== null) return $found;
        }
    }
    return null;
}

/**
 * Recursively check whether a key exists at any depth (regardless of value type).
 *
 * Used for required-field existence checks where the value might be an object.
 *
 * @param array  $haystack  The array to search.
 * @param string $key       The key name to find.
 * @return bool             True if the key exists anywhere in the tree.
 */
function keyExistsAnywhere(array $haystack, string $key): bool
{
    if (array_key_exists($key, $haystack)) {
        return true;
    }
    foreach ($haystack as $value) {
        if (is_array($value) && keyExistsAnywhere($value, $key)) {
            return true;
        }
    }
    return false;
}

// --------------------------------------------------------------------------
// Parse arguments
// --------------------------------------------------------------------------

$startTime = microtime(true);
$baseDir   = __DIR__;

$argv = $_SERVER['argv'] ?? [];
array_shift($argv); // remove script name

$mode = strtolower($argv[0] ?? '');

if ($mode === 'help') {
    // Help mode: php request.php help [command] [schema|example]
    $command = $argv[1] ?? null;
    $subArg  = strtolower($argv[2] ?? '');
} else {
    // Execution mode: first arg is the payload file (or empty for stdin)
    $command = $argv[0] ?? null;
    $subArg  = '';
}

$docsDir     = $baseDir . '/docs';
$requestsDir = "$docsDir/requests";

// --------------------------------------------------------------------------
// Help system (no logging for help)
// --------------------------------------------------------------------------

if ($mode === 'help') {

    // -- Tier 1: no command given → list all available commands -------------
    if (empty($command)) {
        $cmds = [];
        if (is_dir($requestsDir)) {
            foreach (glob("$requestsDir/*/*-request.json") as $file) {
                $name = basename($file, '-request.json');
                if ($name === 'agent') continue; // skip base schema
                $data = json_decode(file_get_contents($file), true);
                $cmds[$name] = $data['title'] ?? $name;
            }
        }

        echo "========================================\n";
        echo "  PncAgentics - Agent Request Help\n";
        echo "========================================\n\n";
        echo "USAGE\n";
        echo "  php request.php <payload.json>             Run a command\n";
        echo "  php request.php < ./payload.json           Run via stdin\n";
        echo "  php request.php help                        List all commands\n";
        echo "  php request.php help <name>                 Show command docs\n";
        echo "  php request.php help <name> schema          Show JSON schema\n";
        echo "  php request.php help <name> example         Show example payload\n\n";
        echo "AVAILABLE COMMANDS\n";
        if (empty($cmds)) {
            echo "  (none found in docs/requests/)\n";
        } else {
            foreach ($cmds as $name => $title) {
                echo "  $name\n";
                echo "    $title\n";
            }
        }
        echo "\n";
        exit(0);
    }

    // -- Tier 2: command given → show details --------------------------------
    $schemaFile  = "$requestsDir/{$command}/{$command}-request.json";
    $mdFile      = "$requestsDir/{$command}/{$command}.md";
    $exampleFile = "$requestsDir/{$command}/example/{$command}-payload.json";

    if (!file_exists($schemaFile)) {
        echo "Error: No command found named '{$command}'.\n";
        echo "Run 'php request.php help' to list available commands.\n";
        exit(1);
    }

    $schema = json_decode(file_get_contents($schemaFile), true);

    if ($subArg === 'schema') {
        echo json_encode($schema, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        echo PHP_EOL;
        exit(0);
    }

    if ($subArg === 'example') {
        if (file_exists($exampleFile)) {
            echo file_get_contents($exampleFile);
        } else {
            echo "No example found for '{$command}'.\n";
        }
        exit(0);
    }

    // Default: human-readable docs
    echo "========================================\n";
    echo "  " . ($schema['title'] ?? $command) . "\n";
    echo "========================================\n\n";
    echo "SCHEMA\n";
    echo "  Required fields: " . implode(', ', $schema['required'] ?? []) . "\n\n";

    $defs = $schema['definitions'] ?? [];
    foreach ($defs as $defName => $def) {
        echo "--- {$defName} ---\n";
        echo "Required: " . implode(', ', $def['required'] ?? []) . "\n";
        echo "Description: " . ($def['description'] ?? '') . "\n\n";

        foreach ($def['properties'] ?? [] as $propName => $prop) {
            $req  = in_array($propName, $def['required'] ?? []) ? '*' : '';
            $enum = !empty($prop['enum']) ? ' (' . implode(', ', $prop['enum']) . ')' : '';
            echo "  {$propName}{$req}{$enum}\n";
            echo "    " . ($prop['description'] ?? '') . "\n";
        }
        echo "\n";
    }

    if (file_exists($mdFile)) {
        echo "FULL DOCUMENTATION\n";
        echo str_repeat('-', 40) . "\n";
        echo file_get_contents($mdFile);
    }

    if (file_exists($exampleFile)) {
        echo "\nEXAMPLE PAYLOAD\n";
        echo str_repeat('-', 40) . "\n";
        echo file_get_contents($exampleFile);
    }

    echo "\n";
    exit(0);
}

// --------------------------------------------------------------------------
// Initialise log file
// --------------------------------------------------------------------------

$logFile = initLogFile($baseDir);

// --------------------------------------------------------------------------
// Read input (file argument or stdin)
// --------------------------------------------------------------------------

$inputSource = 'stdin';

if (!empty($command)) {
    // File argument provided: php request.php ./shim.json
    $payloadFile = $command;
    if (!file_exists($payloadFile)) {
        logFatal($logFile, "File not found: {$payloadFile}", $startTime);
    }
    $inputSource = $payloadFile;
    $rawInput = file_get_contents($payloadFile);
} else {
    // No argument — read from stdin: php request.php < ./shim.json
    if (feof(STDIN)) {
        logFatal($logFile, "No input provided. Expected a file argument or piped stdin.", $startTime);
    }
    $rawInput = stream_get_contents(STDIN);
}

logEntry($logFile, 'INPUT', "Source: {$inputSource}\nSize: " . strlen($rawInput) . " bytes");

// --------------------------------------------------------------------------
// Parse JSON
// --------------------------------------------------------------------------

$payload = json_decode($rawInput, true);

if (json_last_error() !== JSON_ERROR_NONE || empty($payload)) {
    logEntry($logFile, 'PARSE ERROR', "JSON error: " . json_last_error_msg());
    logEntry($logFile, 'RAW INPUT', $rawInput);
    finalizeLog($logFile, $startTime, 1);
    echo json_encode([
        'success'   => false,
        'exit_code' => 1,
        'error'     => 'Invalid JSON in payload. ' . json_last_error_msg(),
    ]) . PHP_EOL;
    exit(1);
}

logEntry($logFile, 'PAYLOAD', json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

// --------------------------------------------------------------------------
// Extract fields
// --------------------------------------------------------------------------

$cmd     = $payload['command'] ?? null;
$request = $payload['request'] ?? null;

if (!$cmd) {
    logEntry($logFile, 'FATAL', 'Missing "command" field in payload.');
    finalizeLog($logFile, $startTime, 1);
    echo json_encode([
        'success'   => false,
        'exit_code' => 1,
        'error'     => 'Missing "command" field.',
    ]) . PHP_EOL;
    exit(1);
}

if (!is_array($request)) {
    logEntry($logFile, 'FATAL', 'Missing or invalid "request" field. Must be a JSON object.');
    finalizeLog($logFile, $startTime, 1);
    echo json_encode([
        'success'   => false,
        'exit_code' => 1,
        'error'     => 'Missing or invalid "request" field. Must be a JSON object.',
    ]) . PHP_EOL;
    exit(1);
}

logEntry($logFile, 'COMMAND', "Artisan: {$cmd}");

// --------------------------------------------------------------------------
// Validate request against the doc schema (if "schema" key is present)
// --------------------------------------------------------------------------

$schemaKey  = $payload['schema'] ?? null;
$schemaFile = $schemaKey ? "$requestsDir/{$schemaKey}/{$schemaKey}-request.json" : null;

if ($schemaFile && file_exists($schemaFile)) {
    $schema = json_decode(file_get_contents($schemaFile), true);
    $errors = validatePayload($request, $schema);

    logEntry($logFile, 'VALIDATION', "Schema: {$schemaKey} ({$schemaFile})");

    if (!empty($errors)) {
        $errorList = implode("\n", array_map(fn($e) => "  • {$e}", $errors));
        logEntry($logFile, 'VALIDATION FAILED', $errorList);
        finalizeLog($logFile, $startTime, 1);

        echo json_encode([
            'success'   => false,
            'exit_code' => 1,
            'error'     => 'Validation failed:',
            'details'   => $errors,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . PHP_EOL;
        exit(1);
    }

    logEntry($logFile, 'VALIDATION PASSED', 'All checks passed.');
} else {
    $reason = $schemaKey
        ? "Schema file not found: {$schemaFile}"
        : 'No "schema" key in payload — validation skipped.';
    logEntry($logFile, 'VALIDATION SKIPPED', $reason);
}

// --------------------------------------------------------------------------
// Dispatch to artisan
// --------------------------------------------------------------------------

$dataJson = json_encode($request, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

logEntry($logFile, 'DISPATCH', "Invoking: php artisan {$cmd}");
logEntry($logFile, 'DATA', "Passing {$dataJson} as 'data' argument (" . strlen($dataJson) . " bytes)");

$output   = new Symfony\Component\Console\Output\BufferedOutput;
$exitCode = $kernel->handle(
    new Symfony\Component\Console\Input\ArrayInput([
        'command' => $cmd,
        'data'    => $dataJson,
    ]),
    $output
);

$artisanOutput = trim($output->fetch());

logEntry($logFile, 'ARTISAN OUTPUT', $artisanOutput ?: '(empty)');
logEntry($logFile, 'EXIT CODE', (string) $exitCode);

// --------------------------------------------------------------------------
// Finalise log and respond
// --------------------------------------------------------------------------

finalizeLog($logFile, $startTime, $exitCode);

echo json_encode([
    'success'   => $exitCode === 0,
    'exit_code' => $exitCode,
    'output'    => $artisanOutput,
]) . PHP_EOL;

$kernel->terminate(
    new Symfony\Component\Console\Input\ArrayInput(['command' => $cmd]),
    $exitCode
);
exit($exitCode);
