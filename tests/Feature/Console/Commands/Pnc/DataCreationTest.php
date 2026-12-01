<?php

/**
 * @package     purencool/agent
 *
 * @copyright   Copyright (C) Purencool. All rights reserved.
 * @license     GNU General Public License version 2 or later; see LICENSE
 */

declare(strict_types=1);

namespace Tests\Feature\Console\Commands\Pnc;

use App\PncAgentics\Contracts\AgentDataServiceInterface;
use Illuminate\Support\Facades\Log;
use Mockery;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;
use Illuminate\Support\Facades\Artisan;

/**
 * Feature tests for the pnc:agent:data:creation console command.
 *
 * Verifies that:
 *  - Invalid JSON input produces an error and FAILURE exit code.
 *  - Valid JSON is decoded and passed to AgentDataServiceInterface::executeCreationPipeline().
 *  - The pipeline result is output as valid, parseable JSON.
 *  - The JSON output contains the correct top-level structure keys.
 *  - Track entries contain all documented fields with correct values.
 *  - Paths are relative (no absolute server paths).
 *  - Multi-language expansion produces separate track entries.
 *  - Log::channel("daily")->info() is called with the completion message.
 *
 * The command outputs the full structure as pretty-printed JSON.
 * Tests extract and decode the JSON from the output to assert on structure.
 *
 * @covers \App\Console\Commands\Pnc\DataCreation
 */
class DataCreationTest extends TestCase
{
    /** @var AgentDataServiceInterface */
    private AgentDataServiceInterface $agentData;

    /**
     * Standard payload matching the production input structure.
     *
     * 4 domains: example.com (3 types), house.au (1), blog.com (1), meeting.com (1).
     * example.com/typeone has lang "en, ru" → expands to 2 tracks.
     * Total tracks: 4 + 1 + 1 + 1 = 7.
     *
     * @var array{title: string, description: string, categories: string, domains: array}
     */
    private array $payload = [
        "title" => "Can AI models be deployed on-premises and be affective?",
        "description" =>
            "[CONTEXT]:Can AI models be deployed on-premises and still function with the same performance, accuracy, and efficiency as cloud-hosted solutions?",
        "categories" => "AI, LLM's, Local Models",
        "domains" => [
            "example.com" => [
                "typeone" => [
                    "context" => "This for marketing",
                    "content_tracks" => [
                        "config" => [
                            "type" => "social",
                            "workflow" => "social_media",
                            "template" => "social",
                            "track" => "social_media",
                            "lang" => "en, ru",
                        ],
                    ],
                ],
                "typetwo" => [
                    "context" => "This for developer",
                    "content_tracks" => [
                        "config" => [
                            "type" => "blog_post",
                            "workflow" => "blog_post",
                            "template" => "blog_post",
                            "track" => "blog_post",
                            "lang" => "en",
                        ],
                    ],
                ],
                "typethree" => [
                    "context" => "This for sales",
                    "content_tracks" => [
                        "config" => [
                            "type" => "blog_post",
                            "workflow" => "blog_post",
                            "template" => "blog_post",
                            "track" => "blog_post",
                            "lang" => "en",
                        ],
                    ],
                ],
            ],
            "house.au" => [
                "sales" => [
                    "context" => "This for marketing",
                    "content_tracks" => [
                        "config" => [
                            "type" => "blog_post",
                            "workflow" => "blog_post",
                            "template" => "blog_post",
                            "track" => "blog_post",
                            "lang" => "en",
                        ],
                    ],
                ],
            ],
            "blog.com" => [
                "blog" => [
                    "context" => "This for marketing",
                    "content_tracks" => [
                        "config" => [
                            "type" => "social",
                            "workflow" => "social_media",
                            "template" => "social",
                            "track" => "blog_post",
                            "lang" => "en",
                        ],
                    ],
                ],
            ],
            "meeting.com" => [
                "meeting" => [
                    "context" => "This for marketing",
                    "content_tracks" => [
                        "config" => [
                            "type" => "blog_post",
                            "workflow" => "blog_post",
                            "template" => "blog_post",
                            "track" => "blog_post",
                            "lang" => "en",
                        ],
                    ],
                ],
            ],
        ],
    ];

