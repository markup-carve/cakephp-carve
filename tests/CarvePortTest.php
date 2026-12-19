<?php

declare(strict_types=1);

namespace MarkupCarve\CakeCarve\Test;

use Cake\Core\Configure;
use Cake\View\View;
use InvalidArgumentException;
use MarkupCarve\CakeCarve\Carve\CarveRenderer;
use MarkupCarve\CakeCarve\Validation\CarveValidation;
use MarkupCarve\CakeCarve\View\Helper\CarveHelper;
use MarkupCarve\Carve\Ast\BlockContent;
use MarkupCarve\Carve\Ast\Enum\BlockExtensionForm;
use MarkupCarve\Carve\Ast\Enum\InlineExtensionForm;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\BlockExtension;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\InlineExtension;
use MarkupCarve\Carve\Export\CarveExportError;
use MarkupCarve\Carve\Extension\Claim;
use MarkupCarve\Carve\Extension\ExtensionDefinition;
use MarkupCarve\Carve\Extension\ExtensionProvider;
use MarkupCarve\Carve\Extension\Matcher;
use MarkupCarve\Carve\Extension\Navigation;
use MarkupCarve\Carve\Extension\Output\Element;
use MarkupCarve\Carve\Extension\Output\Text;
use MarkupCarve\Carve\Extension\RenderHost;
use MarkupCarve\Carve\Include\IncludeRequest;
use MarkupCarve\Carve\Include\IncludeResponse;
use MarkupCarve\Carve\Json\TypedSources;
use MarkupCarve\Carve\Option\Platform;
use MarkupCarve\Carve\Option\RuleState;
use MarkupCarve\Carve\Option\SocialRequest;
use MarkupCarve\Carve\Option\SocialResolver;
use MarkupCarve\Carve\Options;
use MarkupCarve\Carve\Output\OutputWriter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use TestApp\Carve\AlwaysFindingRenderer;
use TestApp\Carve\ForwardingLintRenderer;

class CarvePortTest extends TestCase
{
    public function testRenderAndSecureDefaults(): void
    {
        $renderer = new CarveRenderer();
        self::assertSame('<p><strong>bold</strong></p>', $renderer->toHtml('*bold*'));
        self::assertSame('<p>&lt;script&gt;x&lt;/script&gt;</p>', $renderer->toHtml('`<script>x</script>`{=html}'));
        self::assertSame('<p><a href="">go</a></p>', $renderer->toHtml('[go](javascript:alert(1))'));
    }

    public function testExtensionLabelKeysAreAccepted(): void
    {
        $renderer = new CarveRenderer(['labels' => ['footnoteBacklink' => 'Back', 'acme.thing' => 'Thing']]);
        self::assertSame('<p>Hello</p>', $renderer->toHtml('Hello'));
    }

    public function testCallableSocialResolvers(): void
    {
        $resolver = new class {
            /** @param array{kind: string, name: string} $request */
            public function mention(array $request): string
            {
                return '/users/' . $request['name'];
            }

            /** @param array{kind: string, name: string} $request */
            public function tag(array $request): string
            {
                return '/tags/' . $request['name'];
            }
        };
        $renderer = new CarveRenderer([

            'social' => [
                'resolveMention' => [$resolver, 'mention'],
                'resolveTag' => [$resolver, 'tag'],
            ],
        ]);
        $html = $renderer->toHtml('@alice #news');
        self::assertStringContainsString('/users/alice', $html);
        self::assertStringContainsString('/tags/news', $html);
    }

    public function testTypedSocialResolverInstance(): void
    {
        $resolver = new class implements SocialResolver {
            public function resolve(SocialRequest $request): string
            {
                return '/people/' . $request->name;
            }
        };
        self::assertStringContainsString('/people/alice', (new CarveRenderer([
            'social' => ['resolveMention' => $resolver],
        ]))->toHtml('@alice'));
    }

    public function testTypedSocialResolverClosure(): void
    {
        $renderer = new CarveRenderer([

            'social' => [
                'resolveMention' => static fn (SocialRequest $request): string => '/people/' . $request->name,
            ],
        ]);
        self::assertStringContainsString('/people/alice', $renderer->toHtml('@alice'));
    }

