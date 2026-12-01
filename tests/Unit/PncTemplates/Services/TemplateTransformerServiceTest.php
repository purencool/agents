<?php

/**
 * @package     purencool/agent
 *
 * @copyright   Copyright (C) Purencool. All rights reserved.
 * @license     GNU General Public License version 2 or later; see LICENSE
 */

declare(strict_types=1);

namespace Tests\Unit\PncTemplates\Services;

use App\PncTemplates\Contracts\TemplateTransformerInterface;
use App\PncTemplates\Engine\MarkdownDocument;
use App\PncTemplates\Engine\MarkdownParser;
use App\PncTemplates\Engine\TemplateRenderer;
use App\PncTemplates\Services\TemplateTransformerService;
use InvalidArgumentException;
use Mockery;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Unit tests for {@see TemplateTransformerService}.
 *
 * The service is a pure formatter — no disk I/O, no persistence.
 * These tests verify:
 *
 *  - "text" key → MarkdownParser is called, its result passed to renderer.
 *  - Structured content (no "text" key) → MarkdownDocument constructed
 *    from keys, parser NOT called.
 *  - Empty contentData → empty MarkdownDocument, no crash.
 *  - Template resolution cascade: override → app → default → exception.
 *  - Invalid template JSON → InvalidArgumentException.
 *  - Return shape: raw_json_fields, markdown, html, description.
 *
 * Template files are real files on disk (File::get() is used, not mocked).
 * Config keys:
 *  - pnc.templates.override_dir  (relative path, resolved via base_path())
 *  - pnc.templates.templates_dir (absolute path)
 *
 * @covers \App\PncTemplates\Services\TemplateTransformerService
 */
final class TemplateTransformerServiceTest extends TestCase
{
    /** @var MockInterface&MarkdownParser */
    private MarkdownParser&MockInterface $parser;

    /** @var MockInterface&TemplateRenderer */
    private TemplateRenderer&MockInterface $renderer;

    /** @var TemplateTransformerService */
    private TemplateTransformerService $service;

    /** @var string Relative path for override dir (goes into config). */
    private string $overrideRelative;

    /** @var string Absolute path for override dir (where files are created). */
    private string $overrideAbsolute;

    /** @var string Absolute path for the app-level templates dir. */
    private string $templatesDir;

    /**
     * Set up mocks, temp template files, config, and service instance.
     *
     * Creates:
     *  - A temp override directory (relative to base_path()).
     *  - A temp app-level templates directory with a default.json.
     *  - Mocked MarkdownParser and TemplateRenderer.
     *  - A real TemplateTransformerService wired with the mocks.
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->parser = Mockery::mock(MarkdownParser::class);
        $this->renderer = Mockery::mock(TemplateRenderer::class);

        $this->service = new TemplateTransformerService(
            $this->parser,
            $this->renderer,
        );

        // Override dir: relative path in config, absolute on disk.
        $this->overrideRelative = "test_template_overrides_" . uniqid();
        $this->overrideAbsolute = base_path($this->overrideRelative);
        mkdir($this->overrideAbsolute, 0755, true);

        // App-level templates dir: absolute path.
        $this->templatesDir = sys_get_temp_dir() . "/pnc_templates_" . uniqid();
        mkdir($this->templatesDir, 0755, true);

        // Create a default template in the app-level dir.
        file_put_contents(
            $this->templatesDir . "/default.json",
            json_encode([
                "name" => "default",
                "fields" => [],
                "elements" => [],
            ]),
        );

        config()->set("pnc.templates.override_dir", null);
        config()->set("pnc.templates.templates_dir", $this->templatesDir);
    }

    /**
     * Clean up temp directories, reset config, close Mockery.
     */
    protected function tearDown(): void
    {
        $this->removeDirectory($this->overrideAbsolute);
        $this->removeDirectory($this->templatesDir);

        config()->set("pnc.templates.override_dir", null);
        config()->set("pnc.templates.templates_dir", null);

        Mockery::close();
        parent::tearDown();
    }

    // ─────────────────────────────────────────────────────────────
    // Helpers
    // ─────────────────────────────────────────────────────────────

    /**
     * A sample rendered result from TemplateRenderer.
     *
     * Mirrors the shape returned by TemplateRenderer::render():
     *  - raw_json_fields: structured fields extracted during rendering.
     *  - html_elements:   keyed map of element name → HTML string.
     *  - description:     short summary (optional).
     */
    private function renderResult(array $overrides = []): array
    {
        return array_merge(
            [
                "raw_json_fields" => ["title" => "Hello", "body" => "World"],
                "html_elements" => [
                    "header" => "<h1>Hello</h1>",
                    "body" => "<p>World</p>",
                ],
                "description" => "A test description",
            ],
            $overrides,
        );
    }

