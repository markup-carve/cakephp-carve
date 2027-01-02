<?php

declare(strict_types=1);

namespace MarkupCarve\CakeCarve\Test;

use BackedEnum;
use Composer\InstalledVersions;
use InvalidArgumentException;
use MarkupCarve\CakeCarve\Carve\CarveRenderer;
use MarkupCarve\CakeCarve\Carve\ExtensionFactory;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Extension\Bundle;
use MarkupCarve\Carve\Extension\CitationMode;
use MarkupCarve\Carve\Extension\ExtensionDefinition;
use MarkupCarve\Carve\Extension\Name;
use MarkupCarve\Carve\Extension\Navigation;
use MarkupCarve\Carve\Extension\Output\Attribute;
use MarkupCarve\Carve\Extension\Output\Element;
use MarkupCarve\Carve\Extension\Output\Text;
use MarkupCarve\Carve\Extension\TabsMode;
use MarkupCarve\Carve\Option\HeadingIds;
use MarkupCarve\Carve\Option\RenderMode;
use MarkupCarve\Carve\Option\RenderProfile;
use MarkupCarve\Carve\Option\SoftBreak;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use stdClass;

final class ExtensionConfigTest extends TestCase
{
    /**
     * @return array<string, array{array<string, mixed>|string}>
     */
    public static function extensionNames(): array
    {
        $special = ['default_attributes' => ['type' => 'default_attributes', 'defaults' => ['paragraph' => ['class' => 'note']]], 'fenced_render' => ['type' => 'fenced_render', 'language' => 'custom']];
        $cases = [];
        foreach (ExtensionFactory::types() as $name) {
            $cases[$name] = [$special[$name] ?? $name];
        }

        return $cases;
    }

    /**
     * @param array<string, mixed>|string $entry
     */
    #[DataProvider('extensionNames')]
    public function testEveryRegisteredNameCanRender(array|string $entry): void
    {
        $factory = new ExtensionFactory();
        $type = is_string($entry) ? $entry : $entry['type'];
        if (!in_array($type, ['heading_levels', 'heading_level_shift'], true)) {
            self::assertNotSame([], $factory->create($entry));
        }
        self::assertNotSame('', (new CarveRenderer(['extensions' => [$entry]]))->toHtml('hello'));
    }

    public function testHeadingLevelsDefaultsToOneLevel(): void
    {
        self::assertStringContainsString('<h2>Title</h2>', (new CarveRenderer(['extensions' => ['heading_levels']]))->toHtml("# Title\n"));
    }

    public function testTableOfContentsUsesStandardRenderer(): void
    {
        $result = (new CarveRenderer(['extensions' => ['table_of_contents']]))->render("= A\n\n== B\n");

        self::assertStringContainsString('<nav', $result->html());
        self::assertStringContainsString('<a href="#B">B</a>', $result->html());
        self::assertNotContains('extension-fallback-rendered', array_column($result->warnings(), 'rule'));
    }

    public function testTocPlacementUsesStandardRenderer(): void
    {
        $result = (new CarveRenderer(['extensions' => ['toc_placement']]))->render("Intro.\n\n::: toc\n:::\n\n= A\n\n== B\n");

        self::assertStringContainsString('<nav', $result->html());
        self::assertStringContainsString('<a href="#B">B</a>', $result->html());
        self::assertNotContains('extension-fallback-rendered', array_column($result->warnings(), 'rule'));
    }

    public function testHostTocRendererTakesPrecedence(): void
    {
        $renderer = new CarveRenderer([
            'extensions' => ['table_of_contents'],
            'renderers' => ['carve.toc' => static fn (): Element => new Element('nav', [new Attribute('class', 'custom')], [new Text('Host TOC')])],
        ]);

        self::assertStringContainsString('<nav class="custom">Host TOC</nav>', $renderer->toHtml("= A\n\n== B\n"));
    }