    public function testUnionTypedLegacySocialCallable(): void
    {
        $resolver = static function (array|SocialRequest $request): string {
            if (!is_array($request)) {
                throw new InvalidArgumentException('Expected legacy social request.');
            }

            return '/people/' . $request['name'];
        };
        self::assertStringContainsString('/people/alice', (new CarveRenderer([
            'social' => ['resolveMention' => $resolver],
        ]))->toHtml('@alice'));
    }

    public function testTypedIncludeCallable(): void
    {
        $renderer = new CarveRenderer([

            'includeResolver' => static function (IncludeRequest $request): IncludeResponse {
                return new IncludeResponse(text: 'Included.', id: $request->path);
            },
        ]);
        self::assertSame('<p>Included.</p>', $renderer->toHtml('{{ child.crv }}'));
    }

    public function testNullableTypedIncludeCallable(): void
    {
        $renderer = new CarveRenderer([

            'includeResolver' => static function (?IncludeRequest $request): IncludeResponse {
                return new IncludeResponse(text: 'Included.', id: $request?->path);
            },
        ]);
        self::assertSame('<p>Included.</p>', $renderer->toHtml('{{ child.crv }}'));
    }

    public function testLegacyIncludeCallableWithoutParameters(): void
    {
        $renderer = new CarveRenderer(['includeResolver' => static fn (): array => ['text' => 'Included.', 'id' => 'child.crv']]);
        self::assertSame('<p>Included.</p>', $renderer->toHtml('{{ child.crv }}'));
    }

    public function testUnionTypedLegacyIncludeCallable(): void
    {
        $renderer = new CarveRenderer([

            'includeResolver' => static function (array|IncludeRequest $request): array {
                if (!is_array($request)) {
                    throw new InvalidArgumentException('Expected legacy include request.');
                }

                return ['text' => 'Included.', 'id' => $request['path']];
            },
        ]);
        self::assertSame('<p>Included.</p>', $renderer->toHtml('{{ child.crv }}'));
    }

    public function testFrontmatterAndHeadingsAreCore(): void
    {
        $result = (new CarveRenderer(['extensions' => ['frontmatter', 'table_of_contents']]))
            ->render("---json\n{\"title\":\"Hi\"}\n---\n\n# One\n");
        self::assertSame('Hi', $result->meta('title'));
        self::assertSame([['level' => 1, 'id' => 'One', 'text' => 'One']], $result->toc());
        self::assertStringContainsString('<section id="One">', $result->html());
    }

    public function testExtensionProviderUsesCarveDefinition(): void
    {
        $provider = new class implements ExtensionProvider {
            public function definitions(): array
            {
                return [
                    new ExtensionDefinition(
                        'cake.example',
                        '1',
                        [],
                        matcher: new Matcher(BlockExtensionForm::Fence, 'example'),
                        transform: static fn (Claim $claim): BlockExtension => new BlockExtension([], 'cake.example', $claim->typedNode() instanceof BlockContent ? [$claim->typedNode()] : [], '1'),
                        renderer: static fn (Node $node, RenderHost $host): Element => new Element('aside', [], [new Text('Example')]),
                    ),
                ];
            }
        };
        $renderer = new CarveRenderer(['extensions' => [$provider]]);
        self::assertSame('<aside>Example</aside>', $renderer->toHtml("```example\nbody\n```\n"));
    }

    public function testVersionedCacheSkipsStatefulExtension(): void
    {
        $extension = new ExtensionDefinition('cake.cache-test', '1');
        $renderer = new CarveRenderer([
            'extensions' => [$extension],
            'cache' => ['version' => 'v1'],
        ]);
        self::assertSame('<p>Hello</p>', $renderer->toHtml('Hello'));
    }