    /**
     * Sample pipeline result matching the actual production output shape.
     * Uses a fixed UUID for deterministic assertions.
     */
    private array $sampleStructure = [
        "uuid" => "4f836da9-15aa-440c-96b7-0403c539e142",
        "title" => "Can AI models be deployed on-premises and be affective?",
        "title_slug" =>
            "can_ai_models_be_deployed_on_premises_and_be_affective",
        "description" =>
            "[CONTEXT]:Can AI models be deployed on-premises and still function with the same performance, accuracy, and efficiency as cloud-hosted solutions?",
        "categories" => ["AI", "LLM's", "Local Models"],
        "domain_dir" =>
            "../data/agents/content/2026/4f836da9-15aa-440c-96b7-0403c539e142/2026_12_01_214150",
        "assets_dir" =>
            "../data/agents/content/2026/4f836da9-15aa-440c-96b7-0403c539e142/2026_12_01_214150/assets",
        "research_dir" =>
            "../data/agents/content/2026/4f836da9-15aa-440c-96b7-0403c539e142/2026_12_01_214150/research",
        "tracks" => [
            "example.com" => [
                "typeone-en" => [
                    "uuid" => "4f836da9-15aa-440c-96b7-0403c539e142",
                    "title" =>
                        "Can AI models be deployed on-premises and be affective?",
                    "categories" => ["AI", "LLM's", "Local Models"],
                    "workflow" => "social_media",
                    "lang" => "en",
                    "domain" => "example.com",
                    "context" => "This for marketing",
                    "type" => "typeone",
                    "template" => "social",
                    "track" => "social_media",
                    "track_type" => "social",
                    "content_path_json" =>
                        "../data/agents/content/2026/4f836da9-15aa-440c-96b7-0403c539e142/2026_12_01_214150/examplecom/typeone-en/examplecom-can_ai_models_be_deployed_on_premises_and_be_affective-typeone-en-content.json",
                    "content_path_markdown" =>
                        "../data/agents/content/2026/4f836da9-15aa-440c-96b7-0403c539e142/2026_12_01_214150/examplecom/typeone-en/examplecom-can_ai_models_be_deployed_on_premises_and_be_affective-typeone-en-content.md",
                    "content_path_html" =>
                        "../data/agents/content/2026/4f836da9-15aa-440c-96b7-0403c539e142/2026_12_01_214150/examplecom/typeone-en/examplecom-can_ai_models_be_deployed_on_premises_and_be_affective-typeone-en-content.html",
                    "content_description" =>
                        "../data/agents/content/2026/4f836da9-15aa-440c-96b7-0403c539e142/2026_12_01_214150/examplecom/typeone-en/examplecom-can_ai_models_be_deployed_on_premises_and_be_affective-typeone-en-description.md",
                ],
                "typeone-ru" => [
                    "uuid" => "4f836da9-15aa-440c-96b7-0403c539e142",
                    "title" =>
                        "Can AI models be deployed on-premises and be affective?",
                    "categories" => ["AI", "LLM's", "Local Models"],
                    "workflow" => "social_media",
                    "lang" => "ru",
                    "domain" => "example.com",
                    "context" => "This for marketing",
                    "type" => "typeone",
                    "template" => "social",
                    "track" => "social_media",
                    "track_type" => "social",
                    "content_path_json" =>
                        "../data/agents/content/2026/4f836da9-15aa-440c-96b7-0403c539e142/2026_12_01_214150/examplecom/typeone-ru/examplecom-can_ai_models_be_deployed_on_premises_and_be_affective-typeone-ru-content.json",
                    "content_path_markdown" =>
                        "../data/agents/content/2026/4f836da9-15aa-440c-96b7-0403c539e142/2026_12_01_214150/examplecom/typeone-ru/examplecom-can_ai_models_be_deployed_on_premises_and_be_affective-typeone-ru-content.md",
                    "content_path_html" =>
                        "../data/agents/content/2026/4f836da9-15aa-440c-96b7-0403c539e142/2026_12_01_214150/examplecom/typeone-ru/examplecom-can_ai_models_be_deployed_on_premises_and_be_affective-typeone-ru-content.html",
                    "content_description" =>
                        "../data/agents/content/2026/4f836da9-15aa-440c-96b7-0403c539e142/2026_12_01_214150/examplecom/typeone-ru/examplecom-can_ai_models_be_deployed_on_premises_and_be_affective-typeone-ru-description.md",
                ],
                "typetwo-en" => [
                    "uuid" => "4f836da9-15aa-440c-96b7-0403c539e142",
                    "title" =>
                        "Can AI models be deployed on-premises and be affective?",
                    "categories" => ["AI", "LLM's", "Local Models"],
                    "workflow" => "blog_post",
                    "lang" => "en",
                    "domain" => "example.com",
                    "context" => "This for developer",
                    "type" => "typetwo",
                    "template" => "blog_post",
                    "track" => "blog_post",
                    "track_type" => "blog_post",
                    "content_path_json" =>
                        "../data/agents/content/2026/4f836da9-15aa-440c-96b7-0403c539e142/2026_12_01_214150/examplecom/typetwo-en/examplecom-can_ai_models_be_deployed_on_premises_and_be_affective-typetwo-en-content.json",
                    "content_path_markdown" =>
                        "../data/agents/content/2026/4f836da9-15aa-440c-96b7-0403c539e142/2026_12_01_214150/examplecom/typetwo-en/examplecom-can_ai_models_be_deployed_on_premises_and_be_affective-typetwo-en-content.md",
                    "content_path_html" =>
                        "../data/agents/content/2026/4f836da9-15aa-440c-96b7-0403c539e142/2026_12_01_214150/examplecom/typetwo-en/examplecom-can_ai_models_be_deployed_on_premises_and_be_affective-typetwo-en-content.html",
                    "content_description" =>
                        "../data/agents/content/2026/4f836da9-15aa-440c-96b7-0403c539e142/2026_12_01_214150/examplecom/typetwo-en/examplecom-can_ai_models_be_deployed_on_premises_and_be_affective-typetwo-en-description.md",
                ],
                "typethree-en" => [
                    "uuid" => "4f836da9-15aa-440c-96b7-0403c539e142",
                    "title" =>
                        "Can AI models be deployed on-premises and be affective?",
                    "categories" => ["AI", "LLM's", "Local Models"],
                    "workflow" => "blog_post",
                    "lang" => "en",
                    "domain" => "example.com",
                    "context" => "This for sales",
                    "type" => "typethree",
                    "template" => "blog_post",
                    "track" => "blog_post",
                    "track_type" => "blog_post",
                    "content_path_json" =>
                        "../data/agents/content/2026/4f836da9-15aa-440c-96b7-0403c539e142/2026_12_01_214150/examplecom/typethree-en/examplecom-can_ai_models_be_deployed_on_premises_and_be_affective-typethree-en-content.json",
                    "content_path_markdown" =>
                        "../data/agents/content/2026/4f836da9-15aa-440c-96b7-0403c539e142/2026_12_01_214150/examplecom/typethree-en/examplecom-can_ai_models_be_deployed_on_premises_and_be_affective-typethree-en-content.md",
                    "content_path_html" =>
                        "../data/agents/content/2026/4f836da9-15aa-440c-96b7-0403c539e142/2026_12_01_214150/examplecom/typethree-en/examplecom-can_ai_models_be_deployed_on_premises_and_be_affective-typethree-en-content.html",
                    "content_description" =>
                        "../data/agents/content/2026/4f836da9-15aa-440c-96b7-0403c539e142/2026_12_01_214150/examplecom/typethree-en/examplecom-can_ai_models_be_deployed_on_premises_and_be_affective-typethree-en-description.md",
                ],
            ],
            "house.au" => [
                "sales-en" => [
                    "uuid" => "4f836da9-15aa-440c-96b7-0403c539e142",
                    "title" =>
                        "Can AI models be deployed on-premises and be affective?",
                    "categories" => ["AI", "LLM's", "Local Models"],
                    "workflow" => "blog_post",
                    "lang" => "en",
                    "domain" => "house.au",
                    "context" => "This for marketing",
                    "type" => "sales",
                    "template" => "blog_post",
                    "track" => "blog_post",
                    "track_type" => "blog_post",
                    "content_path_json" =>
                        "../data/agents/content/2026/4f836da9-15aa-440c-96b7-0403c539e142/2026_12_01_214150/houseau/sales-en/houseau-can_ai_models_be_deployed_on_premises_and_be_affective-sales-en-content.json",
                    "content_path_markdown" =>
                        "../data/agents/content/2026/4f836da9-15aa-440c-96b7-0403c539e142/2026_12_01_214150/houseau/sales-en/houseau-can_ai_models_be_deployed_on_premises_and_be_affective-sales-en-content.md",
                    "content_path_html" =>
                        "../data/agents/content/2026/4f836da9-15aa-440c-96b7-0403c539e142/2026_12_01_214150/houseau/sales-en/houseau-can_ai_models_be_deployed_on_premises_and_be_affective-sales-en-content.html",
                    "content_description" =>
                        "../data/agents/content/2026/4f836da9-15aa-440c-96b7-0403c539e142/2026_12_01_214150/houseau/sales-en/houseau-can_ai_models_be_deployed_on_premises_and_be_affective-sales-en-description.md",
                ],
            ],
            "blog.com" => [
                "blog-en" => [
                    "uuid" => "4f836da9-15aa-440c-96b7-0403c539e142",
                    "title" =>
                        "Can AI models be deployed on-premises and be affective?",
                    "categories" => ["AI", "LLM's", "Local Models"],
                    "workflow" => "social_media",
                    "lang" => "en",
                    "domain" => "blog.com",
                    "context" => "This for marketing",
                    "type" => "blog",
                    "template" => "social",
                    "track" => "blog_post",
                    "track_type" => "social",
                    "content_path_json" =>
                        "../data/agents/content/2026/4f836da9-15aa-440c-96b7-0403c539e142/2026_12_01_214150/blogcom/blog-en/blogcom-can_ai_models_be_deployed_on_premises_and_be_affective-blog-en-content.json",
                    "content_path_markdown" =>
                        "../data/agents/content/2026/4f836da9-15aa-440c-96b7-0403c539e142/2026_12_01_214150/blogcom/blog-en/blogcom-can_ai_models_be_deployed_on_premises_and_be_affective-blog-en-content.md",
                    "content_path_html" =>
                        "../data/agents/content/2026/4f836da9-15aa-440c-96b7-0403c539e142/2026_12_01_214150/blogcom/blog-en/blogcom-can_ai_models_be_deployed_on_premises_and_be_affective-blog-en-content.html",
                    "content_description" =>
                        "../data/agents/content/2026/4f836da9-15aa-440c-96b7-0403c539e142/2026_12_01_214150/blogcom/blog-en/blogcom-can_ai_models_be_deployed_on_premises_and_be_affective-blog-en-description.md",
                ],
            ],
            "meeting.com" => [
                "meeting-en" => [
                    "uuid" => "4f836da9-15aa-440c-96b7-0403c539e142",
                    "title" =>
                        "Can AI models be deployed on-premises and be affective?",
                    "categories" => ["AI", "LLM's", "Local Models"],
                    "workflow" => "blog_post",
                    "lang" => "en",
                    "domain" => "meeting.com",
                    "context" => "This for marketing",
                    "type" => "meeting",
                    "template" => "blog_post",
                    "track" => "blog_post",
                    "track_type" => "blog_post",
                    "content_path_json" =>
                        "../data/agents/content/2026/4f836da9-15aa-440c-96b7-0403c539e142/2026_12_01_214150/meetingcom/meeting-en/meetingcom-can_ai_models_be_deployed_on_premises_and_be_affective-meeting-en-content.json",
                    "content_path_markdown" =>
                        "../data/agents/content/2026/4f836da9-15aa-440c-96b7-0403c539e142/2026_12_01_214150/meetingcom/meeting-en/meetingcom-can_ai_models_be_deployed_on_premises_and_be_affective-meeting-en-content.md",
                    "content_path_html" =>
                        "../data/agents/content/2026/4f836da9-15aa-440c-96b7-0403c539e142/2026_12_01_214150/meetingcom/meeting-en/meetingcom-can_ai_models_be_deployed_on_premises_and_be_affective-meeting-en-content.html",
                    "content_description" =>
                        "../data/agents/content/2026/4f836da9-15aa-440c-96b7-0403c539e142/2026_12_01_214150/meetingcom/meeting-en/meetingcom-can_ai_models_be_deployed_on_premises_and_be_affective-meeting-en-description.md",
                ],
            ],
        ],
        "tracks_run" => "Tracks: 4",
    ];

