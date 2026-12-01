<?php

/**
 * @package     purencool/agent
 *
 * @copyright   Copyright (C) Purencool. All rights reserved.
 * @license     GNU General Public License version 2 or later; see LICENSE
 */

declare(strict_types=1);

namespace App\PncAgentics\Actions;

use App\PncTemplates\Contracts\TemplateTransformerInterface;
use App\PncServices\Contracts\ContentPersistenceInterface;
use Illuminate\Support\Facades\Concurrency;

/**
 * Orchestrates template transformation and persistence for all tracks.
 *
 * This action is the I/O boundary of the template pipeline. It receives
 * the full pipeline structure, extracts each track's workflow results,
 * delegates formatting to the pure TemplateTransformerService, and
 * persists the resulting artifacts to disk via ContentPersistenceInterface.
 *
 * Responsibilities:
 *  - Iterate over all tracks (grouped by domain) in the structure.
 *  - Resolve each track's content from the workflow_results array.
 *  - Call the transformer (pure formatting, no disk I/O).
 *  - Write each output artifact to its designated path from trackInfo.
 *  - Execute tasks in parallel via Concurrency::driver("fork"),
 *    falling back to sequential execution if the driver is unavailable.
 *
 * Parallelism:
 *  - Uses Laravel's Concurrency facade with the "fork" driver.
 *  - Falls back to sequential execution if the driver is "sync" or
 *    if any \Throwable is thrown during fork setup.
 *  - A failure in one track does not prevent remaining tracks from running.
 *
 * @see \App\PncTemplates\Contracts\TemplateTransformerInterface
 * @see \App\PncServices\Contracts\ContentPersistenceInterface
 * @see \App\PncTemplates\Services\TemplateTransformerService
 */
class TemplateAgentContentAction
{
    /**
     * @param TemplateTransformerInterface $transformer        Pure content formatter (no disk I/O).
     * @param ContentPersistenceInterface  $contentPersistence Persists output artifacts to disk.
     */
    public function __construct(
        private TemplateTransformerInterface $transformer,
        private ContentPersistenceInterface $contentPersistence,
    ) {}

    /**
     * Execute transformation and persistence for all tracks in the structure.
     *
     * For each track (keyed by "{domain}/{trackKey}"):
     *  1. Extract that track's workflow results from the structure.
     *  2. Call the transformer to format the content against its template.
     *  3. Persist the four output artifacts:
     *     - content_path_json       → structured JSON fields
     *     - content_path_markdown   → rendered markdown document
     *     - content_path_html       → assembled HTML
     *     - content_description     → description/summary markdown
     *
     * @param array {
     *     uuid: string,
     *     title: string,
     *     title_slug: string,
     *     description: string,
     *     categories: string[],
     *     domain_dir: string,
     *     assets_dir: string,
     *     research_dir: string,
     *     tracks: array<string, array<string, array{
     *         uuid: string,
     *         title: string,
     *         categories: string[],
     *         workflow: string,
     *         lang: string,
     *         domain: string,
     *         context: string,
     *         type: string,
     *         template: string,
     *         track: string,
     *         track_type: string,
     *         content_json: string,
     *         content_path_json: string,
     *         content_html: string,
     *         content_path_html: string,
     *         content_markdown: string,
     *         content_path_markdown: string,
     *         content_description: string
     *     }>>
     * }
     *
     *
     * @return array<string, string> Result or error message per track,
     *                                keyed by "{domain}/{trackKey}".
     */
    public function execute(array $structure): array
    {
        $tracks = $structure["tracks"] ?? [];
        $workflowResults = $structure["workflow_results"] ?? [];

        $tasks = [];

        foreach ($tracks as $domain => $domainTracks) {
            foreach ($domainTracks as $trackKey => $trackInfo) {
                $compositeKey = "{$domain}/{$trackKey}";

                // Resolve this track's content — try composite key first,
                // then bare track key, then empty (graceful degradation).
                $trackContent =
                    $workflowResults[$compositeKey] ??
                    ($workflowResults[$trackKey] ?? []);

                $tasks[$compositeKey] = function () use (
                    $trackInfo,
                    $trackContent,
                    $compositeKey,
                ): string {
                    // Transform (pure formatting, no disk I/O).
                    $result = $this->transformer->transform(
                        $trackInfo["template"],
                        $trackContent,
                    );

                    // Persist each artifact to its designated path.
                    $this->contentPersistence->saveJson(
                        $trackInfo["content_path_json"],
                        $result["raw_json_fields"],
                    );

                    $this->contentPersistence->saveMarkdown(
                        $trackInfo["content_path_markdown"],
                        $result["markdown"],
                    );

                    $this->contentPersistence->saveHtml(
                        $trackInfo["content_path_html"],
                        $result["html"],
                    );

                    $this->contentPersistence->saveMarkdown(
                        $trackInfo["content_description"],
                        $result["description"],
                    );

                    return "Success: [{$compositeKey}] saved.";
                };
            }
        }

        $timeout = (int) config("pnc.ai.timeout", 600);

        try {
            if (config("concurrency.default") === "sync") {
                throw new \RuntimeException("Concurrency driver is sync.");
            }

            return Concurrency::driver("fork")->run($tasks, $timeout);
        } catch (\Throwable) {
            return $this->runSequentially($tasks);
        }
    }

    /**
     * Execute all tasks sequentially, catching per-track exceptions.
     *
     * Used as a fallback when the parallel fork driver is unavailable
     * or fails to initialise. A failure in one track does not prevent
     * remaining tracks from running — the error is captured and stored
     * in the results array.
     *
     * @param array<string, \Closure> $tasks Callable tasks keyed by composite track key.
     *
     * @return array<string, string> Result or error message per track.
     */
    private function runSequentially(array $tasks): array
    {
        $results = [];

        foreach ($tasks as $key => $task) {
            try {
                $results[$key] = $task();
            } catch (\Exception $e) {
                $results[$key] = "Error: [{$key}] " . $e->getMessage();
            }
        }

        return $results;
    }
}
