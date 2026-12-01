<?php

/**
 * @package     purencool/agent
 *
 * @copyright   Copyright (C) Purencool. All rights reserved.
 * @license     GNU General Public License version 2 or later; see LICENSE
 */

declare(strict_types=1);

namespace Tests\Unit\PncAgentics\Actions;

use App\PncAgentics\Actions\TemplateAgentContentAction;
use App\PncServices\Contracts\ContentPersistenceInterface;
use App\PncTemplates\Contracts\TemplateTransformerInterface;
use Illuminate\Support\Facades\Concurrency;
use Mockery;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Unit tests for {@see TemplateAgentContentAction}.
 *
 * The action is the I/O boundary of the template pipeline. These tests verify:
 *
 *  - Builds one task per track from the nested "tracks" array (domain → trackKey).
 *  - Resolves each track's content from "workflow_results" using composite key
 *    ("{domain}/{trackKey}") with fallback to bare track key.
 *  - Delegates to TemplateTransformerInterface::transform(template, contentData)
 *    — two arguments, no trackInfo passed to the transformer.
 *  - Persists four artifacts via ContentPersistenceInterface after each transform:
 *    saveJson, saveMarkdown (content), saveHtml, saveMarkdown (description).
 *  - Runs tasks in parallel via Concurrency::driver("fork")->run() when
 *    the default driver is not "sync".
 *  - Falls back to sequential execution when the driver is "sync"
 *    or when Concurrency throws.
 *  - Catches per-track exceptions in fallback mode and returns
 *    error messages without preventing remaining tracks.
 *  - The timeout is read from config("pnc.ai.timeout", 600).
 *
 * @covers \App\PncAgentics\Actions\TemplateAgentContentAction
 */
final class TemplateAgentContentActionTest extends TestCase
{
    /** @var TemplateAgentContentAction */
    private TemplateAgentContentAction $action;

    /** @var MockInterface&TemplateTransformerInterface */
    private TemplateTransformerInterface&MockInterface $transformer;

    /** @var MockInterface&ContentPersistenceInterface */
    private ContentPersistenceInterface&MockInterface $persistence;

    /**
     * Sample pipeline structure with two domains, each containing one track.
     *
     * The "tracks" array is nested: tracks[domain][trackKey] → trackInfo.
     * The "workflow_results" array is keyed by composite key ("{domain}/{trackKey}").
     *
     * @var array
     */
    private array $structure = [
        "uuid" => "abc-123-def",
        "title" => "Can AI models be deployed on-premises?",
        "title_slug" => "can_ai_models_be_deployed_on_premises",
        "domain_dir" =>
            "../data/agents/content/2026/abc-123-def/2026_12_01_090015",
        "assets_dir" =>
            "../data/agents/content/2026/abc-123-def/2026_12_01_090015/assets",
        "research_dir" =>
            "../data/agents/content/2026/abc-123-def/2026_12_01_090015/research",
        "workflow_results" => [
            "blog.com/blog-en" => ["text" => "Generated blog content"],
            "meeting.com/meeting-en" => ["text" => "Generated meeting content"],
        ],
        "tracks" => [
            "blog.com" => [
                "blog-en" => [
                    "domain" => "blog.com",
                    "type" => "blog",
                    "template" => "blog_post",
                    "track" => "blog_post",
                    "track_type" => "blog",
                    "workflow" => "blog_post",
                    "lang" => "en",
                    "context" => "This for marketing",
                    "content_path_json" =>
                        "../data/agents/content/2026/abc-123-def/2026_12_01_090015/blogcom/blog-en/content.json",
                    "content_path_markdown" =>
                        "../data/agents/content/2026/abc-123-def/2026_12_01_090015/blogcom/blog-en/content.md",
                    "content_path_html" =>
                        "../data/agents/content/2026/abc-123-def/2026_12_01_090015/blogcom/blog-en/content.html",
                    "content_description" =>
                        "../data/agents/content/2026/abc-123-def/2026_12_01_090015/blogcom/blog-en/description.md",
                ],
            ],
            "meeting.com" => [
                "meeting-en" => [
                    "domain" => "meeting.com",
                    "type" => "meeting",
                    "template" => "social_media",
                    "track" => "social_media",
                    "track_type" => "social",
                    "workflow" => "social_media",
                    "lang" => "en",
                    "context" => "This for security",
                    "content_path_json" =>
                        "../data/agents/content/2026/abc-123-def/2026_12_01_090015/meetingcom/meeting-en/content.json",
                    "content_path_markdown" =>
                        "../data/agents/content/2026/abc-123-def/2026_12_01_090015/meetingcom/meeting-en/content.md",
                    "content_path_html" =>
                        "../data/agents/content/2026/abc-123-def/2026_12_01_090015/meetingcom/meeting-en/content.html",
                    "content_description" =>
                        "../data/agents/content/2026/abc-123-def/2026_12_01_090015/meetingcom/meeting-en/description.md",
                ],
            ],
        ],
    ];