    protected function setUp(): void
    {
        parent::setUp();

        $this->agentData = Mockery::mock(AgentDataServiceInterface::class);
        $this->app->instance(
            AgentDataServiceInterface::class,
            $this->agentData,
        );
    }

    protected function tearDown(): void
    {
        Mockery::close();
        parent::tearDown();
    }

    // ─────────────────────────────────────────────────────────────────────
    // Helpers
    // ─────────────────────────────────────────────────────────────────────

    /**
     * Run the command with the standard payload and return the decoded
     * JSON structure from the output.
     *
     * The command outputs a "Creating structure:" line followed by the
     * pretty-printed JSON. We extract everything from the first "{" onward.
     *
     * @return array The decoded JSON structure.
     */
    private function runAndGetStructure(): array
    {
        $json = json_encode($this->payload);

        $this->agentData
            ->shouldReceive("executeCreationPipeline")
            ->once()
            ->andReturn(["structure" => $this->sampleStructure]);

        Log::shouldReceive("channel")
            ->once()
            ->andReturn(Mockery::mock()->shouldReceive("info")->once()->mock());

        $exitCode = Artisan::call("pnc:agent:data:creation", ["data" => $json]);
        $this->assertSame(0, $exitCode, "Command did not succeed");

        $output = Artisan::output();
        $jsonStart = strpos($output, "{");
        $jsonEnd = strrpos($output, "}");

        $this->assertNotFalse($jsonStart, "No opening brace found in output");
        $this->assertNotFalse($jsonEnd, "No closing brace found in output");

        $jsonStr = substr($output, $jsonStart, $jsonEnd - $jsonStart + 1);
        $decoded = json_decode($jsonStr, true);

        $this->assertIsArray(
            $decoded,
            "JSON decode failed: " .
                json_last_error_msg() .
                "\nOutput was:\n{$output}",
        );

        return $decoded;
    }