    public function testFileIncludesAndIdentity(): void
    {
        $root = sys_get_temp_dir() . '/cake-carve-' . bin2hex(random_bytes(5));
        mkdir($root);
        file_put_contents($root . '/main.crv', "{{ part.crv }}\n");
        file_put_contents($root . '/part.crv', "Included *text*.\n");
        try {
            $renderer = new CarveRenderer(['includeRoot' => $root, 'cache' => ['config' => 'default']]);
            $result = $renderer->renderFile($root . '/main.crv');
            self::assertSame('<p>Included <strong>text</strong>.</p>', $result->html());
            self::assertSame([['path' => 'part.crv', 'resolved' => true, 'id' => 'part.crv']], $result->dependencies());
            file_put_contents($root . '/part.crv', "Changed.\n");
            self::assertSame('<p>Changed.</p>', $renderer->renderFile($root . '/main.crv')->html());
        } finally {
            unlink($root . '/main.crv');
            unlink($root . '/part.crv');
            rmdir($root);
        }
    }

    public function testMissingIncludeCreatedAfterCachedRender(): void
    {
        $root = sys_get_temp_dir() . '/cake-carve-missing-' . bin2hex(random_bytes(5));
        mkdir($root);
        file_put_contents($root . '/main.crv', "{{ one.crv }}\n\n{{ two.crv }}\n");
        file_put_contents($root . '/one.crv', "One.\n");
        try {
            $renderer = new CarveRenderer(['includeRoot' => $root, 'cache' => ['config' => 'default']]);
            $first = $renderer->renderFile($root . '/main.crv')->html();
            self::assertStringContainsString('One.', $first);
            self::assertStringNotContainsString('Two.', $first);
            file_put_contents($root . '/two.crv', "Two.\n");
            self::assertStringContainsString('Two.', $renderer->renderFile($root . '/main.crv')->html());
        } finally {
            unlink($root . '/main.crv');
            unlink($root . '/one.crv');
            if (is_file($root . '/two.crv')) {
                unlink($root . '/two.crv');
            }
            rmdir($root);
        }
    }

    public function testFormatAndLint(): void
    {
        $renderer = new CarveRenderer();
        self::assertSame("a\nb\n", $renderer->format("a  \nb\n"));
        $findings = $renderer->lint("{#a}\nx\n\n{#a}\ny\n");
        self::assertSame('duplicate-id', $findings[0]['rule']);
        self::assertSame(4, $findings[0]['line']);
    }

    /**
     * @return array<string, array{mixed, bool}>
     */
    public static function styleRuleSettingProvider(): array
    {
        return [
            'default stays off' => [null, false],
            'string on' => ['on', true],
            'boolean on' => [true, true],
            'enum on' => [RuleState::On, true],
            'string off' => ['off', false],
            'boolean off' => [false, false],
        ];
    }

    #[DataProvider('styleRuleSettingProvider')]
    public function testRulesSettingTurnsStyleRuleOn(mixed $state, bool $fires): void
    {
        $config = $state === null ? [] : ['rules' => ['heading-marker-mixed' => $state]];
        $rules = array_column((new CarveRenderer($config))->lint("# A\n\n== B\n"), 'rule');
        self::assertSame($fires, in_array('heading-marker-mixed', $rules, true));
    }

    public function testRulesSettingMergesConfigAndCallPerRule(): void
    {
        $root = sys_get_temp_dir() . '/cake-carve-rules-' . bin2hex(random_bytes(5));
        mkdir($root);
        file_put_contents($root . '/main.crv', "# A\n\n== B\n");
        try {
            $renderer = new CarveRenderer(['rules' => ['heading-marker-mixed' => 'on']]);
            $rules = array_column($renderer->lintFile($root . '/main.crv', ['rules' => ['plus-attach' => 'off']]), 'rule');
            self::assertSame(['heading-marker-mixed'], $rules);
            $rules = array_column($renderer->lintFile($root . '/main.crv', ['includeRoot' => $root, 'rules' => ['heading-marker-mixed' => 'off']]), 'rule');
            self::assertSame([], $rules);
        } finally {
            unlink($root . '/main.crv');
            rmdir($root);
        }
    }