    public function testLegacySocialResolverReceivesArrayContext(): void
    {
        $renderer = new CarveRenderer([
            'social' => [
                'context' => ['base' => '/team'],
                'resolveMention' => static fn (array $request): string => $request['context']['base'] . '/' . $request['name'],
            ],
        ]);

        self::assertStringContainsString('href="/team/alex"', $renderer->toHtml('Hello @alex'));
    }

    public function testTocDefinitionUsesStandardRenderer(): void
    {
        $result = (new CarveRenderer(['extensions' => [Navigation::tableOfContents()]]))->render("= A\n\n== B\n");

        self::assertStringContainsString('<a href="#B">B</a>', $result->html());
        self::assertNotContains('extension-fallback-rendered', array_column($result->warnings(), 'rule'));
    }

    public function testHeadingShiftUsesEngineDiagnosticsAndRoundtrip(): void
    {
        $shifted = (new CarveRenderer(['extensions' => [['type' => 'heading_levels', 'offset' => 5]]]))->render("== B\n");
        self::assertContains('heading-shift-above-6', array_column($shifted->warnings(), 'rule'));
        self::assertStringNotContainsString('data-carve-host-toc-', $shifted->html());
        self::assertSame(7, $shifted->toc()[0]['level']);

        $roundtrip = (new CarveRenderer(['roundtrip' => true, 'extensions' => ['heading_levels']]))->toHtml("== B\n");
        self::assertStringContainsString('data-carve-source-level="2"', $roundtrip);
    }