    /**
     * Recursively remove a directory and all its contents.
     */
    private function removeDirectory(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }

        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator(
                $dir,
                \FilesystemIterator::SKIP_DOTS,
            ),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );

        foreach ($items as $item) {
            $item->isDir()
                ? rmdir($item->getPathname())
                : unlink($item->getPathname());
        }

        rmdir($dir);
    }

    // ─────────────────────────────────────────────────────────────
    // Happy path — "text" key (markdown parsing)
    // ─────────────────────────────────────────────────────────────

    /**
     * When contentData contains a "text" key with a string value,
     * the parser IS called and its MarkdownDocument result is passed
     * to the renderer. The return includes the document's body() as markdown.
     */
    #[Test]
    public function transform_with_text_key_calls_parser(): void
    {
        $contentData = ["text" => "# Hello\n\nWorld"];
        $doc = new MarkdownDocument(
            title: "Hello",
            introduction: "",
            sections: [],
            conclusion: "",
            raw: "# Hello\n\nWorld",
        );

        $this->parser
            ->shouldReceive("parse")
            ->once()
            ->with("# Hello\n\nWorld")
            ->andReturn($doc);

        $this->renderer
            ->shouldReceive("render")
            ->once()
            ->withArgs(function ($parsed, array $template, array $data) use (
                $doc,
            ): bool {
                return $parsed === $doc && $data["text"] === "# Hello\n\nWorld";
            })
            ->andReturn($this->renderResult());

        $result = $this->service->transform("default", $contentData);

        $this->assertSame(
            ["title" => "Hello", "body" => "World"],
            $result["raw_json_fields"],
        );
        $this->assertIsString($result["markdown"]);
        $this->assertStringContainsString("<h1>", $result["html"]);
        $this->assertSame("A test description", $result["description"]);
    }

    // ─────────────────────────────────────────────────────────────
    // Happy path — structured content (no "text" key)
    // ─────────────────────────────────────────────────────────────

    /**
     * When contentData is a structured array (no "text" key), the parser
     * is NOT called. A MarkdownDocument is constructed from the structured
     * keys (title, introduction, sections, conclusion) and passed to the renderer.
     */
    #[Test]
    public function transform_with_structured_content_skips_parser(): void
    {
        $contentData = [
            "title" => "Hello",
            "introduction" => "Intro text",
            "sections" => ["Section A" => "Content A"],
            "conclusion" => "Conclusion text",
        ];

        $this->parser->shouldNotReceive("parse");

        $this->renderer
            ->shouldReceive("render")
            ->once()
            ->withArgs(function ($doc, array $template, array $data): bool {
                return $doc instanceof MarkdownDocument &&
                    $data["title"] === "Hello" &&
                    $data["conclusion"] === "Conclusion text";
            })
            ->andReturn($this->renderResult());

        $result = $this->service->transform("default", $contentData);

        $this->assertSame(
            ["title" => "Hello", "body" => "World"],
            $result["raw_json_fields"],
        );
        $this->assertNotEmpty($result["markdown"]);
    }

    /**
     * When contentData is an empty array, a MarkdownDocument with all
     * empty fields is constructed and passed to the renderer without error.
     */
    #[Test]
    public function transform_with_empty_content_data(): void
    {
        $this->parser->shouldNotReceive("parse");

        $this->renderer
            ->shouldReceive("render")
            ->once()
            ->withArgs(function ($doc, array $template, array $data): bool {
                return $doc instanceof MarkdownDocument && $data === [];
            })
            ->andReturn(
                $this->renderResult([
                    "raw_json_fields" => [],
                    "html_elements" => [],
                    "description" => "",
                ]),
            );

        $result = $this->service->transform("default", []);

        $this->assertSame([], $result["raw_json_fields"]);
        $this->assertSame("", $result["html"]);
        $this->assertSame("", $result["description"]);
    }

    // ─────────────────────────────────────────────────────────────
    // Contract
    // ─────────────────────────────────────────────────────────────

    /**
     * The service implements TemplateTransformerInterface.
     */
    #[Test]
    public function service_implements_contract(): void
    {
        $this->assertInstanceOf(
            TemplateTransformerInterface::class,
            $this->service,
        );
    }

    // ─────────────────────────────────────────────────────────────
    // Template resolution
    // ─────────────────────────────────────────────────────────────

    /**
     * When the override dir is set (relative) and contains the file,
     * it is preferred over the app-level templates dir.
     */
    #[Test]
    public function transform_resolves_template_from_override_directory(): void
    {
        file_put_contents(
            $this->overrideAbsolute . "/my_template.json",
            json_encode([
                "name" => "my_template",
                "source" => "override",
                "fields" => [],
                "elements" => [],
            ]),
        );

        file_put_contents(
            $this->templatesDir . "/my_template.json",
            json_encode([
                "name" => "my_template",
                "source" => "app",
                "fields" => [],
                "elements" => [],
            ]),
        );

        config()->set("pnc.templates.override_dir", $this->overrideRelative);

        $this->parser->shouldNotReceive("parse");

        $this->renderer
            ->shouldReceive("render")
            ->once()
            ->withArgs(function ($doc, array $template, array $data): bool {
                return $template["source"] === "override";
            })
            ->andReturn(
                $this->renderResult([
                    "raw_json_fields" => [],
                    "html_elements" => [],
                ]),
            );

        $this->service->transform("my_template", []);
    }

    /**
     * When the override dir is set but does NOT contain the file,
     * resolution falls through to the app-level templates dir.
     */
    #[Test]
    public function transform_falls_through_to_app_templates_when_override_missing(): void
    {
        config()->set("pnc.templates.override_dir", $this->overrideRelative);

        file_put_contents(
            $this->templatesDir . "/my_template.json",
            json_encode([
                "name" => "my_template",
                "source" => "app",
                "fields" => [],
                "elements" => [],
            ]),
        );

        $this->parser->shouldNotReceive("parse");

        $this->renderer
            ->shouldReceive("render")
            ->once()
            ->withArgs(function ($doc, array $template, array $data): bool {
                return $template["source"] === "app";
            })
            ->andReturn(
                $this->renderResult([
                    "raw_json_fields" => [],
                    "html_elements" => [],
                ]),
            );

        $this->service->transform("my_template", []);
    }

    /**
     * When neither the override nor the named file exists, resolution
     * falls back to default.json in the app-level dir.
     */
    #[Test]
    public function transform_falls_back_to_default_json(): void
    {
        // No override, no named file. default.json exists from setUp().

        $this->parser->shouldNotReceive("parse");

        $this->renderer
            ->shouldReceive("render")
            ->once()
            ->withArgs(function ($doc, array $template, array $data): bool {
                return $template["name"] === "default";
            })
            ->andReturn(
                $this->renderResult([
                    "raw_json_fields" => [],
                    "html_elements" => [],
                ]),
            );

        $this->service->transform("nonexistent_template", []);
    }

    /**
     * When no template is found anywhere (no override, no named file,
     * no default.json), an InvalidArgumentException is thrown.
     */
    #[Test]
    public function transform_throws_when_no_template_found(): void
    {
        unlink($this->templatesDir . "/default.json");

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("Could not resolve template");

        $this->service->transform("nonexistent", []);
    }

    /**
     * When the template file contains invalid JSON, an InvalidArgumentException
     * is thrown with the JSON error message included.
     */
    #[Test]
    public function transform_throws_on_invalid_template_json(): void
    {
        file_put_contents(
            $this->templatesDir . "/broken.json",
            "{invalid json here",
        );

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("is not valid JSON");

        $this->service->transform("broken", []);
    }

    // ─────────────────────────────────────────────────────────────
    // Return shape
    // ─────────────────────────────────────────────────────────────

    /**
     * The transform() return value contains exactly four keys:
     * raw_json_fields, markdown, html, description.
     */
    #[Test]
    public function transform_returns_expected_keys(): void
    {
        $this->parser->shouldNotReceive("parse");

        $this->renderer
            ->shouldReceive("render")
            ->once()
            ->andReturn($this->renderResult());

        $result = $this->service->transform("default", []);

        $this->assertArrayHasKey("raw_json_fields", $result);
        $this->assertArrayHasKey("markdown", $result);
        $this->assertArrayHasKey("html", $result);
        $this->assertArrayHasKey("description", $result);
        $this->assertCount(4, $result);
    }

    /**
     * When the renderer returns zero HTML elements, the html field is an empty string.
     */
    #[Test]
    public function transform_html_is_empty_string_when_no_elements(): void
    {
        $this->parser->shouldNotReceive("parse");

        $this->renderer->shouldReceive("render")->once()->andReturn(
            $this->renderResult([
                "html_elements" => [],
            ]),
        );

        $result = $this->service->transform("default", []);

        $this->assertSame("", $result["html"]);
    }

    /**
     * Multiple HTML elements are assembled into a single html string
     * joined by newlines.
     */
    #[Test]
    public function transform_assembles_html_elements_into_single_string(): void
    {
        $this->parser->shouldNotReceive("parse");

        $this->renderer->shouldReceive("render")->once()->andReturn(
            $this->renderResult([
                "html_elements" => [
                    "header" => "<h1>H</h1>",
                    "body" => "<p>B</p>",
                    "footer" => "<footer>F</footer>",
                ],
            ]),
        );

        $result = $this->service->transform("default", []);

        $this->assertSame(
            "<h1>H</h1>\n<p>B</p>\n<footer>F</footer>",
            $result["html"],
        );
    }
}