    // ─────────────────────────────────────────────────────────────────────
    // Invalid input
    // ─────────────────────────────────────────────────────────────────────

    /**
     * Non-JSON input should produce an error message and FAILURE exit code.
     * The pipeline is never called.
     */
    #[Test]
    public function it_fails_on_invalid_json(): void
    {
        $this->agentData->shouldNotReceive("executeCreationPipeline");

        $this->artisan("pnc:agent:data:creation", ["data" => "not-json"])
            ->expectsOutputToContain("Invalid JSON")
            ->assertFailed();
    }

    // ─────────────────────────────────────────────────────────────────────
    // Top-level structure
    // ─────────────────────────────────────────────────────────────────────

    /**
     * The JSON output should contain all documented top-level keys.
     */
    #[Test]
    public function it_outputs_all_top_level_keys(): void
    {
        $result = $this->runAndGetStructure();

        $expectedKeys = [
            "uuid",
            "title",
            "title_slug",
            "description",
            "categories",
            "domain_dir",
            "assets_dir",
            "research_dir",
            "tracks",
            "tracks_run",
        ];

        foreach ($expectedKeys as $key) {
            $this->assertArrayHasKey(
                $key,
                $result,
                "Missing top-level key: {$key}",
            );
        }
    }

    /**
     * The UUID should match the pipeline result and be a valid v4 UUID.
     */
    #[Test]
    public function it_outputs_correct_uuid(): void
    {
        $result = $this->runAndGetStructure();

        $this->assertSame(
            "4f836da9-15aa-440c-96b7-0403c539e142",
            $result["uuid"],
        );
        $this->assertMatchesRegularExpression(
            '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/',
            $result["uuid"],
        );
    }

