<?php

/**
 * @package     purencool/agent
 *
 * @copyright   Copyright (C) Purencool. All rights reserved.
 * @license     GNU General Public License version 2 or later; see LICENSE
 */

declare(strict_types=1);

namespace App\PncTemplates\Contracts;

/**
 * Contract for transforming generated content into formatted output
 * using a template blueprint.
 *
 * Implementations must be pure — no disk I/O. The caller is responsible
 * for persisting the returned artifacts.
 *
 * @see \App\PncTemplates\Services\TemplateTransformerService
 */
interface TemplateTransformerInterface
{
    /**
     * Transform one track's content against a template blueprint.
     *
     * Receives the track's workflow results and a template name,
     * renders the output in memory, and returns the formatted artifacts.
     *
     * @param string $templateFilename Template name without extension (e.g. "social", "blog_post").
     *
     * @param array  $contentData This track's workflow results ONLY (not the full array).
     *                            Either ["text" => string] (raw markdown) or a structured
     *                            array with keys: title, introduction, sections, conclusion,
     *                            full_content.
     *
     * @return array{
     *     raw_json_fields: array,       Structured fields extracted during rendering.
     *     markdown: string,             The full rendered markdown document.
     *     html: string,                 Assembled HTML from all rendered elements.
     *     description: string           Short description/summary (may be empty).
     * }
     */
    public function transform(
        string $templateFilename,
        array $contentData,
    ): array;
}