    /**
     * Set up mocks and the action under test.
     *
     * Config:
     *  - pnc.ai.timeout = 600 (seconds)
     *  - concurrency.default = "fork" (parallel by default)
     */
    protected function setUp(): void
    {
        parent::setUp();

        config([
            "pnc.ai.timeout" => 600,
            "concurrency.default" => "fork",
        ]);

        $this->transformer = Mockery::mock(TemplateTransformerInterface::class);
        $this->persistence = Mockery::mock(ContentPersistenceInterface::class);

        $this->action = new TemplateAgentContentAction(
            $this->transformer,
            $this->persistence,
        );
    }

    /**
     * Clean up Mockery after each test.
     */
    protected function tearDown(): void
    {
        Mockery::close();
        parent::tearDown();
    }

    // ─────────────────────────────────────────────────────────────────────
    // Helpers
    // ─────────────────────────────────────────────────────────────────────

    /**
     * The standard return shape from TemplateTransformerInterface::transform().
     *
     * @param array $overrides Optional key-value overrides for specific tests.
     */
    private function transformResult(array $overrides = []): array
    {
        return array_merge(
            [
                "raw_json_fields" => [
                    "title" => "Test Title",
                    "body" => "Test body",
                ],
                "markdown" => "# Test Title\n\nTest body",
                "html" => "<h1>Test Title</h1>\n<p>Test body</p>",
                "description" => "A test description",
            ],
            $overrides,
        );
    }

    /**
     * Set up the persistence mock to expect all four save calls for one track.
     *
     * @param array $trackInfo The trackInfo array (provides the file paths).
     * @param array $result    The transform result (provides the content).
     */
    private function expectPersistence(array $trackInfo, array $result): void
    {
        $this->persistence
            ->shouldReceive("saveJson")
            ->once()
            ->with($trackInfo["content_path_json"], $result["raw_json_fields"]);

        $this->persistence
            ->shouldReceive("saveMarkdown")
            ->once()
            ->with($trackInfo["content_path_markdown"], $result["markdown"]);

        $this->persistence
            ->shouldReceive("saveHtml")
            ->once()
            ->with($trackInfo["content_path_html"], $result["html"]);

        $this->persistence
            ->shouldReceive("saveMarkdown")
            ->once()
            ->with($trackInfo["content_description"], $result["description"]);
    }

    // ─────────────────────────────────────────────────────────────────────
    // Parallel execution (Concurrency success)
    // ─────────────────────────────────────────────────────────────────────

    /**
     * When the concurrency driver is "fork" (not "sync"), execute() delegates
     * all tasks to Concurrency::driver("fork")->run() and returns the results
     * as-is. The transformer and persistence are NOT called directly — they
     * run inside the forked processes.
     */
    #[Test]
    public function execute_runs_tasks_in_parallel_via_concurrency(): void
    {
        $expectedResults = [
            "blog.com/blog-en" => "Success: [blog.com/blog-en] saved.",
            "meeting.com/meeting-en" =>
                "Success: [meeting.com/meeting-en] saved.",
        ];

        $driver = Mockery::mock();
        $driver
            ->shouldReceive("run")
            ->once()
            ->withArgs(function ($tasks, $timeout): bool {
                return is_array($tasks) &&
                    count($tasks) === 2 &&
                    array_key_exists("blog.com/blog-en", $tasks) &&
                    array_key_exists("meeting.com/meeting-en", $tasks) &&
                    $timeout === 600;
            })
            ->andReturn($expectedResults);

        Concurrency::shouldReceive("driver")
            ->once()
            ->with("fork")
            ->andReturn($driver);

        $result = $this->action->execute($this->structure);

        $this->assertSame($expectedResults, $result);
    }