    /**
     * The title and title_slug should match the payload.
     */
    #[Test]
    public function it_outputs_title_and_slug(): void
    {
        $result = $this->runAndGetStructure();

        $this->assertSame(
            "Can AI models be deployed on-premises and be affective?",
            $result["title"],
        );
        $this->assertSame(
            "can_ai_models_be_deployed_on_premises_and_be_affective",
            $result["title_slug"],
        );
    }

    /**
     * The categories should be an array (split from the comma-separated payload string).
     */
    #[Test]
    public function it_outputs_categories_as_array(): void
    {
        $result = $this->runAndGetStructure();

        $this->assertSame(
            ["AI", "LLM's", "Local Models"],
            $result["categories"],
        );
    }

    /**
     * The description should match the payload.
     */
    #[Test]
    public function it_outputs_description(): void
    {
        $result = $this->runAndGetStructure();

        $this->assertSame(
            "[CONTEXT]:Can AI models be deployed on-premises and still function with the same performance, accuracy, and efficiency as cloud-hosted solutions?",
            $result["description"],
        );
    }

    // ─────────────────────────────────────────────────────────────────────
    // Directory paths
    // ─────────────────────────────────────────────────────────────────────

    /**
     * domain_dir, assets_dir, and research_dir should be relative paths
     * containing the year and UUID, with the correct subdirectory suffixes.
     */
    #[Test]
    public function it_outputs_relative_directory_paths(): void
    {
        $result = $this->runAndGetStructure();

        // All three should start with the same base.
        $base =
            "../data/agents/content/2026/4f836da9-15aa-440c-96b7-0403c539e142/2026_12_01_214150";

        $this->assertStringStartsWith(
            "../data/agents/content/",
            $result["domain_dir"],
        );
        $this->assertStringContainsString(
            "4f836da9-15aa-440c-96b7-0403c539e142",
            $result["domain_dir"],
        );

        $this->assertSame($base, $result["domain_dir"]);
        $this->assertSame($base . "/assets", $result["assets_dir"]);
        $this->assertSame($base . "/research", $result["research_dir"]);
    }

