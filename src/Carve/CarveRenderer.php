<?php

declare(strict_types=1);

namespace MarkupCarve\CakeCarve\Carve;

use Cake\Cache\Cache;
use Cake\Core\Configure;
use Composer\InstalledVersions;
use InvalidArgumentException;
use MarkupCarve\Carve\Ast\Attributed;
use MarkupCarve\Carve\Ast\Node as TypedNode;
use MarkupCarve\Carve\Ast\Node\BlockQuote;
use MarkupCarve\Carve\Ast\Node\Code;
use MarkupCarve\Carve\Ast\Node\CodeBlock;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\Frontmatter;
use MarkupCarve\Carve\Ast\Node\HardBreak;
use MarkupCarve\Carve\Ast\Node\Heading;
use MarkupCarve\Carve\Ast\Node\Image;
use MarkupCarve\Carve\Ast\Node\InlineExtension;
use MarkupCarve\Carve\Ast\Node\ListNode;
use MarkupCarve\Carve\Ast\Node\SmartPunctuation;
use MarkupCarve\Carve\Ast\Node\SoftBreak;
use MarkupCarve\Carve\Ast\Node\Symbol;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Ast\NodeWalker;
use MarkupCarve\Carve\Ast\Value\JsonValue;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Extension\Bundle;
use MarkupCarve\Carve\Extension\DocumentTransform;
use MarkupCarve\Carve\Extension\ExtensionDefinition;
use MarkupCarve\Carve\Extension\ExtensionProvider;
use MarkupCarve\Carve\Extension\Name;
use MarkupCarve\Carve\Include\FileResolver;
use MarkupCarve\Carve\Include\IncludeDependency;
use MarkupCarve\Carve\Include\IncludeResolver;
use MarkupCarve\Carve\Option\ImportFormat;
use MarkupCarve\Carve\Option\PhpImport;
use MarkupCarve\Carve\Options;
use MarkupCarve\Carve\Output\OutputWriter;
use RuntimeException;

class CarveRenderer implements CarveRendererInterface
{
    /**
     * @var array<string, mixed>
     */
    private array $config;

    /**
     * @param array<string, mixed> $config
     */
    public function __construct(array $config = [])
    {
        $defaults = [
            'rawHtml' => false,
            'urlPolicy' => ['deny' => ['javascript', 'vbscript', 'data', 'file']],
            'profile' => 'full',
            'mode' => 'interactive',
            'sections' => true,
            'smartTypography' => true,
            'softBreak' => 'newline',
            'social' => [],
            'headingIds' => 'keep-case',
            'sourceLines' => false,
            'strictLosses' => false,
            'roundtrip' => false,
            'symbols' => [],
            'labels' => [],
            'extensions' => [],
            'renderers' => [],
            'writers' => [],
            'includes' => null,
            'includeRoot' => null,
            'includeResolver' => null,
            'cache' => false,
            'presets' => [
                'default' => [],
                'comment' => ['profile' => 'comment'],
                'trusted' => ['rawHtml' => true],
            ],
        ];
        $global = Configure::read('Carve');
        $global = is_array($global) ? $global : [];
        $this->config = array_replace_recursive($defaults, $global, $config);
        foreach ([$global, $config] as $override) {
            foreach (['extensions', 'renderers', 'writers', 'urlPolicy', 'includes'] as $key) {
                if (array_key_exists($key, $override)) {
                    $this->config[$key] = $override[$key];
                }
            }
        }
    }

    public function toHtml(string $source, array $options = []): string
    {
        return $this->render($source, $options)->html();
    }

    public function render(string $source, array $options = []): RenderedCarve
    {
        $effective = $this->options($options);
        $key = $this->cacheKey('string', $source, $effective);
        if ($key !== null) {
            $cached = Cache::read($key, $this->cacheConfig($effective));
            if ($cached instanceof RenderedCarve) {
                return $cached;
            }
        }
        $result = $this->renderSource($source, $effective);
        if ($key !== null) {
            Cache::write($key, $result, $this->cacheConfig($effective));
        }

        return $result;
    }