    // ─────────────────────────────────────────────────────────────────────
    // Fallback: sync driver
    // ─────────────────────────────────────────────────────────────────────

    /**
     * When the concurrency default driver is "sync", execute() falls back to
     * sequential execution. The transformer is called with (template, contentData)
     * and the persistence interface receives all four save calls per track.
     */
    #[Test]
    public function execute_falls_back_to_sequential_when_sync(): void
    {
        config(["concurrency.default" => "sync"]);

        $track1 = $this->structure["tracks"]["blog.com"]["blog-en"];
        $track2 = $this->structure["tracks"]["meeting.com"]["meeting-en"];

        $result1 = $this->transformResult();
        $result2 = $this->transformResult([
            "raw_json_fields" => [
                "title" => "Meeting",
                "body" => "Meeting body",
            ],
            "markdown" => "# Meeting\n\nMeeting body",
            "html" => "<h1>Meeting</h1>\n<p>Meeting body</p>",
            "description" => "Meeting description",
        ]);

        // Transformer: called with (template, contentData) — 2 args.
        $this->transformer
            ->shouldReceive("transform")
            ->once()
            ->with("blog_post", ["text" => "Generated blog content"])
            ->andReturn($result1);

        $this->transformer
            ->shouldReceive("transform")
            ->once()
            ->with("social_media", ["text" => "Generated meeting content"])
            ->andReturn($result2);

        // Persistence: four saves per track.
        $this->expectPersistence($track1, $result1);
        $this->expectPersistence($track2, $result2);

        $result = $this->action->execute($this->structure);

        $this->assertCount(2, $result);
        $this->assertSame(
            "Success: [blog.com/blog-en] saved.",
            $result["blog.com/blog-en"],
        );
        $this->assertSame(
            "Success: [meeting.com/meeting-en] saved.",
            $result["meeting.com/meeting-en"],
        );
    }

    // ─────────────────────────────────────────────────────────────────────
    // Fallback: Concurrency throws
    // ─────────────────────────────────────────────────────────────────────

    /**
     * When Concurrency::driver("fork")->run() throws (e.g. fork failure),
     * execute() catches the \Throwable and falls back to sequential execution.
     */
    #[Test]
    public function execute_falls_back_when_concurrency_throws(): void
    {
        $driver = Mockery::mock();
        $driver
            ->shouldReceive("run")
            ->once()
            ->andThrow(new \RuntimeException("Fork failed"));

        Concurrency::shouldReceive("driver")
            ->once()
            ->with("fork")
            ->andReturn($driver);

        $track1 = $this->structure["tracks"]["blog.com"]["blog-en"];
        $track2 = $this->structure["tracks"]["meeting.com"]["meeting-en"];

        $result1 = $this->transformResult();
        $result2 = $this->transformResult();

        $this->transformer
            ->shouldReceive("transform")
            ->once()
            ->with("blog_post", ["text" => "Generated blog content"])
            ->andReturn($result1);

        $this->transformer
            ->shouldReceive("transform")
            ->once()
            ->with("social_media", ["text" => "Generated meeting content"])
            ->andReturn($result2);

        $this->expectPersistence($track1, $result1);
        $this->expectPersistence($track2, $result2);

        $result = $this->action->execute($this->structure);

        $this->assertCount(2, $result);
        $this->assertStringContainsString(
            "Success",
            $result["blog.com/blog-en"],
        );
        $this->assertStringContainsString(
            "Success",
            $result["meeting.com/meeting-en"],
        );
    }

