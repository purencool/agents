<?php

/**
 * Agent Command bridge
 *
 * A PHP bridge that reads a JSON payload from a file or stdin, extracts a
 * Laravel artisan command and its configuration, validates the config
 * against a doc schema (when specified), then executes the command and
 * returns structured JSON output.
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
 *   • Reads JSON from a file (recommended) or stdin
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
 * Each command is a self-contained folder under docs/requests/.
 * To add a new command, create a folder with:
 *   - {name}-request.json   (schema)
 *   - {name}.md             (human-readable docs)
 *   - example/{name}-payload.json  (example payload)
 *
 * The help system and validator pick them up automatically.
 *
 * -----------------------------------------------------------------------
 * Usage
 * -----------------------------------------------------------------------
 *
 *   # Run a command from a payload file
 *   php request.php /tmp/payload.json
 *
 *   # Run a command via stdin
 *   php request.php < /tmp/payload.json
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
 *     "config":  object    // Required. Configuration for the command.
 *   }
 *
 *   The "schema" key is optional. When present, the config is validated
 *   against docs/requests/{schema}/{schema}-request.json before dispatch.
 *   When absent, validation is skipped and the command dispatches as-is.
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
 *       "Missing required field: 'domains' (in AgentConfig)"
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
 * @version 1.4.0
 */

require __DIR__ . '/vendor/autoload.php';
$app = require __DIR__ . '/bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Console\Kernel::class);

// --------------------------------------------------------------------------
// Validation helpers
// --------------------------------------------------------------------------

/**
 * Validate a config array against a JSON schema definition.
 *
 * Checks:
 *   1. Top-level required fields are present in $config.
 *   2. For each definition, required properties exist (recursively).
 *   3. Enum-constrained properties match one of the allowed values.
 *
 * @param array $config  The decoded "config" object from the payload.
 * @param array $schema  The decoded JSON schema from docs/requests/.
 * @return string[]      List of human-readable error messages. Empty = valid.
 */
function validatePayload(array $config, array $schema): array
{
    $errors = [];

    // Top-level required fields
    foreach ($schema['required'] ?? [] as $field) {
        if (!array_key_exists($field, $config)) {
            $errors[] = "Missing required field: '{$field}'";
        }
    }

    // Walk each definition
    foreach ($schema['definitions'] ?? [] as $defName => $def) {
        foreach ($def['properties'] ?? [] as $propName => $prop) {
            $isRequired = in_array($propName, $def['required'] ?? []);
            $value = findValueByKey($config, $propName);

            // Enum check
            if (!empty($prop['enum']) && $value !== null) {
                if (!in_array($value, $prop['enum'])) {
                    $errors[] = "Field '{$propName}' must be one of: "
                              . implode(', ', $prop['enum'])
                              . " (got: '{$value}')";
                }
            }

            // Required existence check
            if ($isRequired && $value === null) {
                $errors[] = "Missing required field: '{$propName}' (in {$defName})";
            }
        }
    }

    return $errors;
}

/**
 * Recursively search a nested array for the first scalar occurrence of a key.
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

// --------------------------------------------------------------------------
// Parse arguments
// --------------------------------------------------------------------------

$argv = $_SERVER['argv'] ?? [];
array_shift($argv); // remove script name

$mode    = strtolower($argv[0] ?? '');
$command = $argv[1] ?? null;
$subArg  = strtolower($argv[2] ?? '');

$docsDir    = __DIR__ . '/docs';
$requestsDir = "$docsDir/requests";

// --------------------------------------------------------------------------
// Help system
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
// Normal execution: request.php <payload-file>
// --------------------------------------------------------------------------

if (empty($command)) {
    echo "Usage: php request.php <payload.json>\n";
    echo "       php request.php help\n";
    echo "       php request.php help <command-name>\n";
    echo "       php request.php help <command-name> schema\n";
    echo "       php request.php help <command-name> example\n";
    exit(1);
}

$payloadFile = $command;

if (!file_exists($payloadFile)) {
    echo "Error: File not found: $payloadFile\n";
    exit(1);
}

$rawInput = file_get_contents($payloadFile);
$payload  = json_decode($rawInput, true);

if (json_last_error() !== JSON_ERROR_NONE || empty($payload)) {
    echo json_encode([
        'success'   => false,
        'exit_code' => 1,
        'error'     => 'Invalid JSON in payload file.',
    ]) . PHP_EOL;
    exit(1);
}

$cmd    = $payload['command'] ?? null;
$config = $payload['config'] ?? null;

if (!$cmd) {
    echo json_encode([
        'success'   => false,
        'exit_code' => 1,
        'error'     => 'Missing "command" field.',
    ]) . PHP_EOL;
    exit(1);
}

if ($config === null) {
    echo json_encode([
        'success'   => false,
        'exit_code' => 1,
        'error'     => 'Missing "config" field.',
    ]) . PHP_EOL;
    exit(1);
}

// --------------------------------------------------------------------------
// Validate config against the doc schema (if "schema" key is present)
// --------------------------------------------------------------------------

$schemaKey  = $payload['schema'] ?? null;
$schemaFile = $schemaKey ? "$requestsDir/{$schemaKey}/{$schemaKey}-request.json" : null;

if ($schemaFile && file_exists($schemaFile)) {
    $schema = json_decode(file_get_contents($schemaFile), true);
    $errors = validatePayload($config, $schema);

    if (!empty($errors)) {
        echo json_encode([
            'success'   => false,
            'exit_code' => 1,
            'error'     => 'Validation failed:',
            'details'   => $errors,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . PHP_EOL;
        exit(1);
    }
}

// --------------------------------------------------------------------------
// Dispatch to artisan
// --------------------------------------------------------------------------

putenv('PNC_AGENT_CONFIG=' . json_encode($config, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

$output   = new Symfony\Component\Console\Output\BufferedOutput;
$exitCode = $kernel->handle(
    new Symfony\Component\Console\Input\ArrayInput(['command' => $cmd]),
    $output
);

echo json_encode([
    'success'   => $exitCode === 0,
    'exit_code' => $exitCode,
    'output'    => trim($output->fetch()),
]);

$kernel->terminate(
    new Symfony\Component\Console\Input\ArrayInput(['command' => $cmd]),
    $exitCode
);
exit($exitCode);
