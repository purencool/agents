<?php

/**
 * @package     purencool/agent
 *
 * @copyright   Copyright (C) Purencool. All rights reserved.
 * @license     GNU General Public License version 2 or later; see LICENSE
 */

declare(strict_types=1);

namespace App\PncTemplates\Services;

use App\PncTemplates\Contracts\TemplateTransformerInterface;
use App\PncTemplates\Engine\MarkdownDocument;
use App\PncTemplates\Engine\MarkdownParser;
use App\PncTemplates\Engine\TemplateRenderer;
use Illuminate\Support\Facades\File;
use InvalidArgumentException;

/**
 * Pure content formatter — no disk I/O.
 *
 * Receives a single track's generated content (from JsonWorkflowExecutor)
 * and a template blueprint, renders the output in memory, and returns
 * the formatted artifacts as an array.
 *
 * This service does NOT write to disk. Persistence is the responsibility
 * of the calling action (TemplateAgentContentAction).
 *
 * Input shapes supported for $contentData:
 *  - ["text" => "raw markdown string"]
 *    Parsed into a MarkdownDocument via MarkdownParser.
 *  - ["title" => ..., "introduction" => ..., "sections" => [...], "conclusion" => ...]
 *    Constructed directly into a MarkdownDocument from structured keys.
 *
 * Template resolution order (first match wins):
 *  1. config("pnc.templates.override_dir") — integration team overlay.
 *  2. config("pnc.templates.templates_dir") — app-level templates.
 *  3. "default.json" in the templates directory.
 *
 * @see \App\PncTemplates\Contracts\TemplateTransformerInterface
 * @see \App\PncAgentics\Actions\TemplateAgentContentAction
 */
class TemplateTransformerService implements TemplateTransformerInterface
{
    /**
     * @param MarkdownParser   $parser   Parses raw markdown strings into a MarkdownDocument.
     * @param TemplateRenderer $renderer Renders a MarkdownDocument against a template blueprint.
     */
    public function __construct(
        private MarkdownParser $parser,
        private TemplateRenderer $renderer,
    ) {
        //
    }

    /**
     * Transform one track's content against a template blueprint.
     *
     * Pipeline:
     *  1. Resolve and load the template JSON from disk.
     *  2. Build a MarkdownDocument from the content data.
     *  3. Render the document against the template.
     *  4. Return the formatted artifacts (no disk writes).
     *
     * @param string $templateFilename Template name without extension (e.g. "social", "blog_post").
     *
     * @param array  $contentData This track's workflow results ONLY (not the full array).
     *                            Either ["text" => string] or a structured array with
     *                            keys: title, introduction, sections, conclusion, full_content.
     *
     * @return array{
     *     raw_json_fields: array,       Structured fields extracted during rendering.
     *     markdown: string,             The full rendered markdown document.
     *     html: string,                 Assembled HTML from all rendered elements.
     *     description: string           Short description/summary (may be empty).
     * }
     *
     * @throws InvalidArgumentException When the template file is not found or contains invalid JSON.
     */
    public function transform(
        string $templateFilename,
        array $contentData,
    ): array {
        $template = $this->loadTemplate($templateFilename);
        $doc = $this->buildDocument($contentData);

        $result = $this->renderer->render($doc, $template, $contentData);

        return [
            "raw_json_fields" => $result["raw_json_fields"],
            "markdown" => $doc->body(),
            "html" => implode("\n", $result["html_elements"]),
            "description" => $result["description"] ?? "",
        ];
    }

    /**
     * Build a MarkdownDocument from the track's content data.
     *
     * If the data contains a "text" key with a string value, it is parsed
     * as markdown via MarkdownParser. Otherwise, a document is constructed
     * directly from the structured keys.
     *
     * @param array $contentData The workflow output for this track.
     *
     * @return MarkdownDocument
     */
    private function buildDocument(array $contentData): MarkdownDocument
    {
        if (isset($contentData["text"]) && is_string($contentData["text"])) {
            return $this->parser->parse($contentData["text"]);
        }

        return new MarkdownDocument(
            title: $contentData["title"] ?? "",
            introduction: $contentData["introduction"] ?? "",
            sections: $contentData["sections"] ?? [],
            conclusion: $contentData["conclusion"] ?? "",
            raw: $contentData["full_content"] ?? "",
        );
    }

    /**
     * Load and decode a template blueprint JSON file.
     *
     * @param string $filename Template name without extension.
     *
     * @return array The decoded template blueprint.
     *
     * @throws InvalidArgumentException When the file contains invalid JSON.
     */
    private function loadTemplate(string $filename): array
    {
        $path = $this->resolveTemplatePath($filename);
        $data = json_decode(File::get($path), true);

        if (json_last_error() !== JSON_ERROR_NONE) {
            throw new InvalidArgumentException(
                "Template at {$path} is not valid JSON: " .
                    json_last_error_msg(),
            );
        }

        return $data;
    }

    /**
     * Resolve the absolute path to a template file using cascading search.
     *
     * Search order (first match wins):
     *  1. config("pnc.templates.override_dir") — relative to base_path().
     *     Used by the integration team to override templates without
     *     modifying app-level files.
     *  2. config("pnc.templates.templates_dir") — app-level templates.
     *  3. "default.json" in the templates directory — universal fallback.
     *
     * @param string $filename Template name without extension.
     *
     * @return string Absolute path to the resolved template file.
     *
     * @throws InvalidArgumentException When no template is found in any location.
     */
    private function resolveTemplatePath(string $filename): string
    {
        $file = $filename . ".json";

        // 1. Integration team overlay.
        $overrideDir = config("pnc.templates.override_dir");
        if ($overrideDir) {
            $path = base_path($overrideDir) . DIRECTORY_SEPARATOR . $file;
            if (File::exists($path)) {
                return $path;
            }
        }

        // 2. App-level templates.
        $templatesDir = config("pnc.templates.templates_dir");
        $appPath = $templatesDir . DIRECTORY_SEPARATOR . $file;
        if (File::exists($appPath)) {
            return $appPath;
        }

        // 3. Default fallback.
        $defaultPath = $templatesDir . DIRECTORY_SEPARATOR . "default.json";
        if (File::exists($defaultPath)) {
            return $defaultPath;
        }

        throw new InvalidArgumentException(
            "Could not resolve template '{$file}'. Searched: " .
                (string) ($overrideDir
                    ? base_path($overrideDir)
                    : "(no override)") .
                ", " .
                $templatesDir,
        );
    }
}