    // ─────────────────────────────────────────────────────────────────────
    // Fallback: individual task error
    // ─────────────────────────────────────────────────────────────────────

    /**
     * In fallback (sequential) mode, a per-track exception is caught and
     * returned as an error message. The remaining tracks still execute.
     */
    #[Test]
    public function execute_catches_per_track_errors_in_fallback(): void
    {
        config(["concurrency.default" => "sync"]);

        $track1 = $this->structure["tracks"]["blog.com"]["blog-en"];
        $result1 = $this->transformResult();

        // Track 1 succeeds.
        $this->transformer
            ->shouldReceive("transform")
            ->once()
            ->with("blog_post", ["text" => "Generated blog content"])
            ->andReturn($result1);

        $this->expectPersistence($track1, $result1);

        // Track 2 fails.
        $this->transformer
            ->shouldReceive("transform")
            ->once()
            ->with("social_media", ["text" => "Generated meeting content"])
            ->andThrow(
                new \InvalidArgumentException("Content markdown not found"),
            );

        $result = $this->action->execute($this->structure);

        $this->assertStringContainsString(
            "Success",
            $result["blog.com/blog-en"],
        );
        $this->assertStringContainsString(
            "Error",
            $result["meeting.com/meeting-en"],
        );
        $this->assertStringContainsString(
            "meeting.com/meeting-en",
            $result["meeting.com/meeting-en"],
        );
        $this->assertStringContainsString(
            "Content markdown not found",
            $result["meeting.com/meeting-en"],
        );
    }

    // ─────────────────────────────────────────────────────────────────────
    // Content resolution from workflow_results
    // ─────────────────────────────────────────────────────────────────────

    /**
     * The transformer receives ONLY this track's content slice, not the full
     * workflow_results array. Resolution uses the composite key
     * "{domain}/{trackKey}" first, then falls back to the bare track key.
     */
    #[Test]
    public function execute_passes_track_specific_content_to_transformer(): void
    {
        config(["concurrency.default" => "sync"]);

        $track1 = $this->structure["tracks"]["blog.com"]["blog-en"];
        $track2 = $this->structure["tracks"]["meeting.com"]["meeting-en"];

        $result1 = $this->transformResult();
        $result2 = $this->transformResult();

        // Each track gets its own slice, not the full workflow_results.
        $this->transformer
            ->shouldReceive("transform")
            ->once()
            ->with("blog_post", ["text" => "Generated blog content"])
            ->andReturn($result1);

        $this->transformer
            ->shouldReceive("transform")
            ->once()
            ->with("social_media", ["text" => "Generated meeting content"])
            ->andReturn($result2);

        $this->expectPersistence($track1, $result1);
        $this->expectPersistence($track2, $result2);

        $this->action->execute($this->structure);
    }

    /**
     * When "workflow_results" is absent from the structure, each track
     * receives an empty array as the contentData argument.
     */
    #[Test]
    public function execute_passes_empty_array_when_no_workflow_results(): void
    {
        config(["concurrency.default" => "sync"]);

        $structure = $this->structure;
        unset($structure["workflow_results"]);

        $track1 = $structure["tracks"]["blog.com"]["blog-en"];
        $track2 = $structure["tracks"]["meeting.com"]["meeting-en"];

        $result1 = $this->transformResult();
        $result2 = $this->transformResult();

        $this->transformer
            ->shouldReceive("transform")
            ->once()
            ->with("blog_post", [])
            ->andReturn($result1);

        $this->transformer
            ->shouldReceive("transform")
            ->once()
            ->with("social_media", [])
            ->andReturn($result2);

        $this->expectPersistence($track1, $result1);
        $this->expectPersistence($track2, $result2);

        $this->action->execute($structure);
    }