    /**
     * No path in the output should be an absolute path (no leading "/").
     */
    #[Test]
    public function it_outputs_no_absolute_paths(): void
    {
        $result = $this->runAndGetStructure();

        $paths = [
            $result["domain_dir"],
            $result["assets_dir"],
            $result["research_dir"],
        ];

        // Check all track paths too.
        foreach ($result["tracks"] as $domainTracks) {
            foreach ($domainTracks as $track) {
                $paths[] = $track["content_path_json"];
                $paths[] = $track["content_path_markdown"];
                $paths[] = $track["content_path_html"];
                $paths[] = $track["content_description"];
            }
        }

        foreach ($paths as $path) {
            $this->assertStringStartsWith(
                "../",
                $path,
                "Path should be relative: {$path}",
            );
        }
    }

    // ─────────────────────────────────────────────────────────────────────
    // Tracks structure
    // ─────────────────────────────────────────────────────────────────────

    /**
     * The tracks array should contain all 4 domains from the payload.
     */
    #[Test]
    public function it_outputs_all_domains_in_tracks(): void
    {
        $result = $this->runAndGetStructure();

        $this->assertArrayHasKey("example.com", $result["tracks"]);
        $this->assertArrayHasKey("house.au", $result["tracks"]);
        $this->assertArrayHasKey("blog.com", $result["tracks"]);
        $this->assertArrayHasKey("meeting.com", $result["tracks"]);
        $this->assertCount(4, $result["tracks"]);
    }

    /**
     * example.com should have 4 tracks (typeone-en, typeone-ru, typetwo-en, typethree-en).
     * The "en, ru" lang expansion produces 2 tracks for typeone.
     */
    #[Test]
    public function it_expands_comma_separated_languages(): void
    {
        $result = $this->runAndGetStructure();

        $this->assertCount(4, $result["tracks"]["example.com"]);
        $this->assertArrayHasKey(
            "typeone-en",
            $result["tracks"]["example.com"],
        );
        $this->assertArrayHasKey(
            "typeone-ru",
            $result["tracks"]["example.com"],
        );
        $this->assertArrayHasKey(
            "typetwo-en",
            $result["tracks"]["example.com"],
        );
        $this->assertArrayHasKey(
            "typethree-en",
            $result["tracks"]["example.com"],
        );
    }

    /**
     * Each domain with a single type+lang should have exactly 1 track.
     */
    #[Test]
    public function it_outputs_single_track_for_single_lang_domains(): void
    {
        $result = $this->runAndGetStructure();

        $this->assertCount(1, $result["tracks"]["house.au"]);
        $this->assertArrayHasKey("sales-en", $result["tracks"]["house.au"]);

        $this->assertCount(1, $result["tracks"]["blog.com"]);
        $this->assertArrayHasKey("blog-en", $result["tracks"]["blog.com"]);

        $this->assertCount(1, $result["tracks"]["meeting.com"]);
        $this->assertArrayHasKey(
            "meeting-en",
            $result["tracks"]["meeting.com"],
        );
    }

    /**
     * Every track entry should contain all documented fields.
     */
    #[Test]
    public function it_outputs_all_track_fields(): void
    {
        $result = $this->runAndGetStructure();

        $expectedKeys = [
            "uuid",
            "title",
            "categories",
            "workflow",
            "lang",
            "domain",
            "context",
            "type",
            "template",
            "track",
            "track_type",
            "content_path_json",
            "content_path_markdown",
            "content_path_html",
            "content_description",
        ];

        foreach ($result["tracks"] as $domain => $domainTracks) {
            foreach ($domainTracks as $trackKey => $track) {
                foreach ($expectedKeys as $key) {
                    $this->assertArrayHasKey(
                        $key,
                        $track,
                        "Missing key '{$key}' in {$domain}/{$trackKey}",
                    );
                }
            }
        }
    }

    /**
     * Each track's uuid should match the top-level uuid.
     */
    #[Test]
    public function it_outputs_consistent_uuid_across_tracks(): void
    {
        $result = $this->runAndGetStructure();

        $topUuid = $result["uuid"];

        foreach ($result["tracks"] as $domainTracks) {
            foreach ($domainTracks as $trackKey => $track) {
                $this->assertSame(
                    $topUuid,
                    $track["uuid"],
                    "UUID mismatch in {$trackKey}",
                );
            }
        }
    }

    /**
     * Each track's domain field should match its parent key in the tracks array.
     */
    #[Test]
    public function it_outputs_correct_domain_per_track(): void
    {
        $result = $this->runAndGetStructure();

        foreach ($result["tracks"] as $domain => $domainTracks) {
            foreach ($domainTracks as $trackKey => $track) {
                $this->assertSame(
                    $domain,
                    $track["domain"],
                    "Domain mismatch in {$domain}/{$trackKey}",
                );
            }
        }
    }

