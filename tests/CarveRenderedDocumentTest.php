<?php

declare(strict_types=1);

namespace MarkupCarve\CakeCarve\Test;

use Cake\Core\Configure;
use Closure;
use InvalidArgumentException;
use MarkupCarve\CakeCarve\Carve\CarveRenderer;
use MarkupCarve\CakeCarve\Carve\SourcePositions;
use MarkupCarve\CakeCarve\Validation\CarveValidation;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\CarveRenderError;
use MarkupCarve\Carve\Export\ExportTarget;
use MarkupCarve\Carve\Extension\ExtensionDefinition;
use MarkupCarve\Carve\Extension\Name;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class CarveRenderedDocumentTest extends TestCase
{
    private static string $text = '';

    private string $root;

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = sys_get_temp_dir() . '/cake-carve-document-' . bin2hex(random_bytes(5));
        mkdir($this->root);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->root . '/*') ?: [] as $file) {
            unlink($file);
        }
        rmdir($this->root);
        Configure::delete('Carve');
        parent::tearDown();
    }

    private function file(string $name, string $source): string
    {
        file_put_contents($this->root . '/' . $name, $source);

        return $this->root . '/' . $name;
    }

    /**
     * @param string $source
     * @param array<string, mixed> $options
     *
     * @return array<mixed>
     */
    private static function labels(string $source, array $options = []): array
    {
        return array_column((new CarveRenderer())->render($source, $options)->toc(), 'text');
    }

    public function testRoundtripKeepsSnippetReferences(): void
    {
        $renderer = new CarveRenderer();
        $source = "{\$v}: X\n\n= Head {{ \$v }}\n\nA {{ \$v }}\n";
        $html = $renderer->toHtml($source, ['roundtrip' => true]);
        self::assertStringContainsString('data-carve-snippet="1:inline:$v"', $html);
        self::assertStringNotContainsString('data-carve-host-toc', $html);
        self::assertSame($source, $renderer->import($html, 'html')->value);
    }

    public function testExportsApplyTheProfile(): void
    {
        $renderer = new CarveRenderer();
        $source = "= Hello\n\n![ABC](flower.jpg)";
        self::assertSame("\\# Hello\n\n[img: ABC\\]\n", $renderer->toMarkdown($source, ['preset' => 'comment']));
        self::assertSame("# Hello\n\n[img: ABC]\n", $renderer->toText($source, ['preset' => 'comment']));
        self::assertSame("# Hello\n\n[img: ABC]\n", $renderer->toAnsi($source, ['preset' => 'comment']));
    }

    public function testExportsApplyHeadingIdsShiftAndSocial(): void
    {
        $renderer = new CarveRenderer();
        $source = "= Hello World\n\n</#hello-world>";
        self::assertSame("# Hello World\n\n[Hello World](#hello-world)\n", $renderer->toMarkdown($source, ['headingIds' => 'lower']));
        self::assertSame("Hello World\n\nHello World\n", $renderer->toText($source, ['headingIds' => 'lower']));
        self::assertSame("## Title\n", $renderer->toMarkdown('= Title', ['extensions' => ['heading_levels']]));
        $social = ['social' => ['mentionUrl' => '/u/{name}']];
        self::assertSame("Hi [@ada](/u/ada)\n", $renderer->toMarkdown('Hi @ada', $social));
        self::assertSame("Hi @ada\n", $renderer->toText('Hi @ada', $social));
    }

    public function testExportsRunRegisteredExporters(): void
    {
        $definition = Name::Mermaid->create()->definitions()[0];
        foreach ([ExportTarget::Plain, ExportTarget::Markdown, ExportTarget::Ansi] as $target) {
            $definition = $definition->withExporter($target, static fn (): string => 'Diagram');
        }
        $renderer = new CarveRenderer(['extensions' => [$definition]]);
        $source = "```mermaid\nA-->B\n```\n";
        self::assertSame("Diagram\n", $renderer->toText($source));
        self::assertSame("Diagram\n", $renderer->toMarkdown($source));
        self::assertSame("Diagram\n", $renderer->toAnsi($source));
    }

    public function testDocumentTransformKeepsTheRestOfItsDefinition(): void
    {
        $extension = new ExtensionDefinition(
            'test.trusted',
            '1',
            documentTransform: static fn ($view) => $view,
            exporters: ['plain' => static fn (): string => 'x'],
            apostrophe: '´',
            trustedRaw: true,
        );
        $ordered = Closure::bind(static fn (array $extensions): array => CarveRenderer::orderedExtensions($extensions), null, CarveRenderer::class);
        [[$seen]] = $ordered([$extension]);
        self::assertInstanceOf(ExtensionDefinition::class, $seen);
        self::assertNull($seen->documentTransform);
        self::assertSame(['plain'], array_keys($seen->exporters));
        self::assertSame('´', $seen->apostrophe);
        self::assertTrue($seen->trustedRaw);
    }

    public function testIncludesResolveOncePerRender(): void
    {
        $calls = 0;
        $resolver = static function (array $request) use (&$calls): array {
            $calls++;

            return ['id' => "v$calls.crv", 'text' => "Version $calls"];
        };
        $renderer = new CarveRenderer(['includeResolver' => $resolver]);
        $dependencies = [['path' => 'part.crv', 'resolved' => true, 'id' => 'v1.crv']];
        foreach ([fn () => $renderer->renderFile($this->file('main.crv', "{{ part.crv }}\n")), fn () => $renderer->render('{{ part.crv }}')] as $render) {
            $calls = 0;
            $result = $render();
            self::assertSame(1, $calls);
            self::assertSame('<p>Version 1</p>', $result->html());
            self::assertSame($dependencies, $result->dependencies());
        }
    }

    public function testConfiguredPresetApplies(): void
    {
        self::assertSame('<p># Hello</p>', (new CarveRenderer(['preset' => 'comment']))->toHtml('= Hello'));
        Configure::write('Carve.preset', 'comment');
        $renderer = new CarveRenderer();
        self::assertSame('<p># Hello</p>', $renderer->toHtml('= Hello'));
        self::assertStringContainsString('<h1>Hello</h1>', $renderer->toHtml('= Hello', ['preset' => 'default']));
        self::assertSame('trusted', $renderer->resolveOptions(['preset' => 'trusted'])['preset']);
    }

    /**
     * @return array{text: string, id: string}
     */
    public static function resolvePart(): array
    {
        return ['text' => self::$text, 'id' => 'part.crv'];
    }

    public function testCustomResolverIsNotCachedByFilesUnderTheRoot(): void
    {
        $this->file('part.crv', 'On disk');
        $path = $this->file('main.crv', "{{ part.crv }}\n");
        $renderer = new CarveRenderer([
            'includeRoot' => $this->root,
            'includeResolver' => self::class . '::resolvePart',
            'cache' => ['config' => 'default', 'version' => '1'],
        ]);
        self::$text = 'One';
        self::assertSame('<p>One</p>', $renderer->renderFile($path)->html());
        self::$text = 'Two';
        self::assertSame('<p>Two</p>', $renderer->renderFile($path)->html());
    }

    #[DataProvider('visibleLengths')]
    public function testTextLengthCountsVisibleText(string $source, int $length): void
    {
        self::assertSame($length, (new CarveRenderer(['symbols' => ['ok' => 'OK']]))->textLength($source));
    }

    /**
     * @return array<string, array{string, int}>
     */
    public static function visibleLengths(): array
    {
        return [
            'autolink' => ['<https://cakephp.org>', 19],
            'symbol' => [':heart:', 7],
            'configured symbol' => [':ok:', 2],
            'typography' => ['...', 1],
            'mention' => ['@ada', 4],
            'tag' => ['#tag', 4],
            'math' => ['$`x+y`', 3],
            'cross-reference' => ["= One\n\n</#One>", 7],
            'raw' => ['a`<b>`{=html}', 1],
        ];
    }

    public function testValidationMeasuresAVisibleUrl(): void
    {
        self::assertSame('Carve content is too long.', CarveValidation::valid('<https://cakephp.org>', ['maxLength' => 1]));
        self::assertTrue(CarveValidation::valid('<https://cakephp.org>', ['minLength' => 1]));
    }

    public function testValidationSeesProfileViolationsBehindOtherLosses(): void
    {
        foreach ([99, 100, 150] as $count) {
            $source = str_repeat("[go](file:///docs/report.pdf)\n\n", $count) . "= Title\n";
            self::assertSame(
                'Carve content contains markup disallowed by its profile.',
                CarveValidation::valid($source, ['preset' => 'comment']),
            );
        }
        $result = (new CarveRenderer())->render(str_repeat("[go](javascript:x)\n\n", 150));
        self::assertCount(100, $result->warnings());
        self::assertSame(50, $result->suppressedWarnings());
    }

    public function testSuppressedIncludeWarningsAreCounted(): void
    {
        $path = $this->file('main.crv', str_repeat("{{ missing.crv }}\n\n", 150));
        $result = (new CarveRenderer(['includeRoot' => $this->root]))->renderFile($path);
        $rules = array_column($result->warnings(), 'rule');
        self::assertCount(100, array_keys($rules, 'include-not-found', true));
        self::assertCount(100, array_keys($rules, 'include-unresolved', true));
        self::assertSame(100, $result->suppressedWarnings());
    }

    public function testStrictLossesThrow(): void
    {
        $this->expectException(CarveRenderError::class);
        (new CarveRenderer())->toHtml('Hi [go](javascript:x)', ['strictLosses' => true]);
    }

    public function testCommentLengthBoundAppliesToFiles(): void
    {
        $this->expectExceptionMessage('comment');
        (new CarveRenderer())->renderFile($this->file('long.crv', str_repeat('a ', 200000)), ['preset' => 'comment']);
    }

    public function testTocListsRenderedHeadings(): void
    {
        self::assertSame([], self::labels('# Hello', ['preset' => 'comment']));
        self::assertSame([], self::labels('# Hello', ['profile' => 'minimal']));
        self::assertSame(['In', 'Q'], self::labels("::: note\n= In\n:::\n\n> = Q\n"));
    }

    /**
     * @param string $source
     * @param string $label
     * @param array<string, mixed> $options
     */
    #[DataProvider('headingLabels')]
    public function testTocLabelsAreTheVisibleText(string $source, string $label, array $options = []): void
    {
        $labels = self::labels($source, $options);
        self::assertSame($label, end($labels));
    }

    /**
     * @return array<string, array{0: string, 1: string, 2?: array<string, mixed>}>
     */
    public static function headingLabels(): array
    {
        return [
            'autolink' => ['= <https://cakephp.org>', 'https://cakephp.org'],
            'typography' => ['= A... -- B', 'A… – B'],
            'plain typography' => ['= A -- B', 'A -- B', ['smartTypography' => false]],
            'inline footnote' => ['= Intro^[Footnote text]', 'Intro'],
            'footnote reference' => ["[^a]: Note\n\n= Intro[^a]", 'Intro'],
            'cross-reference' => ["= One\n\n== See </#One>", 'See One'],
            'symbol' => ['= A :ok: @ada #tag', 'A OK @ada #tag', ['symbols' => ['ok' => 'OK']]],
            'math and image' => ['= A $`x^2` ![alt "q"](x.png)', 'A x^2 alt "q"'],
            'markup characters' => ['= a < b & `<i>`', 'a < b & <i>'],
            'attribute with a bracket' => ["{title=\"a>b\"}\n= Hi", 'Hi'],
            'raw comment' => ['= A `<!-- <b> hidden -->`{=html} B', 'A  B', ['rawHtml' => true]],
            'soft break' => ["= A long\n  title", 'A long title'],
            'permalink' => ['= Hi', 'Hi', ['extensions' => [['type' => 'heading_permalinks', 'symbol' => '#', 'show_on_hover' => true]]]],
        ];
    }

    public function testIncludedFindingsPointIntoTheIncludedText(): void
    {
        $child = "one\n\ntwo\n\nthree\n\n{#a}\nx\n\n{#a}\ny\n";
        $renderer = new CarveRenderer(['includeResolver' => static fn (array $request): array => ['id' => 'memory-child.crv', 'text' => $child]]);
        $path = $this->file('main.crv', "= H\n\n{{ child.crv }}\n");
        $finding = $renderer->lintFile($path)[0];
        self::assertSame(['duplicate-id', 10, 2, 'memory-child.crv'], [$finding['rule'], $finding['line'], $finding['column'], $finding['file']]);
        foreach ([$renderer->renderFile($path), $renderer->render("= H\n\n{{ child.crv }}\n")] as $result) {
            $warning = $result->warnings()[0];
            self::assertSame(['duplicate-id', 3, 1], [$warning['rule'], $warning['line'], $warning['column']]);
        }
    }

    public function testSelfIncludeIsRefusedAtOnce(): void
    {
        $path = $this->file('main.crv', "= Top\n\n{{ main.crv }}\n");
        $renderer = new CarveRenderer(['includeRoot' => $this->root]);
        $result = $renderer->renderFile($path);
        self::assertSame(1, substr_count($result->html(), '<h1>'));
        self::assertCount(1, $result->dependencies());
        self::assertSame("# Top\n\n{{ main.crv }}\n", $renderer->renderFileAs($path, 'markdown'));
        $findings = $renderer->lintFile($path);
        self::assertSame([['include-cycle', $path]], array_map(static fn (array $f): array => [$f['rule'], $f['file']], $findings));
    }

    public function testPositionsMatchTheEngine(): void
    {
        $source = "\u{FEFF}é🌍 **x** b\r\n\nzwei\nü ü ü";
        $positions = new SourcePositions($source);
        $offsets = [];
        $length = strlen($source);
        for ($offset = 3; $offset <= $length; $offset++) {
            if ($offset === $length || (ord($source[$offset]) & 0xC0) !== 0x80) {
                $offsets[] = $offset;
            }
        }
        foreach ([...$offsets, ...array_reverse($offsets)] as $offset) {
            $expected = Carve::positionOf($source, $offset);
            self::assertSame([$expected->line, $expected->column], $positions->at($offset), 'offset ' . $offset);
        }
        self::assertSame([1, 1], (new SourcePositions(''))->at(0));
    }

    public function testUnknownSettingsAreRejected(): void
    {
        foreach ([['softBrek' => 'space'], ['safeMode' => true]] as $config) {
            try {
                new CarveRenderer($config);
                self::fail('Accepted ' . key($config));
            } catch (InvalidArgumentException $exception) {
                self::assertStringContainsString((string)key($config), $exception->getMessage());
            }
        }
        Configure::write('Carve.safeMode', true);
        $this->expectException(InvalidArgumentException::class);
        new CarveRenderer();
    }

    public function testShippedConfigurationIsAccepted(): void
    {
        $config = require dirname(__DIR__) . '/config/app.example.php';
        self::assertIsArray($config);
        Configure::write($config);
        self::assertSame('<p>Hello</p>', (new CarveRenderer())->toHtml('Hello'));
    }

    /**
     * @param array<string, string> $request
     */
    public static function resolvePerson(array $request): string
    {
        return '/' . self::$text . '/' . $request['name'];
    }

    public function testResolverAnswersAreNotCached(): void
    {
        foreach (
            [
                ['{{ part.crv }}', ['includeResolver' => self::class . '::resolvePart']],
                ['{{ part.crv }}', ['includeResolver' => [self::class, 'resolvePart']]],
                ['@Ada', ['social' => ['resolveMention' => self::class . '::resolvePerson']]],
                ['#Ada', ['social' => ['resolveTag' => [self::class, 'resolvePerson']]]],
            ] as [$source, $options]
        ) {
            foreach ([[], ['version' => '1']] as $cache) {
                $renderer = new CarveRenderer($options + ['cache' => ['config' => 'default'] + $cache]);
                foreach (['Monday', 'Tuesday'] as $day) {
                    self::$text = $day;
                    self::assertStringContainsString($day, $renderer->toHtml($source));
                }
            }
        }
    }

    public function testMarkdownRoundtripKeepsAdmonitions(): void
    {
        $source = "::: note\nBring water.\n:::\n";
        $renderer = new CarveRenderer(['roundtrip' => true]);
        $markdown = $renderer->toMarkdown($source);

        self::assertSame("<!-- carve: ::: note -->\nBring water.\n\n<!-- carve: ::: -->\n", $markdown);
        self::assertSame($source, $renderer->import($markdown, 'gfm')->value);
        self::assertSame((new CarveRenderer())->toText($source), $renderer->toText($source));
        self::assertSame((new CarveRenderer())->toAnsi($source), $renderer->toAnsi($source));
    }

    public function testRelativeIncludeRootIsRefused(): void
    {
        $this->file('part.crv', 'On disk');
        $path = $this->file('main.crv', "{{ part.crv }}\n");
        $directory = (string)getcwd();
        chdir(dirname($this->root));
        try {
            $this->expectException(InvalidArgumentException::class);
            $this->expectExceptionMessage('includeRoot must be an absolute directory');
            (new CarveRenderer(['includeRoot' => basename($this->root)]))->renderFile($path);
        } finally {
            chdir($directory);
        }
    }

    public function testIdPrefix(): void
    {
        $result = (new CarveRenderer(['idPrefix' => 'a-']))->render("= Trip[^n]\n\n[^n]: Note.\n");

        self::assertStringContainsString('<section id="a-Trip">', $result->html());
        self::assertStringContainsString('href="#a-fn1"', $result->html());
        self::assertSame('a-Trip', $result->toc()[0]['id']);
    }
}