    /**
     * When the composite key is not found in workflow_results but the bare
     * track key IS found, the bare key's value is used (fallback resolution).
     */
    #[Test]
    public function execute_falls_back_to_bare_track_key_for_content(): void
    {
        config(["concurrency.default" => "sync"]);

        $structure = $this->structure;
        // Use bare track keys instead of composite keys.
        $structure["workflow_results"] = [
            "blog-en" => ["text" => "Bare key content"],
            "meeting-en" => ["text" => "Bare key meeting"],
        ];

        $track1 = $structure["tracks"]["blog.com"]["blog-en"];
        $track2 = $structure["tracks"]["meeting.com"]["meeting-en"];

        $result1 = $this->transformResult();
        $result2 = $this->transformResult();

        $this->transformer
            ->shouldReceive("transform")
            ->once()
            ->with("blog_post", ["text" => "Bare key content"])
            ->andReturn($result1);

        $this->transformer
            ->shouldReceive("transform")
            ->once()
            ->with("social_media", ["text" => "Bare key meeting"])
            ->andReturn($result2);

        $this->expectPersistence($track1, $result1);
        $this->expectPersistence($track2, $result2);

        $this->action->execute($structure);
    }

    // ─────────────────────────────────────────────────────────────────────
    // Timeout config
    // ─────────────────────────────────────────────────────────────────────

    /**
     * The timeout passed to Concurrency::run() is read from pnc.ai.timeout.
     */
    #[Test]
    public function execute_uses_configured_timeout_for_concurrency(): void
    {
        config(["pnc.ai.timeout" => 120]);

        $driver = Mockery::mock();
        $driver
            ->shouldReceive("run")
            ->once()
            ->withArgs(function ($tasks, $timeout): bool {
                return $timeout === 120;
            })
            ->andReturn([]);

        Concurrency::shouldReceive("driver")
            ->once()
            ->with("fork")
            ->andReturn($driver);

        $this->action->execute($this->structure);
    }

    /**
     * When pnc.ai.timeout is not set, the default of 600 is used.
     */
    #[Test]
    public function execute_uses_default_timeout_when_not_configured(): void
    {
        // Remove the key entirely so config() falls back to the default.
        $pnc = config("pnc");
        unset($pnc["ai"]["timeout"]);
        config()->set("pnc", $pnc);

        $driver = Mockery::mock();
        $driver
            ->shouldReceive("run")
            ->once()
            ->withArgs(function ($tasks, $timeout): bool {
                return $timeout === 600;
            })
            ->andReturn([]);

        Concurrency::shouldReceive("driver")
            ->once()
            ->with("fork")
            ->andReturn($driver);

        $this->action->execute($this->structure);
    }

    // ─────────────────────────────────────────────────────────────────────
    // Edge cases
    // ─────────────────────────────────────────────────────────────────────

    /**
     * When the structure has no "tracks" key, execute() returns an empty array
     * without calling the transformer or persistence.
     */
    #[Test]
    public function execute_returns_empty_when_no_tracks(): void
    {
        config(["concurrency.default" => "sync"]);

        $result = $this->action->execute(["uuid" => "empty"]);

        $this->assertSame([], $result);
    }

    /**
     * When the structure has tracks but no "workflow_results", the action
     * still executes — each track receives empty content and the transformer
     * is called (it may produce empty output).
     */
    #[Test]
    public function execute_still_runs_tracks_without_workflow_results(): void
    {
        config(["concurrency.default" => "sync"]);

        $structure = $this->structure;
        unset($structure["workflow_results"]);

        $track1 = $structure["tracks"]["blog.com"]["blog-en"];
        $track2 = $structure["tracks"]["meeting.com"]["meeting-en"];

        $result1 = $this->transformResult([
            "raw_json_fields" => [],
            "markdown" => "",
            "html" => "",
            "description" => "",
        ]);
        $result2 = $result1;

        $this->transformer
            ->shouldReceive("transform")
            ->once()
            ->with("blog_post", [])
            ->andReturn($result1);

        $this->transformer
            ->shouldReceive("transform")
            ->once()
            ->with("social_media", [])
            ->andReturn($result2);

        $this->expectPersistence($track1, $result1);
        $this->expectPersistence($track2, $result2);

        $result = $this->action->execute($structure);

        $this->assertCount(2, $result);
        $this->assertStringContainsString(
            "Success",
            $result["blog.com/blog-en"],
        );
    }
}