    public function testHeadingShiftRejectsNegativeOffset(): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new CarveRenderer(['extensions' => [['type' => 'heading_levels', 'offset' => -1]]]))->render("= A\n");
    }

    public function testHeadingIdsDoNotLeakIntoFormatOptions(): void
    {
        self::assertSame("= Title\n", (new CarveRenderer(['headingIds' => 'lower']))->format("# Title\n"));
    }

    public function testExternalLinksNofollowOption(): void
    {
        $entry = ['type' => 'external_links', 'nofollow' => true];
        self::assertStringContainsString('nofollow', (new CarveRenderer(['extensions' => [$entry]]))->toHtml('[x](https://example.com)'));
    }

    public function testNameCaseWorksLikeItsString(): void
    {
        $factory = new ExtensionFactory();
        $names = static fn (array $created): array => array_map(static fn (object $entry): string => $entry::class, $created);
        self::assertSame($names($factory->create('spoiler')), $names($factory->create(Name::Spoiler)));
        $entry = ['type' => Name::ExternalLinks, 'internal_hosts' => ['example.com']];
        $html = (new CarveRenderer(['extensions' => [$entry]]))->toHtml('[a](https://example.com) [b](https://other.org)');
        self::assertSame(1, substr_count($html, 'target="_blank"'));
        self::assertNotSame('', (new CarveRenderer(['extensions' => [Name::Spoiler]]))->toHtml('hello'));
    }

    public function testTabsAcceptsMode(): void
    {
        self::assertNotSame([], (new ExtensionFactory())->create(['type' => 'tabs', 'mode' => 'aria']));
        self::assertNotSame([], (new ExtensionFactory())->create(['type' => 'tabs', 'mode' => TabsMode::Aria]));
        self::assertNotSame([], (new ExtensionFactory())->create(['type' => 'citations', 'mode' => CitationMode::AuthorDate]));
        $this->expectException(InvalidArgumentException::class);
        (new ExtensionFactory())->create(['type' => 'tabs', 'mode' => 'bogus']);
    }

    public function testRendererEnumOptionsMatchStringValues(): void
    {
        $enums = [
            'headingIds' => HeadingIds::Lower,
            'mode' => RenderMode::Static,
            'profile' => RenderProfile::Comment,
            'softBreak' => SoftBreak::Br,
        ];
        $strings = array_map(static fn (BackedEnum $case): string => $case->value, $enums);
        self::assertSame(
            (new CarveRenderer($strings))->toHtml("= Title\n\nfirst\nsecond\n"),
            (new CarveRenderer($enums))->toHtml("= Title\n\nfirst\nsecond\n"),
        );
    }

    public function testRendererEnumOptionRejectsWrongTypeWithKey(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('profile');
        (new CarveRenderer(['profile' => 3]))->toHtml('hello');
    }

    public function testEnumOptionsPreserveRenderCacheKey(): void
    {
        $options = ['cache' => ['config' => 'default'], 'profile' => RenderProfile::Comment];
        $renderer = new CarveRenderer($options);
        $key = new ReflectionMethod($renderer, 'cacheKey');
        $enumKey = $key->invoke($renderer, 'string', 'hello', $renderer->resolveOptions());
        $stringRenderer = new CarveRenderer(['cache' => ['config' => 'default'], 'profile' => 'comment']);
        self::assertIsString($enumKey);
        self::assertSame($enumKey, $key->invoke($stringRenderer, 'string', 'hello', $stringRenderer->resolveOptions()));
    }

    public function testRenderCacheKeyReadsEngineAndPluginVersion(): void
    {
        $versions = (new ReflectionMethod(CarveRenderer::class, 'installedVersions'))->invoke(null);
        $packages = ['markup-carve/carve-php', 'markup-carve/cakephp-carve'];
        self::assertSame(array_map(static fn (string $package): array => [
            InstalledVersions::getVersion($package),
            InstalledVersions::getReference($package),
        ], $packages), $versions);
    }

    public function testExtensionOptionRejectsWrongTypeWithKey(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('mode');
        (new ExtensionFactory())->create(['type' => 'tabs', 'mode' => new stdClass()]);
    }

    public function testPlantumlFencesUseCarveNames(): void
    {
        $bundles = (new ExtensionFactory())->create('plantuml');
        self::assertInstanceOf(Bundle::class, $bundles[0]);
        $names = array_map(
            static fn (ExtensionDefinition $definition): string => $definition->name,
            $bundles[0]->definitions(),
        );
        self::assertSame(['carve.plantuml.plantuml', 'carve.plantuml.puml'], $names);
    }

    public function testUnknownOptionIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new ExtensionFactory())->create(['type' => 'heading_permalinks', 'misspelled' => true]);
    }

    public function testBundleDocumentTransformsRun(): void
    {
        $entry = ['type' => 'default_attributes', 'defaults' => ['paragraph' => ['class' => 'note']]];
        $factory = new ExtensionFactory();
        self::assertStringContainsString('class="note"', (new CarveRenderer(['extensions' => [$entry]]))->toHtml('hello'));
    }

    public function testDocumentTransformsFollowConfigurationOrder(): void
    {
        $defaults = ['type' => 'default_attributes', 'defaults' => ['link' => ['class' => 'marked']]];
        $before = (new CarveRenderer(['extensions' => [$defaults, 'heading_permalinks']]))->toHtml("# Hello\n");
        $after = (new CarveRenderer(['extensions' => ['heading_permalinks', $defaults]]))->toHtml("# Hello\n");
        self::assertStringNotContainsString('permalink marked', $before);
        self::assertStringContainsString('permalink marked', $after);
    }

    public function testTocCaptureRunsTransformsOnceAndIncludesHeadingNumbers(): void
    {
        $calls = 0;
        $extension = new ExtensionDefinition('test.once', '1', documentTransform: static function (Document $view) use (&$calls): Document {
            ++$calls;

            return $view;
        });
        $result = (new CarveRenderer(['rawHtml' => true, 'sections' => false, 'extensions' => [$extension, 'heading_numbers']]))->render("# Hello\n");
        self::assertSame(1, $calls);
        self::assertSame('1 Hello', $result->toc()[0]['text']);
        self::assertStringNotContainsString('data-carve-host-toc', $result->html());
        $raw = (new CarveRenderer(['rawHtml' => true]))->render("`<div data-carve-host-toc=\"42\">x</div>`{=html}\n");
        self::assertStringContainsString('data-carve-host-toc="42"', $raw->html());
        foreach ([true, false] as $sections) {
            $wrapped = new CarveRenderer(['rawHtml' => true, 'headingIds' => 'off', 'sections' => $sections]);
            self::assertNull($wrapped->render("`<section id=\"outer\">`{=html}\n\n# Hi\n")->toc()[0]['id']);
        }
    }

    public function testEngineRenderOptionsAndImporters(): void
    {
        $renderer = new CarveRenderer(['softBreak' => 'space', 'headingIds' => 'lower', 'social' => ['mentionUrl' => '/people/{name}']]);
        self::assertStringContainsString('a b', $renderer->toHtml("a\nb"));
        self::assertStringContainsString('id="title"', $renderer->toHtml("# Title\n"));
        self::assertStringContainsString('/people/alex', $renderer->toHtml('Hi @alex'));
        self::assertSame("= Title\n", $renderer->import('# Title', 'markdown')->value);
        self::assertSame("= Title\n", $renderer->import('# Title', 'djot')->value);
    }

    public function testTocUsesRenderedHeadingIdsAndLevels(): void
    {
        $renderer = new CarveRenderer(['headingIds' => 'lower', 'extensions' => ['heading_level_shift', 'heading_permalinks']]);
        self::assertSame(
            [['level' => 2, 'id' => 'my-title', 'text' => 'My Title']],
            $renderer->render("# My Title\n")->toc(),
        );
        $custom = new CarveRenderer(['extensions' => [['type' => 'heading_permalinks', 'css_class' => 'anchor-link']]]);
        self::assertSame('Hello', $custom->render("# Hello\n")->toc()[0]['text']);
        $trusted = new CarveRenderer(['rawHtml' => true, 'extensions' => ['heading_level_shift']]);
        $toc = $trusted->render("`<h2 id=\"manual\">Manual</h2>`{=html}\n\n# Real\n")->toc();
        self::assertSame('Real', $toc[0]['text']);
        self::assertSame('Real', $toc[0]['id']);
        $duplicateText = new CarveRenderer(['rawHtml' => true, 'headingIds' => 'lower', 'extensions' => ['heading_level_shift']]);
        $duplicateToc = $duplicateText->render("`<h2 id=\"manual\">My Title</h2>`{=html}\n\n# My Title\n")->toc();
        self::assertSame('my-title', $duplicateToc[0]['id']);
        $noIds = new CarveRenderer(['rawHtml' => true, 'headingIds' => 'off', 'extensions' => ['heading_level_shift']]);
        $noIdsToc = $noIds->render("`<h3 id=\"raw\">Real preview</h3>`{=html}\n\n# Real\n")->toc();
        self::assertSame(2, $noIdsToc[0]['level']);
        self::assertNull($noIdsToc[0]['id']);
        $noSections = new CarveRenderer(['rawHtml' => true, 'sections' => false, 'headingIds' => 'off', 'extensions' => ['heading_level_shift']]);
        $noSectionsToc = $noSections->render("`<h3 id=\"raw\">Real preview</h3>`{=html}\n\n# Real\n")->toc();
        self::assertSame(2, $noSectionsToc[0]['level']);
        self::assertNull($noSectionsToc[0]['id']);
        $dataId = new CarveRenderer(['extensions' => [['type' => 'default_attributes', 'defaults' => ['heading' => ['data-id' => 'wrong']]]]]);
        self::assertSame('Real', $dataId->render("# Real\n")->toc()[0]['id']);
    }

    public function testBuildTimeTocRendererIsUsedInStaticMode(): void
    {
        $toc = Name::TableOfContents->create([])->definitions()[0]
            ->withBuildTimeRenderer(static fn (): Element => new Element('nav', [], [new Text('Static')]));
        foreach ([RenderMode::Static, 'static'] as $mode) {
            self::assertStringContainsString('<nav>Static</nav>', (new CarveRenderer(['mode' => $mode, 'extensions' => [$toc]]))->toHtml('= A'));
        }
        self::assertStringContainsString('<nav class="toc"', (new CarveRenderer(['extensions' => [$toc]]))->toHtml('= A'));
    }
}