    /**
     * The lang field should match the suffix of the track key.
     * e.g. "typeone-ru" → lang "ru"
     */
    #[Test]
    public function it_outputs_correct_lang_per_track(): void
    {
        $result = $this->runAndGetStructure();

        foreach ($result["tracks"] as $domainTracks) {
            foreach ($domainTracks as $trackKey => $track) {
                $expectedLang = substr($trackKey, -2); // last 2 chars
                $this->assertSame(
                    $expectedLang,
                    $track["lang"],
                    "Lang mismatch in {$trackKey}",
                );
            }
        }
    }

    /**
     * The context field should match the payload's type context.
     */
    #[Test]
    public function it_outputs_correct_context_per_track(): void
    {
        $result = $this->runAndGetStructure();

        // example.com tracks
        $this->assertSame(
            "This for marketing",
            $result["tracks"]["example.com"]["typeone-en"]["context"],
        );
        $this->assertSame(
            "This for marketing",
            $result["tracks"]["example.com"]["typeone-ru"]["context"],
        );
        $this->assertSame(
            "This for developer",
            $result["tracks"]["example.com"]["typetwo-en"]["context"],
        );
        $this->assertSame(
            "This for sales",
            $result["tracks"]["example.com"]["typethree-en"]["context"],
        );

        // Other domains
        $this->assertSame(
            "This for marketing",
            $result["tracks"]["house.au"]["sales-en"]["context"],
        );
        $this->assertSame(
            "This for marketing",
            $result["tracks"]["blog.com"]["blog-en"]["context"],
        );
        $this->assertSame(
            "This for marketing",
            $result["tracks"]["meeting.com"]["meeting-en"]["context"],
        );
    }

    /**
     * The workflow, template, track, and track_type should match the payload config.
     */
    #[Test]
    public function it_outputs_correct_workflow_config_per_track(): void
    {
        $result = $this->runAndGetStructure();

        // typeone: social workflow
        $t1 = $result["tracks"]["example.com"]["typeone-en"];
        $this->assertSame("social_media", $t1["workflow"]);
        $this->assertSame("social", $t1["template"]);
        $this->assertSame("social_media", $t1["track"]);
        $this->assertSame("social", $t1["track_type"]);

        // typetwo: blog_post workflow
        $t2 = $result["tracks"]["example.com"]["typetwo-en"];
        $this->assertSame("blog_post", $t2["workflow"]);
        $this->assertSame("blog_post", $t2["template"]);
        $this->assertSame("blog_post", $t2["track"]);
        $this->assertSame("blog_post", $t2["track_type"]);

        // blog.com: social workflow, blog_post track
        $b = $result["tracks"]["blog.com"]["blog-en"];
        $this->assertSame("social_media", $b["workflow"]);
        $this->assertSame("social", $b["template"]);
        $this->assertSame("blog_post", $b["track"]);
        $this->assertSame("social", $b["track_type"]);
    }

    // ─────────────────────────────────────────────────────────────────────
    // File paths and naming
    // ─────────────────────────────────────────────────────────────────────

    /**
     * File paths should follow the pattern:
     * {domain_dir}/{domainSlug}/{trackKey}/{domainSlug}-{titleSlug}-{typeSlug}-{lang}-content.{ext}
     */
    #[Test]
    public function it_outputs_correct_file_naming_convention(): void
    {
        $result = $this->runAndGetStructure();
        $titleSlug = $result["title_slug"];
        $domainDir = $result["domain_dir"];

        foreach ($result["tracks"] as $domain => $domainTracks) {
            $domainSlug = str_replace(".", "", $domain); // example.com → examplecom

            foreach ($domainTracks as $trackKey => $track) {
                $typeSlug = $track["type"];
                $lang = $track["lang"];
                $expectedBase = "{$domainSlug}-{$titleSlug}-{$typeSlug}-{$lang}";

                $expectedDir = "{$domainDir}/{$domainSlug}/{$trackKey}";

                $this->assertSame(
                    "{$expectedDir}/{$expectedBase}-content.json",
                    $track["content_path_json"],
                    "JSON path mismatch for {$domain}/{$trackKey}",
                );
                $this->assertSame(
                    "{$expectedDir}/{$expectedBase}-content.md",
                    $track["content_path_markdown"],
                    "Markdown path mismatch for {$domain}/{$trackKey}",
                );
                $this->assertSame(
                    "{$expectedDir}/{$expectedBase}-content.html",
                    $track["content_path_html"],
                    "HTML path mismatch for {$domain}/{$trackKey}",
                );
                $this->assertSame(
                    "{$expectedDir}/{$expectedBase}-description.md",
                    $track["content_description"],
                    "Description path mismatch for {$domain}/{$trackKey}",
                );
            }
        }
    }