    public function renderFile(string $path, array $options = []): RenderedCarve
    {
        [$source, $real] = self::readFile($path);
        $effective = $this->options($options);
        $parseOptions = ['headingIds' => $effective['headingIds']] + $this->engineOptions($effective, 'parse', $real);
        $tree = Carve::parse($source, (new HostOptions($parseOptions))->parse());
        $dependencies = $this->dependencies($tree, $parseOptions);
        $states = [];
        if (isset($effective['includeRoot']) && is_string($effective['includeRoot'])) {
            $root = realpath($effective['includeRoot']);
            foreach (Carve::includeDependencies($tree) as $dependency) {
                if ($root !== false && $dependency->file !== null) {
                    $file = $root . '/' . ltrim($dependency->file, '/');
                    $states[$file] = is_file($file) ? hash_file('sha256', $file) : null;
                }
            }
        }
        $resolver = $effective['includeResolver'] ?? $effective['includes'];
        if ($resolver instanceof IncludeCacheKeyProvider) {
            $legacyDependencies = array_map(static fn (array $item): array => [
                'path' => is_string($item['path'] ?? null) ? $item['path'] : '',
                'resolved' => ($item['resolved'] ?? false) === true,
            ], $dependencies);
            $states['resolver'] = $resolver->includeCacheKey($legacyDependencies);
        }
        $unresolved = false;
        foreach ($dependencies as $dependency) {
            if ($dependency['resolved'] !== true) {
                $unresolved = true;

                break;
            }
        }
        $key = ($unresolved || (isset($parseOptions['includes']) && $states === [])) ? null
            : $this->cacheKey('file', serialize([$source, $real, $states]), $effective);
        if ($key !== null) {
            $cached = Cache::read($key, $this->cacheConfig($effective));
            if ($cached instanceof RenderedCarve) {
                return $cached;
            }
        }
        $result = $this->renderSource($source, $effective, $real, $tree, $dependencies);
        if ($key !== null) {
            Cache::write($key, $result, $this->cacheConfig($effective));
        }

        return $result;
    }

    public function toText(string $source, array $options = []): string
    {
        return $this->writeTarget('text', $source, $this->options($options));
    }

    public function toMarkdown(string $source, array $options = []): string
    {
        return $this->writeTarget('markdown', $source, $this->options($options));
    }

    public function toAnsi(string $source, array $options = []): string
    {
        return $this->writeTarget('ansi', $source, $this->options($options));
    }

    public function textLength(string $source, array $options = []): int
    {
        $effective = $this->options($options);
        $tree = Carve::parse($source, (new HostOptions($this->engineOptions($effective, 'parse')))->parse());

        return mb_strlen(trim(self::plainText($tree)));
    }

    public function renderFileAs(string $path, string $format, array $options = []): string
    {
        if ($format === 'html') {
            return $this->renderFile($path, $options)->html();
        }
        if (!in_array($format, ['text', 'markdown', 'ansi'], true)) {
            throw new InvalidArgumentException('Unknown Carve render format: ' . $format);
        }
        [$source, $real] = self::readFile($path);

        return $this->writeTarget($format, $source, $this->options($options), $real);
    }

    public function format(string $source, bool $alignTables = false): string
    {
        if (!$alignTables && $this->config['extensions'] === []) {
            return Carve::format($source);
        }
        if ($this->config['extensions'] === []) {
            return Carve::format($source, new Options(alignTables: true));
        }
        $options = $this->engineOptions($this->options([]), 'parse');
        unset($options['includes']);

        return Carve::format($source, (new HostOptions($options))->format($alignTables));
    }

    public function lint(string $source): array
    {
        $options = $this->engineOptions($this->options([]), 'parse');

        return array_map(static fn (Diagnostic $d): array => self::finding($d, $source), Carve::lint($source, (new HostOptions($options))->parse()));
    }