    /**
     * @return array<string, array{mixed}>
     */
    public static function invalidRulesProvider(): array
    {
        return [
            'not a map' => ['heading-marker-mixed'],
            'unknown rule' => [['no-such-rule' => 'on']],
            'bad state' => [['heading-marker-mixed' => 'yes']],
            'explicit null' => [null],
        ];
    }

    #[DataProvider('invalidRulesProvider')]
    public function testInvalidRulesSettingIsRejected(mixed $rules): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new CarveRenderer(['rules' => $rules]))->lint('x');
    }

    public function testLintFileUsesIncludes(): void
    {
        $root = sys_get_temp_dir() . '/cake-carve-lint-' . bin2hex(random_bytes(5));
        mkdir($root);
        file_put_contents($root . '/main.crv', "{#a}\nx\n\n{#a}\ny\n");
        try {
            $findings = (new CarveRenderer(['includeRoot' => $root]))->lintFile($root . '/main.crv');
            self::assertSame('duplicate-id', $findings[0]['rule']);
            self::assertSame($root . '/main.crv', $findings[0]['file']);
        } finally {
            unlink($root . '/main.crv');
            rmdir($root);
        }
    }

    public function testIncludedFileLintReportsDuplicateIds(): void
    {
        $root = sys_get_temp_dir() . '/cake-carve-included-lint-' . bin2hex(random_bytes(5));
        mkdir($root);
        file_put_contents($root . '/main.crv', "{#same}\nfirst\n\n{{ child.crv }}\n");
        file_put_contents($root . '/child.crv', "{#same}\nsecond\n");
        try {
            $findings = (new CarveRenderer(['includeRoot' => $root]))->lintFile($root . '/main.crv');
            self::assertContains('duplicate-id', array_column($findings, 'rule'));
        } finally {
            unlink($root . '/main.crv');
            unlink($root . '/child.crv');
            rmdir($root);
        }
    }

    public function testHtmlImport(): void
    {
        $result = (new CarveRenderer())->import('<p>Hi <em>there</em></p>', 'html');
        self::assertSame("Hi /there/\n", $result->value);
        self::assertSame([], $result->losses());
        self::assertNotEmpty((new CarveRenderer())->import('<script>x</script>', 'html')->losses());
    }

    public function testMarkdownImportReadsGitHubFlavoredMarkdown(): void
    {
        $renderer = new CarveRenderer();
        $markdown = "| a | b |\n|---|--:|\n| 1 | 2 |\n\n- [x] done\n";
        foreach (['markdown', 'gfm'] as $from) {
            $result = $renderer->import($markdown, $from);
            self::assertSame("|= a |={>} b |\n| 1 | 2 |\n\n- [x] done\n", $result->value);
            self::assertSame($from, $result->sourceFormat);
        }
        self::assertSame("/hi/\n", $renderer->import('_hi_', 'djot')->value);
    }

    public function testRemovedImportFormatsAreRejected(): void
    {
        $renderer = new CarveRenderer();
        foreach (['bbcode', 'rtf'] as $from) {
            try {
                $renderer->import('text', $from);
                self::fail('Removed importer unexpectedly accepted ' . $from);
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Unknown Carve import format: ' . $from, $exception->getMessage());
            }
        }
    }

    public function testWriterRegistryCanSupplyText(): void
    {
        $writer = new class implements OutputWriter {
            public function target(): string
            {
                return 'text';
            }

            public function write(Document $tree, ?Options $options = null): string
            {
                return CarveRenderer::plainText(TypedSources::internal($tree));
            }
        };
        $renderer = new CarveRenderer(['writers' => [$writer]]);
        self::assertSame('Hello', $renderer->toText('Hello'));
    }

    public function testUnavailableWriterGivesClearError(): void
    {
        self::assertSame("Hello\n", (new CarveRenderer())->toMarkdown('Hello'));
    }

    public function testFileTargetUsesRegisteredWriter(): void
    {
        $writer = new class implements OutputWriter {
            public function target(): string
            {
                return 'text';
            }

            public function write(Document $tree, ?Options $options = null): string
            {
                return CarveRenderer::plainText(TypedSources::internal($tree));
            }
        };
        $path = tempnam(sys_get_temp_dir(), 'cake-carve-target-');
        self::assertIsString($path);
        file_put_contents($path, 'Hello');
        try {
            self::assertSame('Hello', (new CarveRenderer(['writers' => [$writer]]))->renderFileAs($path, 'text'));
        } finally {
            unlink($path);
        }
    }

    public function testHelperMarkdownReportsWriterGap(): void
    {
        $helper = new CarveHelper(new View(), ['debug' => false]);
        self::assertSame('<p>Hello</p>', $helper->convert('Hello'));
        self::assertSame('Hello', $helper->markdown('Hello'));
    }

    public function testValidationUsesCarveTextNodes(): void
    {
        self::assertTrue(CarveValidation::valid('*Hi*', ['maxLength' => 2]));
        self::assertSame('Carve content is too long.', CarveValidation::valid('*Hello*', ['maxLength' => 2]));
    }

    public function testValidationLintRulesTurnStyleRulesOn(): void
    {
        $source = "# A\n\n== B\n";
        self::assertTrue(CarveValidation::valid($source, ['lint' => true]));
        $message = CarveValidation::valid($source, ['lint' => true, 'lintRules' => ['heading-marker-mixed']]);
        self::assertIsString($message);
        self::assertStringContainsString('1:1 heading-marker-mixed', $message);
        self::assertTrue(CarveValidation::valid($source, ['lint' => true, 'lintRules' => ['heading-marker-mixed'], 'ignoreLintRules' => ['heading-marker-mixed']]));
        self::assertTrue(CarveValidation::valid($source, ['lint' => true, 'lintRules' => ['not-a-carve-rule']]));

        Configure::write('Carve.rules', 'not-a-map');
        try {
            $this->assertInvalidValidation($source, ['lint' => true, 'ignoreLintRules' => ['plus-attach']]);
            $this->assertInvalidValidation($source, ['lint' => true, 'preset' => 'trusted']);
        } finally {
            Configure::delete('Carve.rules');
        }
        Configure::write('Carve.presets.default.rules', ['heading-marker-mixed' => 'on']);
        Configure::write('Carve.presets.strictest', ['rules' => ['plus-attach' => 'on']]);
        try {
            self::assertIsString(CarveValidation::valid($source, ['lint' => true]));
            self::assertTrue(CarveValidation::valid($source, ['lint' => true, 'preset' => 'strictest']));
        } finally {
            Configure::delete('Carve.presets.default.rules');
            Configure::delete('Carve.presets.strictest');
        }
        Configure::write('Carve.presets.default.rules', ['heading-marker-mixed' => 'off']);
        Configure::write('Carve.presets.editor', ['rules' => ['heading-marker-mixed' => 'on'], 'platforms' => ['github']]);
        try {
            self::assertIsString(CarveValidation::valid($source, ['lint' => true, 'lintRules' => ['heading-marker-mixed']]));
            self::assertIsString(CarveValidation::valid($source, ['preset' => 'editor', 'lint' => true]));
            self::assertIsString(CarveValidation::valid("See #123.\n", ['preset' => 'editor', 'lint' => true]));
            self::assertTrue(CarveValidation::valid($source, ['preset' => 'editor', 'lint' => true, 'ignoreLintRules' => ['heading-marker-mixed']]));
        } finally {
            Configure::delete('Carve.presets.default.rules');
            Configure::delete('Carve.presets.editor');
        }
    }

    /**
     * @param string $source
     * @param array<string, mixed> $options
     */
    private function assertInvalidValidation(string $source, array $options): void
    {
        try {
            CarveValidation::valid($source, $options);
            self::fail('Expected an invalid rules setting to be rejected.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Invalid Carve rules.', $exception->getMessage());
        }
    }

    public function testValidationKeepsAnOverriddenLint(): void
    {
        Configure::write('Carve.rendererClass', AlwaysFindingRenderer::class);
        try {
            self::assertIsString(CarveValidation::valid('Hello', ['lint' => true]));
            Configure::write('Carve.rendererClass', ForwardingLintRenderer::class);
            self::assertIsString(CarveValidation::valid("# A\n\n== B\n", ['lint' => true, 'lintRules' => ['heading-marker-mixed']]));
        } finally {
            Configure::delete('Carve.rendererClass');
        }
    }

    public function testFileLintKeepsExtensionsWithoutIncludes(): void
    {
        $root = sys_get_temp_dir() . '/cake-carve-ext-lint-' . bin2hex(random_bytes(5));
        mkdir($root);
        file_put_contents($root . '/main.crv', ":cite[@user]\n");
        try {
            $renderer = new CarveRenderer(['extensions' => ['citations'], 'platforms' => ['github']]);
            $plain = array_column($renderer->lintFile($root . '/main.crv'), 'rule');
            self::assertSame($plain, array_column($renderer->lintFile($root . '/main.crv', ['includeRoot' => $root]), 'rule'));
        } finally {
            unlink($root . '/main.crv');
            rmdir($root);
        }
    }

    public function testLintUsesHeadingIds(): void
    {
        $source = "# Hello\n\n[go](#hello)\n";
        $renderer = new CarveRenderer(['headingIds' => 'lower']);
        self::assertNotContains('broken-fragment-link', array_column($renderer->lint($source), 'rule'));
    }

    public function testMalformedRulesSurviveConstructorMerge(): void
    {
        Configure::write('Carve.rules', 'not-a-map');
        try {
            $this->expectException(InvalidArgumentException::class);
            (new CarveRenderer(['rules' => ['plus-attach' => 'on']]))->lint('x');
        } finally {
            Configure::delete('Carve.rules');
        }
    }

    public function testIncludedFindingPointsAtItsIncludeSite(): void
    {
        $resolver = static fn (array $request): array => ['text' => "intro\n\n# A\n\n== B\n", 'id' => 'child.crv'];
        $renderer = new CarveRenderer(['includeResolver' => $resolver, 'rules' => ['heading-marker-mixed' => 'on']]);
        $findings = $renderer->lint("Top.\n\n{{ child.crv }}\n");
        self::assertSame([['heading-marker-mixed', 3, 1]], array_map(static fn (array $f): array => [$f['rule'], $f['line'], $f['column']], $findings));
    }

    public function testFindingColumnsSkipTheByteOrderMark(): void
    {
        $findings = (new CarveRenderer(['rules' => ['heading-marker-mixed' => 'on']]))->lint("\u{FEFF}# A\n\n== B\n");
        self::assertSame([1, 1], [$findings[0]['line'], $findings[0]['column']]);
    }

    public function testDisabledPresetStaysDisabled(): void
    {
        Configure::write('Carve.presets.comment.platforms', ['github']);
        try {
            $this->expectException(InvalidArgumentException::class);
            (new CarveRenderer(['presets' => ['comment' => null]]))->render('x', ['preset' => 'comment']);
        } finally {
            Configure::delete('Carve.presets.comment.platforms');
        }
    }

    public function testPresetPlatformsCanBeCleared(): void
    {
        Configure::write('Carve.presets.default.platforms', ['github']);
        try {
            self::assertContains('platform-issue-reference', array_column((new CarveRenderer())->lint("See #123.\n"), 'rule'));
            $renderer = new CarveRenderer(['presets' => ['default' => ['platforms' => []]]]);
            self::assertNotContains('platform-issue-reference', array_column($renderer->lint("See #123.\n"), 'rule'));
        } finally {
            Configure::delete('Carve.presets.default.platforms');
        }
    }

    public function testPlatformsSettingRunsPlatformRules(): void
    {
        $source = "See #123.\n";
        self::assertNotContains('platform-issue-reference', array_column((new CarveRenderer())->lint($source), 'rule'));
        self::assertContains('platform-issue-reference', array_column((new CarveRenderer(['platforms' => ['github']]))->lint($source), 'rule'));
        self::assertContains('platform-issue-reference', array_column((new CarveRenderer(['platforms' => [Platform::Github]]))->lint($source), 'rule'));
        $off = new CarveRenderer(['platforms' => ['github'], 'rules' => ['platform-issue-reference' => 'off']]);
        self::assertNotContains('platform-issue-reference', array_column($off->lint($source), 'rule'));
        Configure::write('Carve.platforms', ['github']);
        try {
            self::assertNotContains('platform-issue-reference', array_column((new CarveRenderer(['platforms' => []]))->lint($source), 'rule'));
        } finally {
            Configure::delete('Carve.platforms');
        }
        $this->expectException(InvalidArgumentException::class);
        (new CarveRenderer(['platforms' => ['gitlab']]))->lint($source);
    }

    public function testValidationCountsResolvedIncludeText(): void
    {
        $resolver = static fn (array $request): array => ['text' => "Included content.\n", 'id' => 'child.crv'];
        Configure::write('Carve.includeResolver', $resolver);
        try {
            self::assertSame('Carve content is too long.', CarveValidation::valid('{{ child.crv }}', ['maxLength' => 5]));
            self::assertTrue(CarveValidation::valid('{{ child.crv }}', ['minLength' => 5]));
        } finally {
            Configure::delete('Carve.includeResolver');
        }
    }

    public function testMarkdownWriterIsAvailable(): void
    {
        self::assertSame("**Bold**\n", (new CarveRenderer())->toMarkdown('*Bold*'));
    }

    public function testMarkdownWriterHonorsStrictLosses(): void
    {
        $this->expectException(CarveExportError::class);
        (new CarveRenderer())->toMarkdown("{#label}\ntext", ['strictLosses' => true]);
    }

    public function testTextWriterIsAvailable(): void
    {
        self::assertSame("Bold\n", (new CarveRenderer())->toText('*Bold*'));
    }

    public function testAnsiWriterIsAvailable(): void
    {
        self::assertStringContainsString('Bold', (new CarveRenderer())->toAnsi('*Bold*'));
    }

    public function testHeadingPermalinksExtension(): void
    {
        self::assertStringContainsString('class="permalink"', (new CarveRenderer(['extensions' => ['heading_permalinks']]))->toHtml("# Title\n"));
    }

    public function testInlineExtensionRendererRunsThroughTheHost(): void
    {
        $definition = new ExtensionDefinition(
            'host.embed',
            '1',
            matcher: new Matcher(InlineExtensionForm::Inline, 'embed'),
            transform: static function (Claim $claim): InlineExtension {
                $node = $claim->typedNode();
                $fallback = $node instanceof InlineExtension ? $node->children : [];

                return new InlineExtension([], 'host.embed', '1', fallback: $fallback);
            },
            renderer: static fn (Node $node, RenderHost $host): Element => new Element('b', [], [new Text('handled')]),
        );
        $renderer = new CarveRenderer(['extensions' => [$definition]]);
        self::assertStringContainsString('<b>handled</b>', $renderer->toHtml('Watch :embed[abc].'));
    }

    public function testStaticExtensionRendererRunsThroughTheHost(): void
    {
        $definition = new ExtensionDefinition(
            'host.static',
            '1',
            matcher: new Matcher(InlineExtensionForm::Inline, 'static'),
            transform: static function (Claim $claim): InlineExtension {
                $node = $claim->typedNode();
                $fallback = $node instanceof InlineExtension ? $node->children : [];

                return new InlineExtension([], 'host.static', '1', fallback: $fallback);
            },
            buildTimeRenderer: static fn (Node $node, RenderHost $host): Element => new Element('b', [], [new Text('static')]),
        );
        $renderer = new CarveRenderer(['extensions' => [$definition], 'mode' => 'static']);
        self::assertStringContainsString('<b>static</b>', $renderer->toHtml(':static[abc]'));
    }

    public function testDocumentTransformRunsThroughTheHost(): void
    {
        $renderer = new CarveRenderer(['extensions' => [Navigation::headingNumbers()]]);
        self::assertStringContainsString('section-number', $renderer->toHtml('# Heading'));
    }
}