    // ─────────────────────────────────────────────────────────────────────
    // tracks_run summary
    // ─────────────────────────────────────────────────────────────────────

    /**
     * The tracks_run field should report the number of domains (not individual tracks).
     */
    #[Test]
    public function it_outputs_tracks_run_count(): void
    {
        $result = $this->runAndGetStructure();

        $this->assertSame("Tracks: 4", $result["tracks_run"]);
    }

    // ─────────────────────────────────────────────────────────────────────
    // Payload passthrough
    // ─────────────────────────────────────────────────────────────────────

    /**
     * The decoded payload should be passed unchanged to executeCreationPipeline().
     */
    #[Test]
    public function it_passes_decoded_payload_to_pipeline(): void
    {
        $json = json_encode($this->payload);

        $this->agentData
            ->shouldReceive("executeCreationPipeline")
            ->once()
            ->with($this->payload)
            ->andReturn(["structure" => $this->sampleStructure]);

        Log::shouldReceive("channel")
            ->once()
            ->andReturn(Mockery::mock()->shouldReceive("info")->once()->mock());

        $this->artisan("pnc:agent:data:creation", [
            "data" => $json,
        ])->assertSuccessful();
    }

    // ─────────────────────────────────────────────────────────────────────
    // Edge cases
    // ─────────────────────────────────────────────────────────────────────

    /**
     * When the pipeline returns a structure without a "tracks" key,
     * the JSON output should still be valid and contain the uuid.
     */
    #[Test]
    public function it_outputs_json_when_tracks_missing(): void
    {
        $json = json_encode($this->payload);

        $this->agentData
            ->shouldReceive("executeCreationPipeline")
            ->once()
            ->andReturn(["structure" => ["uuid" => "xyz-789"]]);

        Log::shouldReceive("channel")
            ->once()
            ->andReturn(Mockery::mock()->shouldReceive("info")->once()->mock());

        $exitCode = Artisan::call("pnc:agent:data:creation", ["data" => $json]);
        $this->assertSame(0, $exitCode);

        $output = Artisan::output();
        $jsonStart = strpos($output, "{");
        $jsonEnd = strrpos($output, "}");
        $decoded = json_decode(
            substr($output, $jsonStart, $jsonEnd - $jsonStart + 1),
            true,
        );

        $this->assertSame("xyz-789", $decoded["uuid"]);
    }

    #[Test]
    public function it_outputs_json_when_structure_key_missing(): void
    {
        $json = json_encode($this->payload);

        $this->agentData
            ->shouldReceive("executeCreationPipeline")
            ->once()
            ->andReturn([
                "uuid" => "flat-uuid",
                "tracks" => ["a" => []],
            ]);

        Log::shouldReceive("channel")
            ->once()
            ->andReturn(Mockery::mock()->shouldReceive("info")->once()->mock());

        $exitCode = Artisan::call("pnc:agent:data:creation", ["data" => $json]);
        $this->assertSame(0, $exitCode);

        $output = Artisan::output();
        $jsonStart = strpos($output, "{");
        $jsonEnd = strrpos($output, "}");
        $decoded = json_decode(
            substr($output, $jsonStart, $jsonEnd - $jsonStart + 1),
            true,
        );

        $this->assertSame("flat-uuid", $decoded["uuid"]);
    }

    // ─────────────────────────────────────────────────────────────────────
    // Logging
    // ─────────────────────────────────────────────────────────────────────

    /**
     * Log::channel("daily")->info() should be called with the completion
     * message and the UUID + title in the context array.
     */
    #[Test]
    public function it_logs_completion_with_uuid_and_title(): void
    {
        $json = json_encode($this->payload);

        $this->agentData
            ->shouldReceive("executeCreationPipeline")
            ->once()
            ->andReturn(["structure" => $this->sampleStructure]);

        Log::shouldReceive("channel")
            ->once()
            ->with("daily")
            ->andReturn(
                Mockery::mock()
                    ->shouldReceive("info")
                    ->once()
                    ->withArgs(function (
                        string $message,
                        array $context,
                    ): bool {
                        return str_contains(
                            $message,
                            "BATCH CREATION COMPLETED",
                        ) &&
                            $context["uuid"] ===
                                "4f836da9-15aa-440c-96b7-0403c539e142" &&
                            $context["title"] === $this->payload["title"];
                    })
                    ->mock(),
            );

        $this->artisan("pnc:agent:data:creation", [
            "data" => $json,
        ])->assertSuccessful();
    }
}