    public function lintFile(string $path, array $options = []): array
    {
        [$source, $real] = self::readFile($path);
        $effective = $this->options($options);
        $engine = $this->engineOptions($effective, 'parse', $real);
        $findings = isset($engine['includes'])
            ? array_merge(Carve::lint($source), Carve::lint($source, (new HostOptions($engine))->parse()))
            : Carve::lint($source, (new HostOptions($engine))->parse());
        $unique = [];
        foreach ($findings as $finding) {
            $key = serialize([$finding->code->value, $finding->file, $finding->range?->startOffset, $finding->range?->endOffset]);
            $unique[$key] = $finding;
        }

        $root = is_string($effective['includeRoot'] ?? null) ? realpath($effective['includeRoot']) : false;

        return array_map(static function (Diagnostic $d) use ($source, $real, $root): array {
            $file = $d->file ?? $real;
            $onDisk = $root !== false && !str_starts_with($file, '/') ? $root . '/' . $file : $file;
            $text = $file === $real ? $source : (is_file($onDisk) ? (string)file_get_contents($onDisk) : '');

            return self::finding($d, $text) + ['file' => $file];
        }, array_values($unique));
    }

    public function import(string $source, string $from): ImportResult
    {
        if ($from === 'html') {
            $effective = $this->options([]);
            if (!is_bool($effective['rawHtml'])) {
                throw new InvalidArgumentException('Invalid Carve rawHtml option.');
            }
            $result = Carve::importDocument($source, new Options(rawHtml: $effective['rawHtml']), new PhpImport(ImportFormat::Html));

            return new ImportResult($result->source, 'html', $result->diagnostics, $result);
        }
        // The 0.1 Markdown importer read GitHub Flavored Markdown; in 0.2 `markdown` is CommonMark only.
        $format = match ($from) {
            'markdown', 'gfm' => 'gfm',
            'djot' => 'djot',
            default => throw new InvalidArgumentException('Unknown Carve import format: ' . $from),
        };
        $result = Carve::importDocument($source, new Options(), new PhpImport(ImportFormat::from($format)));

        return new ImportResult($result->source, $from, $result->diagnostics, $result);
    }

    public function resolveOptions(array $options = []): array
    {
        return $this->options($options);
    }

    /**
     * @param array<string, mixed> $options
     *
     * @throws \InvalidArgumentException
     *
     * @return array<string, mixed>
     */
    private function options(array $options): array
    {
        $name = $options['preset'] ?? 'default';
        $presets = $this->config['presets'];
        if (!is_array($presets) || !is_string($name) || !isset($presets[$name]) || !is_array($presets[$name])) {
            throw new InvalidArgumentException('Unknown Carve preset.');
        }
        unset($options['preset']);

        $effective = array_replace($this->config, $presets[$name], $options);
        $allowed = ['rendererClass', 'className', 'debug'];
        foreach (array_keys($effective) as $key) {
            if (!array_key_exists($key, $this->config) && !in_array($key, $allowed, true)) {
                throw new InvalidArgumentException('Unknown Carve 0.2 option: ' . $key);
            }
        }

        return $effective;
    }

    /**
     * @param array<string, mixed> $effective
     * @param string|null $file
     * @param string $stage
     *
     * @throws \InvalidArgumentException
     *
     * @return array<string, mixed>
     */
    private function engineOptions(array $effective, string $stage, ?string $file = null): array
    {
        $extensions = [];
        $standardRenderers = [];
        $headingShift = 0;
        if (!is_array($effective['extensions'])) {
            throw new InvalidArgumentException('Invalid Carve extensions.');
        }
        $factory = new ExtensionFactory();
        foreach ($effective['extensions'] as $extension) {
            if (!is_string($extension) && !is_array($extension) && !$extension instanceof Name && !$extension instanceof ExtensionDefinition && !$extension instanceof ExtensionProvider) {
                throw new InvalidArgumentException('Invalid Carve extension entry.');
            }
            if ($extension === 'frontmatter' || $extension === 'admonition') {
                continue;
            }
            if ($extension === 'mentions') {
                throw new InvalidArgumentException('Configure the Carve social option for mentions.');
            }
            $type = is_string($extension) ? $extension : (is_array($extension) ? ($extension['type'] ?? null) : null);
            if ($type === 'heading_levels' || $type === 'heading_level_shift') {
                $offset = is_array($extension) ? ($extension['offset'] ?? 1) : 1;
                if (!is_int($offset)) {
                    throw new InvalidArgumentException('Heading level offset must be an integer from 0 to 5.');
                }
                $headingShift += $offset;
            }
            $created = $factory->create($extension);
            foreach ($created as $entry) {
                foreach ($entry instanceof ExtensionProvider ? $entry->definitions() : [$entry] as $definition) {
                    if (($definition->name === 'carve.toc' || $definition->name === 'carve.tocPlacement') && $definition->renderer === null) {
                        $standardRenderers[$definition->name] = 'standard';
                    }
                }
            }
            array_push($extensions, ...$created);
        }
        $out = ['extensions' => $extensions];
        if ($stage === 'render') {
            if ($headingShift > 5) {
                throw new InvalidArgumentException('Combined heading level offset must not exceed 5.');
            }
            $out['headingShift'] = $headingShift;
            if (!is_array($effective['renderers'])) {
                throw new InvalidArgumentException('Invalid Carve renderers.');
            }
            $out['renderers'] = array_replace($standardRenderers, $effective['renderers']);
            foreach (['rawHtml', 'urlPolicy', 'profile', 'mode', 'sections', 'smartTypography', 'softBreak', 'social', 'headingIds', 'sourceLines', 'strictLosses', 'roundtrip', 'symbols', 'labels'] as $key) {
                $out[$key] = $effective[$key];
            }
        }
        $resolver = $effective['includeResolver'] ?? $effective['includes'];
        if ($file !== null && $resolver === null && $effective['includeRoot'] !== null) {
            if (!is_string($effective['includeRoot'])) {
                throw new InvalidArgumentException('Invalid Carve includeRoot.');
            }
            $root = realpath($effective['includeRoot']);
            if ($root === false || !str_starts_with($file, rtrim($root, '/') . '/')) {
                throw new InvalidArgumentException('Carve source must be inside includeRoot.');
            }
            $resolver = FileResolver::forRoot($root);
        }
        if ($resolver !== null) {
            if (!$resolver instanceof IncludeResolver && !is_callable($resolver)) {
                throw new InvalidArgumentException('Invalid Carve includeResolver.');
            }
            $out['includes'] = ['resolver' => $resolver, 'file' => $file];
        }

        return $out;
    }

    /**
     * @param string $source
     * @param array<string, mixed> $effective
     * @param \MarkupCarve\Carve\Ast\Node\Document|null $tree
     * @param string|null $file
     * @param array<array<string, mixed>> $dependencies
     */
    private function renderSource(string $source, array $effective, ?string $file = null, ?Document $tree = null, array $dependencies = []): RenderedCarve
    {
        $options = $this->engineOptions($effective, 'render', $file);
        $ordered = self::orderedExtensions(is_array($options['extensions']) ? $options['extensions'] : []);
        $options['extensions'] = $ordered[0];
        $transforms = $ordered[1];
        $renderedTree = null;
        $transforms[] = new DocumentTransform('cake.metadata', static function (Document $view) use (&$renderedTree): Document {
            $renderedTree = $view;

            return $view;
        });
        $renderOptions = (new HostOptions($options))->render();
        $rendered = Carve::renderWithDocumentTransforms($source, $transforms, $renderOptions);
        $parseOptions = ['headingIds' => $effective['headingIds']] + $this->engineOptions($effective, 'parse', $file);
        $tree ??= Carve::parse($source, (new HostOptions($parseOptions))->parse());
        $frontmatter = null;
        $toc = [];
        foreach ($tree->children as $node) {
            if ($node instanceof Frontmatter) {
                $frontmatter = ['format' => $node->format, 'content' => $node->value];
            }
        }
        $this->headings($renderedTree ?? $tree, $toc, $renderOptions->symbols);
        if ($file !== null && $dependencies === []) {
            $dependencies = $this->dependencies($tree, $this->engineOptions($effective, 'parse', $file));
        }
        $warnings = array_map(static fn (Diagnostic $d): array => self::finding($d, $source), $rendered->diagnostics);

        return new RenderedCarve($source, $rendered->html, $toc, $frontmatter, $warnings, $dependencies);
    }

    /**
     * @param array<mixed> $extensions
     *
     * @return array{array<\MarkupCarve\Carve\Extension\ExtensionDefinition>, array<\MarkupCarve\Carve\Extension\DocumentTransform>}
     */
    private static function orderedExtensions(array $extensions): array
    {
        $definitions = [];
        $transforms = [];
        foreach ($extensions as $extension) {
            $entries = $extension instanceof ExtensionProvider ? $extension->definitions() : [$extension];
            foreach ($entries as $entry) {
                if (!$entry instanceof ExtensionDefinition) {
                    continue;
                }
                if ($entry->documentTransform !== null) {
                    $transforms[] = new DocumentTransform($entry->name, $entry->documentTransform);
                    $entry = new ExtensionDefinition($entry->name, $entry->version, $entry->slots, $entry->matcher, $entry->parent, $entry->transform, $entry->renderer, $entry->buildTimeRenderer, $entry->semanticKeys, $entry->quotes);
                }
                $definitions[] = $entry;
            }
            if ($extension instanceof Bundle) {
                array_push($transforms, ...$extension->transforms());
            }
        }

        return [$definitions, $transforms];
    }

    /**
     * @param string $target
     * @param string $source
     * @param array<string, mixed> $effective
     * @param string|null $file
     *
     * @throws \InvalidArgumentException
     * @throws \RuntimeException
     */
    private function writeTarget(string $target, string $source, array $effective, ?string $file = null): string
    {
        $registry = Carve::writers();
        if (!is_array($effective['writers'])) {
            throw new InvalidArgumentException('Invalid Carve writers.');
        }
        foreach ($effective['writers'] as $writer) {
            if (!$writer instanceof OutputWriter) {
                throw new InvalidArgumentException('Invalid Carve output writer.');
            }
            $registry->register($writer);
        }
        if ($target === 'text' && !$registry->has('text')) {
            $target = 'plain';
        }
        if (!$registry->has($target)) {
            throw new RuntimeException('Carve 0.2 ' . $target . ' writer not available yet.');
        }
        $tree = Carve::parse($source, (new HostOptions($this->engineOptions($effective, 'parse', $file)))->parse());

        $writerOptions = $target === 'text'
            ? (new HostOptions($this->engineOptions($effective, 'render', $file)))->render()
            : (new HostOptions($effective))->writer($target);

        return Carve::writeTo($target, $tree, $writerOptions, $registry);
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node\Document $tree
     * @param array<string, mixed> $options
     *
     * @return array<array<string, mixed>>
     */
    private function dependencies(Document $tree, array $options): array
    {
        return array_map(static fn (IncludeDependency $d): array => [
            'path' => $d->path,
            'resolved' => $d->read,
            'id' => $d->file,
        ], Carve::includeDependencies($tree, (new HostOptions($options))->parse()));
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node\Document $document
     * @param list<array{level: int, id: string|null, text: string}> $toc
     * @param array<string, string> $symbols
     */
    private function headings(Document $document, array &$toc, array $symbols): void
    {
        $walker = new NodeWalker($document);
        foreach ($walker->filter(Heading::class) as $heading) {
            if (!$heading instanceof Heading) {
                continue;
            }
            $toc[] = [
                'level' => $heading->level,
                'id' => $heading->attrs->id ?? $heading->generatedId,
                'text' => trim($this->tocText($heading, $symbols)),
            ];
        }
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param array<string, string> $symbols
     */
    private function tocText(TypedNode $node, array $symbols): string
    {
        $chrome = $node instanceof Attributed ? ($node->nodeData()?->items['carve.headingPermalinks'] ?? null) : null;
        if ($chrome instanceof JsonValue && $chrome->json === '"chrome"') {
            return '';
        }
        $text = $node instanceof Text || $node instanceof Code ? $node->value : '';
        if ($node instanceof Image) {
            $text = $node->alt ?? '';
        } elseif ($node instanceof SmartPunctuation) {
            $text = $node->glyph;
        } elseif ($node instanceof Symbol) {
            $text = $this->symbolText($node, $symbols);
        }
        $walker = new NodeWalker($node);
        $children = $node instanceof InlineExtension ? ($node->children !== [] ? $node->children : ($node->fallback ?? [])) : $walker->children($node);
        foreach ($children as $child) {
            if ($child instanceof TypedNode) {
                $text .= $this->tocText($child, $symbols);
            }
        }

        return $text;
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node\Symbol $node
     * @param array<string, string> $symbols
     */
    private function symbolText(Symbol $node, array $symbols): string
    {
        $value = $symbols[$node->name] ?? null;

        return is_string($value) ? $value : ':' . $node->name . ':';
    }

    public static function plainText(TypedNode $node): string
    {
        if ($node instanceof Text || $node instanceof Code || $node instanceof CodeBlock) {
            return $node->value;
        }
        if ($node instanceof Image) {
            return $node->alt ?? '';
        }
        if ($node instanceof SoftBreak || $node instanceof HardBreak) {
            return "\n";
        }
        $text = '';
        $children = $node instanceof InlineExtension ? ($node->children !== [] ? $node->children : ($node->fallback ?? [])) : (new NodeWalker($node))->children($node);
        foreach ($children as $index => $child) {
            if (!$child instanceof TypedNode) {
                continue;
            }
            if ($index > 0 && ($node instanceof Document || $node instanceof ListNode || $node instanceof BlockQuote)) {
                $text .= "\n";
            }
            $text .= self::plainText($child);
        }

        return $text;
    }

    /**
     * @return array{rule: string, message: string, line: int, column: int}
     */
    private static function finding(Diagnostic $diagnostic, string $source): array
    {
        $offset = max(0, $diagnostic->range === null ? 0 : $diagnostic->range->startOffset);
        $prefix = substr($source, 0, $offset);
        $line = substr_count($prefix, "\n") + 1;
        $previous = strrpos($prefix, "\n");
        $column = mb_strlen(substr($prefix, $previous === false ? 0 : $previous + 1)) + 1;

        return ['rule' => $diagnostic->code->value, 'message' => $diagnostic->message, 'line' => $line, 'column' => $column];
    }

    /**
     * @throws \InvalidArgumentException
     * @throws \RuntimeException
     *
     * @return array{string, string}
     */
    private static function readFile(string $path): array
    {
        $real = realpath($path);
        if ($real === false || !is_file($real) || !is_readable($real)) {
            throw new InvalidArgumentException('Unreadable Carve file: ' . $path);
        }
        $source = file_get_contents($real);
        if ($source === false) {
            throw new RuntimeException('Unable to read Carve file: ' . $path);
        }

        return [$source, $real];
    }

    /**
     * @param string $kind
     * @param string $source
     * @param array<string, mixed> $options
     *
     * @throws \InvalidArgumentException
     */
    private function cacheKey(string $kind, string $source, array $options): ?string
    {
        $cache = $options['cache'];
        if (!is_array($cache)) {
            return null;
        }
        foreach (['extensions', 'writers', 'includes', 'includeResolver'] as $name) {
            if ($options[$name] !== null && $options[$name] !== [] && !isset($cache['version'])) {
                return null;
            }
        }
        $keyOptions = $options;
        unset($keyOptions['cache'], $keyOptions['presets']);
        if (self::containsObject($keyOptions)) {
            return null;
        }
        $prefix = $cache['prefix'] ?? 'carve_';
        if (!is_string($prefix)) {
            throw new InvalidArgumentException('Invalid Carve cache prefix.');
        }

        return $prefix . hash('sha256', serialize([
            Carve::class, InstalledVersions::getReference('markup-carve/carve-php'),
            $kind, $source, $cache['version'] ?? null, $keyOptions,
        ]));
    }

    private static function containsObject(mixed $value): bool
    {
        if (is_object($value)) {
            return true;
        }
        if (is_array($value)) {
            foreach ($value as $item) {
                if (self::containsObject($item)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @param array<string, mixed> $options
     *
     * @throws \InvalidArgumentException
     */
    private function cacheConfig(array $options): string
    {
        $config = is_array($options['cache']) ? ($options['cache']['config'] ?? 'default') : 'default';
        if (!is_string($config)) {
            throw new InvalidArgumentException('Invalid Carve cache config.');
        }

        return $config;
    }
}
