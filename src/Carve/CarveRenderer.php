<?php

declare(strict_types=1);

namespace MarkupCarve\CakeCarve\Carve;

use BackedEnum;
use Cake\Cache\Cache;
use Cake\Core\Configure;
use Closure;
use Composer\InstalledVersions;
use InvalidArgumentException;
use MarkupCarve\Carve\Ast\Attributed;
use MarkupCarve\Carve\Ast\ChildListRewriter;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\Frontmatter;
use MarkupCarve\Carve\Ast\Node\Heading;
use MarkupCarve\Carve\Ast\Node\Link;
use MarkupCarve\Carve\Ast\Node\Span;
use MarkupCarve\Carve\Ast\Value\Attributes;
use MarkupCarve\Carve\Ast\Value\JsonValue;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\CarveInputError;
use MarkupCarve\Carve\CarveRenderError;
use MarkupCarve\Carve\Diagnostics\Channel;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Extension\Bundle;
use MarkupCarve\Carve\Extension\DocumentTransform;
use MarkupCarve\Carve\Extension\ExtensionDefinition;
use MarkupCarve\Carve\Extension\ExtensionProvider;
use MarkupCarve\Carve\Extension\Name;
use MarkupCarve\Carve\Extension\Navigation;
use MarkupCarve\Carve\Extension\NodeRenderer;
use MarkupCarve\Carve\Html\Profile;
use MarkupCarve\Carve\Include\FileResolver;
use MarkupCarve\Carve\Include\IncludeFailure;
use MarkupCarve\Carve\Include\IncludeRequest;
use MarkupCarve\Carve\Include\IncludeResolver;
use MarkupCarve\Carve\Include\IncludeResponse;
use MarkupCarve\Carve\Json\TypedSources;
use MarkupCarve\Carve\Node;
use MarkupCarve\Carve\Option\HeadingIds;
use MarkupCarve\Carve\Option\ImportFormat;
use MarkupCarve\Carve\Option\Includes;
use MarkupCarve\Carve\Option\Labels;
use MarkupCarve\Carve\Option\LintRule;
use MarkupCarve\Carve\Option\OptionDefault;
use MarkupCarve\Carve\Option\PhpImport;
use MarkupCarve\Carve\Option\Platform;
use MarkupCarve\Carve\Option\Renderers;
use MarkupCarve\Carve\Option\RenderMode;
use MarkupCarve\Carve\Option\RenderProfile;
use MarkupCarve\Carve\Option\RuleState;
use MarkupCarve\Carve\Option\Social;
use MarkupCarve\Carve\Option\SocialRequest;
use MarkupCarve\Carve\Option\SocialResolver;
use MarkupCarve\Carve\Option\SoftBreak;
use MarkupCarve\Carve\Option\StandardRenderer;
use MarkupCarve\Carve\Option\UrlPolicy;
use MarkupCarve\Carve\Options as TypedOptions;
use MarkupCarve\Carve\Output\OutputWriter;
use MarkupCarve\Carve\ParseResult;
use ReflectionFunction;
use ReflectionNamedType;
use ReflectionUnionType;
use RuntimeException;

class CarveRenderer implements CarveRendererInterface, LintsWithOptions
{
    /**
     * Settings read outside the render options: the preset name, the renderer class and the helper.
     *
     * @var array<string>
     */
    private const HOST_KEYS = ['preset', 'rendererClass', 'className', 'debug'];

    /**
     * The render losses `warnings()` lists, as the engine caps them (C2-H-205).
     *
     * @var int
     */
    private const MAX_LOSSES = 100;

    /**
     * @var array<string, mixed>
     */
    private array $config;

    /**
     * @param array<string, mixed> $config
     *
     * @throws \InvalidArgumentException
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
            'idPrefix' => '',
            'sourceLines' => false,
            'strictLosses' => false,
            'roundtrip' => false,
            'rules' => [],
            'platforms' => [],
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
        foreach (array_keys($global + $config) as $key) {
            if (!array_key_exists($key, $defaults) && !in_array($key, self::HOST_KEYS, true)) {
                throw new InvalidArgumentException('Unknown Carve 0.2 option: ' . $key);
            }
        }
        $this->config = array_replace_recursive($defaults, $global, $config);
        $replaced = ['extensions', 'renderers', 'writers', 'urlPolicy', 'includes', 'platforms'];
        foreach ([$global, $config] as $override) {
            foreach ($replaced as $key) {
                if (array_key_exists($key, $override)) {
                    $this->config[$key] = $override[$key];
                }
            }
            // A platform list in an overriding preset replaces too, and a malformed rules map survives
            // the recursive merge, so rulesOption() rejects it.
            if (array_key_exists('rules', $override) && !is_array($override['rules'])) {
                $this->config['rules'] = $override['rules'];
            }
            foreach (is_array($override['presets'] ?? null) ? $override['presets'] : [] as $name => $preset) {
                // A preset a later layer disabled stays disabled.
                if (!is_array($preset) || !is_array($this->config['presets']) || !is_array($this->config['presets'][$name] ?? null)) {
                    continue;
                }
                if (array_key_exists('platforms', $preset)) {
                    $this->config['presets'][$name]['platforms'] = $preset['platforms'];
                }
                if (array_key_exists('rules', $preset) && !is_array($preset['rules'])) {
                    $this->config['presets'][$name]['rules'] = $preset['rules'];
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
        $result = $this->renderParsed($source, $this->parseSource($source, $effective), $effective);
        if ($key !== null) {
            Cache::write($key, $result, $this->cacheConfig($effective));
        }

        return $result;
    }

    public function renderFile(string $path, array $options = []): RenderedCarve
    {
        [$source, $real] = self::readFile($path);
        $effective = $this->options($options);
        $parsed = $this->parseSource($source, $effective, $real);
        $dependencies = $this->dependencies($parsed->tree);
        $states = [];
        $resolver = $effective['includeResolver'] ?? $effective['includes'];
        // The files under includeRoot say nothing about what a custom resolver answers.
        if ($resolver === null && isset($effective['includeRoot']) && is_string($effective['includeRoot'])) {
            $root = realpath($effective['includeRoot']);
            foreach (Carve::includeDependencies($parsed->tree) as $dependency) {
                if ($root !== false && $dependency->file !== null) {
                    $file = $root . '/' . ltrim($dependency->file, '/');
                    $states[$file] = is_file($file) ? hash_file('sha256', $file) : null;
                }
            }
        }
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
        $key = ($unresolved || (($resolver !== null || $effective['includeRoot'] !== null) && $states === [])) ? null
            : $this->cacheKey('file', serialize([$source, $real, $states]), $effective);
        if ($key !== null) {
            $cached = Cache::read($key, $this->cacheConfig($effective));
            if ($cached instanceof RenderedCarve) {
                return $cached;
            }
        }
        $result = $this->renderParsed($source, $parsed, $effective);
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
        $tree = Carve::parse($source, self::typedOptions($this->engineOptions($effective, 'parse')));

        $symbols = is_array($effective['symbols']) ? array_filter($effective['symbols'], 'is_string') : [];

        return mb_strlen(trim(self::plainText(TypedSources::internal($tree), $symbols, $effective['smartTypography'] !== false)));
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
        $options = $this->engineOptions($this->options([]), 'parse');
        unset($options['includes']);

        return Carve::format($source, self::typedOptions($options + ['alignTables' => $alignTables]));
    }

    public function lint(string $source): array
    {
        return $this->lintWith($source);
    }

    public function lintWith(string $source, array $options = []): array
    {
        $effective = $this->options($options);
        $options = $this->engineOptions($effective, 'parse') + self::lintSettings($effective);

        $positions = new SourcePositions($source);

        return array_map(static fn (Diagnostic $d): array => self::finding($d, $positions, true), Carve::lint($source, self::typedOptions($options)));
    }

    public function lintFile(string $path, array $options = []): array
    {
        [$source, $real] = self::readFile($path);
        $effective = $this->options($options);
        $engine = $this->engineOptions($effective, 'parse', $real) + self::lintSettings($effective);
        $entry = $real;
        $texts = new IncludeTexts();
        if (isset($engine['includes']) && is_array($engine['includes'])) {
            $entry = $engine['includes']['file'];
            $engine['includes']['texts'] = $texts;
        }
        $findings = Carve::lint($source, self::typedOptions($engine));
        $unique = [];
        foreach ($findings as $finding) {
            $key = serialize([$finding->code->value, $finding->file, $finding->range?->startOffset, $finding->range?->endOffset]);
            $unique[$key] = $finding;
        }

        $positions = [$real => new SourcePositions($source)];

        return array_map(static function (Diagnostic $d) use ($real, $entry, $texts, &$positions): array {
            $file = $d->file === null || $d->file === $entry ? $real : $d->file;
            $positions[$file] ??= new SourcePositions($texts->text($file));

            return self::finding($d, $positions[$file]) + ['file' => $file];
        }, array_values($unique));
    }

    public function import(string $source, string $from): ImportResult
    {
        if ($from === 'html') {
            $effective = $this->options([]);
            $result = Carve::importDocument($source, new TypedOptions(rawHtml: self::boolOption($effective, 'rawHtml')), new PhpImport(ImportFormat::Html));

            return new ImportResult($result->source, 'html', $result->diagnostics, $result);
        }
        // The 0.1 Markdown importer read GitHub Flavored Markdown; in 0.2 `markdown` is CommonMark only.
        $format = match ($from) {
            'markdown', 'gfm' => 'gfm',
            'djot' => 'djot',
            default => throw new InvalidArgumentException('Unknown Carve import format: ' . $from),
        };
        $result = Carve::importDocument($source, new TypedOptions(), new PhpImport(ImportFormat::from($format)));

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
        $name = $options['preset'] ?? $this->config['preset'] ?? 'default';
        $presets = $this->config['presets'];
        if (!is_array($presets) || !is_string($name) || !isset($presets[$name]) || !is_array($presets[$name])) {
            throw new InvalidArgumentException('Unknown Carve preset.');
        }
        unset($options['preset']);

        $effective = array_replace($this->config, $presets[$name], $options);
        if (isset($effective['preset'])) {
            $effective['preset'] = $name;
        }
        // Rule settings merge per rule id, so a call can switch one rule without dropping the configured ones.
        $layers = [$this->config['rules']];
        foreach ([$presets[$name], $options] as $layer) {
            if (array_key_exists('rules', $layer)) {
                $layers[] = $layer['rules'];
            }
        }
        // A malformed layer stays in place, so rulesOption() rejects it.
        $maps = array_filter($layers, 'is_array');
        $effective['rules'] = count($maps) === count($layers) ? array_replace(...$maps) : current(array_diff_key($layers, $maps));
        foreach (array_keys($effective) as $key) {
            if (!array_key_exists($key, $this->config) && !in_array($key, self::HOST_KEYS, true)) {
                throw new InvalidArgumentException('Unknown Carve 0.2 option: ' . $key);
            }
        }

        return $effective;
    }

    /**
     * @param array<string, mixed> $settings
     *
     * @throws \InvalidArgumentException
     */
    private static function typedOptions(array $settings): TypedOptions
    {
        $includes = $settings['includes'] ?? null;
        if (is_array($includes) && is_callable($includes['resolver']) && !$includes['resolver'] instanceof Closure) {
            $includes['resolver'] = Closure::fromCallable($includes['resolver']);
        }
        if (is_array($includes) && $includes['resolver'] instanceof Closure && !self::acceptsRequest($includes['resolver'], IncludeRequest::class)) {
            $legacyResolver = $includes['resolver'];
            $includes['resolver'] = static function (IncludeRequest $request) use ($legacyResolver): IncludeResponse {
                $answer = $legacyResolver([
                    'path' => $request->path,
                    'budget' => $request->budget,
                    'options' => $request->options === null ? [] : array_filter([
                        'lines' => $request->options->lines,
                        'region' => $request->options->region,
                        'rows' => $request->options->rows,
                        'cols' => $request->options->cols,
                        'shift' => $request->options->shift,
                        'code' => $request->options->code,
                    ], static fn ($value): bool => $value !== null),
                    'section' => $request->section,
                    'from' => $request->from,
                ]);

                return new IncludeResponse(
                    text: $answer['text'] ?? null,
                    id: $answer['id'] ?? null,
                    failure: isset($answer['failure']) ? IncludeFailure::from($answer['failure']) : null,
                );
            };
        }
        $renderers = $settings['renderers'] ?? null;
        if (is_array($renderers)) {
            $resolved = [];
            foreach ($renderers as $name => $renderer) {
                if (!is_string($name)) {
                    throw new InvalidArgumentException('Invalid Carve renderer name.');
                }
                if ($renderer === 'standard') {
                    $renderer = new StandardRenderer();
                }
                if (!$renderer instanceof NodeRenderer && !$renderer instanceof Closure && !$renderer instanceof StandardRenderer) {
                    throw new InvalidArgumentException('Invalid Carve renderer.');
                }
                $resolved[$name] = $renderer;
            }
            $renderers = new Renderers($resolved);
        }
        $extensions = $settings['extensions'] ?? null;
        if (is_array($extensions)) {
            $selected = [];
            foreach ($extensions as $extension) {
                if (!$extension instanceof ExtensionDefinition && !$extension instanceof ExtensionProvider && !$extension instanceof Name) {
                    throw new InvalidArgumentException('Invalid Carve extension.');
                }
                $selected[] = $extension;
            }
            $extensions = $selected;
        } else {
            $extensions = OptionDefault::Unset;
        }
        $social = $settings['social'] ?? null;
        if (is_array($social) && $social !== []) {
            $mentionResolver = $social['resolveMention'] ?? null;
            $tagResolver = $social['resolveTag'] ?? null;
            $wrapResolver = static function (Closure $legacy): Closure {
                return static function (SocialRequest $request) use ($legacy): ?string {
                    $value = ['kind' => $request->kind->value, 'name' => $request->name];
                    if ($request->context !== null) {
                        $value['context'] = json_decode($request->context->json, true, flags: JSON_THROW_ON_ERROR);
                    }

                    $url = $legacy($value);

                    return is_string($url) ? $url : null;
                };
            };
            if (is_callable($mentionResolver) && !$mentionResolver instanceof SocialResolver) {
                $mentionResolver = Closure::fromCallable($mentionResolver);
            }
            if (is_callable($tagResolver) && !$tagResolver instanceof SocialResolver) {
                $tagResolver = Closure::fromCallable($tagResolver);
            }
            $social = new Social(
                mentionUrl: is_string($social['mentionUrl'] ?? null) ? $social['mentionUrl'] : null,
                tagUrl: is_string($social['tagUrl'] ?? null) ? $social['tagUrl'] : null,
                resolveMention: $mentionResolver instanceof SocialResolver ? $mentionResolver : ($mentionResolver instanceof Closure ? (self::acceptsRequest($mentionResolver, SocialRequest::class) ? $mentionResolver : $wrapResolver($mentionResolver)) : null),
                resolveTag: $tagResolver instanceof SocialResolver ? $tagResolver : ($tagResolver instanceof Closure ? (self::acceptsRequest($tagResolver, SocialRequest::class) ? $tagResolver : $wrapResolver($tagResolver)) : null),
                context: array_key_exists('context', $social) ? new JsonValue(json_encode($social['context'], JSON_THROW_ON_ERROR)) : null,
            );
        } else {
            $social = OptionDefault::Unset;
        }
        $labels = $settings['labels'] ?? null;
        if (is_array($labels) && $labels !== []) {
            $selectedLabels = [];
            foreach ($labels as $key => $value) {
                if (!is_string($key) || !is_string($value)) {
                    throw new InvalidArgumentException('Invalid Carve labels.');
                }
                $selectedLabels[$key] = $value;
            }
            $core = array_intersect_key($selectedLabels, array_fill_keys([
                'footnoteBacklink', 'indexBackref', 'tabsGroup', 'codeGroup', 'endnotes', 'tocNav', 'task',
                'admonitionNote', 'admonitionTip', 'admonitionWarning', 'admonitionDanger', 'admonitionInfo',
                'admonitionSuccess', 'admonitionExample', 'admonitionQuote',
            ], true));
            $labels = new Labels(...$core, extensions: array_diff_key($selectedLabels, $core));
        } else {
            $labels = OptionDefault::Unset;
        }
        $urlPolicy = $settings['urlPolicy'] ?? null;
        if (is_array($urlPolicy)) {
            $allow = $urlPolicy['allow'] ?? null;
            $deny = $urlPolicy['deny'] ?? null;
            $urlPolicy = new UrlPolicy(
                allow: is_array($allow) ? array_values(array_filter($allow, 'is_string')) : null,
                deny: is_array($deny) ? array_values(array_filter($deny, 'is_string')) : null,
            );
        } else {
            $urlPolicy = OptionDefault::Unset;
        }
        $resolver = is_array($includes) ? ($includes['resolver'] ?? null) : null;
        $file = is_array($includes) ? ($includes['file'] ?? null) : null;
        $texts = is_array($includes) ? ($includes['texts'] ?? null) : null;
        if ($texts instanceof IncludeTexts && ($resolver instanceof Closure || $resolver instanceof IncludeResolver)) {
            $resolver = $texts->recording($resolver);
        }

        return new TypedOptions(
            alignTables: self::boolOption($settings, 'alignTables'),
            extensions: $extensions,
            headingIds: self::enumOption($settings, 'headingIds', HeadingIds::class),
            headingShift: self::intOption($settings, 'headingShift'),
            includes: ($resolver instanceof Closure || $resolver instanceof IncludeResolver) ? new Includes($resolver, file: is_string($file) ? $file : null) : OptionDefault::Unset,
            idPrefix: self::stringOption($settings, 'idPrefix'),
            maxLosses: self::intOption($settings, 'maxLosses'),
            mode: self::enumOption($settings, 'mode', RenderMode::class),
            profile: self::enumOption($settings, 'profile', RenderProfile::class),
            rawHtml: self::boolOption($settings, 'rawHtml'),
            renderers: $renderers instanceof Renderers ? $renderers : OptionDefault::Unset,
            roundtrip: self::boolOption($settings, 'roundtrip'),
            platforms: self::platformsOption($settings),
            rules: self::rulesOption($settings),
            sections: self::boolOption($settings, 'sections'),
            smartTypography: self::boolOption($settings, 'smartTypography'),
            softBreak: self::enumOption($settings, 'softBreak', SoftBreak::class),
            social: $social,
            sourceLines: self::boolOption($settings, 'sourceLines'),
            strictLosses: self::boolOption($settings, 'strictLosses'),
            symbols: self::stringMapOption($settings, 'symbols'),
            labels: $labels,
            urlPolicy: $urlPolicy,
        );
    }

    /**
     * @param array<string, mixed> $effective
     *
     * @return array<string, mixed>
     */
    private static function lintSettings(array $effective): array
    {
        return ['rules' => $effective['rules'], 'platforms' => $effective['platforms'], 'headingIds' => $effective['headingIds']];
    }

    /**
     * @param array<string, mixed> $settings
     *
     * @throws \InvalidArgumentException
     *
     * @return \MarkupCarve\Carve\Option\OptionDefault|list<\MarkupCarve\Carve\Option\Platform>
     */
    private static function platformsOption(array $settings): OptionDefault|array
    {
        $platforms = array_key_exists('platforms', $settings) ? $settings['platforms'] : [];
        if (!is_array($platforms)) {
            throw new InvalidArgumentException('Invalid Carve platforms.');
        }
        $selected = [];
        foreach ($platforms as $platform) {
            $selected[] = $platform instanceof Platform ? $platform : (is_string($platform) ? Platform::tryFrom($platform) : null)
                ?? throw new InvalidArgumentException('Unknown Carve platform.');
        }

        return $selected === [] ? OptionDefault::Unset : $selected;
    }

    /**
     * @param array<string, mixed> $settings
     *
     * @throws \InvalidArgumentException
     *
     * @return \MarkupCarve\Carve\Option\OptionDefault|array<string, \MarkupCarve\Carve\Option\RuleState>
     */
    private static function rulesOption(array $settings): OptionDefault|array
    {
        $rules = array_key_exists('rules', $settings) ? $settings['rules'] : [];
        if (!is_array($rules)) {
            throw new InvalidArgumentException('Invalid Carve rules.');
        }
        if ($rules === []) {
            return OptionDefault::Unset;
        }
        $states = [];
        foreach ($rules as $rule => $state) {
            if (!is_string($rule) || LintRule::tryFrom($rule) === null) {
                throw new InvalidArgumentException('Unknown Carve lint rule: ' . $rule);
            }
            $states[$rule] = match (true) {
                $state instanceof RuleState => $state,
                $state === true, $state === 'on' => RuleState::On,
                $state === false, $state === 'off' => RuleState::Off,
                default => throw new InvalidArgumentException('Carve rule ' . $rule . ' must be on or off.'),
            };
        }

        return $states;
    }

    /**
     * @param array<string, mixed> $settings
     * @param string $key
     * @param class-string<\BackedEnum> $type
     *
     * @throws \InvalidArgumentException
     */
    private static function enumOption(array $settings, string $key, string $type): BackedEnum|OptionDefault
    {
        if (!array_key_exists($key, $settings)) {
            return OptionDefault::Unset;
        }
        $value = $settings[$key];
        if ($value instanceof $type) {
            return $value;
        }
        if (is_string($value)) {
            $case = $type::tryFrom($value);
            if ($case !== null) {
                return $case;
            }
        }

        throw new InvalidArgumentException(sprintf('Carve option "%s" must be a %s case or its string value.', $key, $type));
    }

    private static function acceptsRequest(Closure $resolver, string $requestClass): bool
    {
        $parameters = (new ReflectionFunction($resolver))->getParameters();
        $type = isset($parameters[0]) ? $parameters[0]->getType() : null;
        $types = $type instanceof ReflectionUnionType ? $type->getTypes() : [$type];
        foreach ($types as $namedType) {
            if ($namedType instanceof ReflectionNamedType && $namedType->getName() === 'array') {
                return false;
            }
        }
        foreach ($types as $namedType) {
            if ($namedType instanceof ReflectionNamedType && $namedType->getName() === $requestClass) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<string, mixed> $settings
     * @param string $key
     *
     * @throws \InvalidArgumentException
     */
    private static function boolOption(array $settings, string $key): OptionDefault|bool
    {
        if (!array_key_exists($key, $settings)) {
            return OptionDefault::Unset;
        }
        if (!is_bool($settings[$key])) {
            throw new InvalidArgumentException('Invalid Carve option: ' . $key);
        }

        return $settings[$key];
    }

    /**
     * @param array<string, mixed> $settings
     * @param string $key
     *
     * @throws \InvalidArgumentException
     */
    private static function intOption(array $settings, string $key): OptionDefault|int
    {
        if (!array_key_exists($key, $settings)) {
            return OptionDefault::Unset;
        }
        if (!is_int($settings[$key])) {
            throw new InvalidArgumentException('Invalid Carve option: ' . $key);
        }

        return $settings[$key];
    }

    /**
     * @param array<string, mixed> $settings
     * @param string $key
     *
     * @throws \InvalidArgumentException
     */
    private static function stringOption(array $settings, string $key): OptionDefault|string
    {
        if (!array_key_exists($key, $settings)) {
            return OptionDefault::Unset;
        }
        if (!is_string($settings[$key])) {
            throw new InvalidArgumentException('Invalid Carve option: ' . $key);
        }

        return $settings[$key];
    }

    /**
     * @param array<string, mixed> $settings
     * @param string $key
     *
     * @throws \InvalidArgumentException
     *
     * @return \MarkupCarve\Carve\Option\OptionDefault|array<string, string>
     */
    private static function stringMapOption(array $settings, string $key): OptionDefault|array
    {
        if (!array_key_exists($key, $settings)) {
            return OptionDefault::Unset;
        }
        if (!is_array($settings[$key])) {
            throw new InvalidArgumentException('Invalid Carve option: ' . $key);
        }
        $values = [];
        foreach ($settings[$key] as $name => $value) {
            if (!is_string($name) || !is_string($value)) {
                throw new InvalidArgumentException('Invalid Carve option: ' . $key);
            }
            $values[$name] = $value;
        }

        return $values;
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
        $static = in_array($effective['mode'], [RenderMode::Static, RenderMode::Static->value], true);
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
                    $own = $definition->renderer ?? ($static ? $definition->buildTimeRenderer : null);
                    if ($own === null && ($definition->name === 'carve.toc' || $definition->name === 'carve.tocPlacement')) {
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
            foreach (['rawHtml', 'urlPolicy', 'profile', 'mode', 'sections', 'smartTypography', 'softBreak', 'social', 'headingIds', 'idPrefix', 'sourceLines', 'strictLosses', 'roundtrip', 'symbols', 'labels'] as $key) {
                $out[$key] = $effective[$key];
            }
        }
        $resolver = $effective['includeResolver'] ?? $effective['includes'];
        if ($file !== null && $resolver === null && $effective['includeRoot'] !== null) {
            if (!is_string($effective['includeRoot'])) {
                throw new InvalidArgumentException('Invalid Carve includeRoot.');
            }
            if (!str_starts_with($effective['includeRoot'], '/')) {
                throw new InvalidArgumentException('Carve includeRoot must be an absolute directory.');
            }
            $root = realpath($effective['includeRoot']);
            if ($root === false || !str_starts_with($file, rtrim($root, '/') . '/')) {
                throw new InvalidArgumentException('Carve source must be inside includeRoot.');
            }
            $resolver = FileResolver::forRoot($root);
            // The resolver answers with ids relative to the root, so the entry needs the same form to be found in a cycle.
            $file = ltrim(substr($file, strlen(rtrim($root, '/'))), '/');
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
     * @param string|null $file
     *
     * @throws \MarkupCarve\Carve\CarveInputError
     */
    private function parseSource(string $source, array $effective, ?string $file = null): ParseResult
    {
        $profile = self::enumOption($effective, 'profile', RenderProfile::class);
        $max = $profile instanceof RenderProfile ? Profile::maxLength($profile) : null;
        if ($profile instanceof RenderProfile && $max !== null && strlen($source) > $max) {
            throw new CarveInputError($profile, $max);
        }

        return Carve::parseWithDiagnostics($source, self::typedOptions(['headingIds' => $effective['headingIds']] + $this->engineOptions($effective, 'parse', $file)));
    }

    /**
     * Renders the parsed document itself, so the HTML and the dependencies come from the same include answers.
     *
     * @param string $source
     * @param \MarkupCarve\Carve\ParseResult $parsed
     * @param array<string, mixed> $effective
     *
     * @throws \MarkupCarve\Carve\CarveRenderError
     */
    private function renderParsed(string $source, ParseResult $parsed, array $effective): RenderedCarve
    {
        $options = $this->engineOptions($effective, 'render');
        unset($options['includes']);
        [$options['extensions'], $transforms] = self::orderedExtensions(is_array($options['extensions']) ? $options['extensions'] : []);
        $markerName = 'data-carve-host-toc-' . bin2hex(random_bytes(8));
        array_push($transforms, new DocumentTransform('cake.metadata', static fn (Document $view): Document => self::markHeadings($view, $markerName)));
        $options['maxLosses'] = PHP_INT_MAX;
        $rendered = Carve::renderWithDocumentTransforms($parsed->tree, $transforms, self::typedOptions($options));
        if ($effective['strictLosses'] === true) {
            $losses = array_values(array_filter($rendered->diagnostics, static fn (Diagnostic $d): bool => $d->channel === Channel::RenderLoss));
            if ($losses !== []) {
                throw new CarveRenderError($losses);
            }
        }
        $frontmatter = null;
        foreach ($parsed->tree->children as $node) {
            if ($node instanceof Frontmatter) {
                $frontmatter = ['format' => $node->format, 'content' => $node->value];
            }
        }
        $toc = self::markedHeadings($rendered->html, $markerName, $effective['sections'] === true);
        $html = preg_replace('/ ' . $markerName . '="[^"]*"/', '', $rendered->html) ?? $rendered->html;
        [$diagnostics, $suppressed] = self::capped([...$parsed->diagnostics, ...$rendered->diagnostics]);
        $positions = new SourcePositions($source);
        $warnings = array_map(static fn (Diagnostic $d): array => self::finding($d, $positions, true), $diagnostics);
        $suppressed += $parsed->suppressedDiagnostics + $rendered->suppressedDiagnostics;

        return new RenderedCarve($source, $html, $toc, $frontmatter, $warnings, $this->dependencies($parsed->tree), $suppressed);
    }

    /**
     * Caps the render losses, but keeps the first of every rule: validation must see a profile violation after any
     * number of other losses.
     *
     * @param array<\MarkupCarve\Carve\Diagnostics\Diagnostic> $diagnostics
     *
     * @return array{array<\MarkupCarve\Carve\Diagnostics\Diagnostic>, int}
     */
    private static function capped(array $diagnostics): array
    {
        $kept = [];
        $seen = [];
        $losses = 0;
        $suppressed = 0;
        foreach ($diagnostics as $diagnostic) {
            if ($diagnostic->channel === Channel::RenderLoss) {
                if ($losses++ >= self::MAX_LOSSES && isset($seen[$diagnostic->code->value])) {
                    $suppressed++;

                    continue;
                }
                $seen[$diagnostic->code->value] = true;
            }
            $kept[] = $diagnostic;
        }

        return [$kept, $suppressed];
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
                    $entry = new ExtensionDefinition(
                        $entry->name,
                        $entry->version,
                        $entry->slots,
                        $entry->matcher,
                        $entry->parent,
                        $entry->transform,
                        $entry->renderer,
                        $entry->buildTimeRenderer,
                        $entry->semanticKeys,
                        $entry->quotes,
                        exporters: $entry->exporters,
                        apostrophe: $entry->apostrophe,
                        trustedRaw: $entry->trustedRaw,
                    );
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
        $tree = Carve::parse($source, self::typedOptions(['headingIds' => $effective['headingIds']] + $this->engineOptions($effective, 'parse', $file)));

        $writerOptions = $this->engineOptions($effective, 'render', $file);
        if ($target !== 'text') {
            $read = ['smartTypography', 'strictLosses', 'urlPolicy', 'profile', 'extensions'];
            // The engine's plain text and ANSI exports refuse these.
            if ($target === 'markdown') {
                array_push($read, 'headingShift', 'social', 'roundtrip');
            }
            $writerOptions = array_intersect_key($writerOptions, array_flip($read));
        }

        return Carve::writeTo($target, $tree, self::typedOptions($writerOptions), $registry);
    }

    /**
     * @return array<array<string, mixed>>
     */
    private function dependencies(Document $tree): array
    {
        return array_map(static fn ($d): array => [
            'path' => $d->path,
            'resolved' => $d->read,
            'id' => $d->file,
        ], Carve::includeDependencies($tree));
    }

    /**
     * Marks the headings and their permalinks, so the table of contents can be read from the rendered HTML. The copy
     * keeps every other node, and with it what the engine knows about the node, such as its snippet.
     */
    private static function markHeadings(Document $view, string $markerName): Document
    {
        $mark = static function (Attributed $node, string $value) use ($markerName): Attributes {
            $attrs = $node->attributes();
            $keyValues = [...$attrs->keyValues ?? [], [$markerName, $value]];

            return $attrs === null ? new Attributes(keyValues: $keyValues) : $attrs->withKeyValues($keyValues);
        };

        return (new ChildListRewriter(static function (array $nodes) use ($mark): array {
            foreach ($nodes as $index => $node) {
                if ($node instanceof Heading) {
                    $nodes[$index] = $node->withAttrs($mark($node, 'heading'));
                } elseif (($node instanceof Link || $node instanceof Span) && ($node->data->items[Navigation::PERMALINKS] ?? null) !== null) {
                    $nodes[$index] = $node->withAttrs($mark($node, 'permalink'));
                }
            }

            return $nodes;
        }))->document($view);
    }

    /**
     * The headings the HTML holds, in its order; one a profile or a renderer dropped is not there.
     *
     * @return array<array{level: int, id: string|null, text: string}>
     */
    private static function markedHeadings(string $html, string $markerName, bool $sectionsEnabled): array
    {
        preg_match_all('/<\/?section\b[^>]*>|<(h[1-6]|div)\b[^>]* ' . $markerName . '="heading"[^>]*>(.*?)<\/\1>/is', $html, $matches, PREG_SET_ORDER);
        $sections = [];
        $toc = [];
        foreach ($matches as $match) {
            $tag = $match[0];
            if (str_starts_with($tag, '</section')) {
                array_pop($sections);

                continue;
            }
            if (!isset($match[1], $match[2])) {
                $sections[] = self::tagId($tag);

                continue;
            }
            $tag = substr($tag, 0, (int)strpos($tag, '>') + 1);
            $level = (int)substr($match[1], 1);
            if ($level === 0) {
                $level = preg_match('/\saria-level="(\d+)"/', $tag, $found) === 1 ? (int)$found[1] : 1;
            }
            $id = self::tagId($tag);
            if ($id === null && $sectionsEnabled && $sections !== []) {
                $id = $sections[array_key_last($sections)];
            }
            $toc[] = ['level' => $level, 'id' => $id, 'text' => self::headingText($match[2], $markerName)];
        }

        return $toc;
    }

    /**
     * The visible text of a heading's HTML, without its permalink and footnote references.
     */
    private static function headingText(string $html, string $markerName): string
    {
        $text = preg_replace(
            [
                '/<!--.*?-->/s',
                '/<(a|span)\b[^>]* ' . $markerName . '="permalink"[^>]*>.*?<\/\1>/is',
                '/<a\b[^>]* role="doc-noteref"[^>]*>.*?<\/a>/is',
                '/<img\b[^>]* alt="([^"]*)"[^>]*>/i',
                '/(role="math"[^>]*>)\\\\\((.*?)\\\\\)(?=<)/s',
                '/<br\b[^>]*>\s*|\n/i',
                '/<\/?[a-z][^>]*>/i',
            ],
            ['', '', '', '$1', '$1$2', ' ', ''],
            $html,
        ) ?? '';

        return trim(html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }

    private static function tagId(string $tag): ?string
    {
        return preg_match('/(?:^|\s)id="([^"]*)"/i', $tag, $match) === 1
            ? html_entity_decode($match[1], ENT_QUOTES | ENT_HTML5, 'UTF-8') : null;
    }

    /**
     * The visible text validation measures. A cross-reference counts its key, not the text of its target, which any
     * number of references could repeat.
     *
     * @param \MarkupCarve\Carve\Node $node
     * @param array<array-key, string> $symbols The configured symbol replacements.
     * @param bool $smartTypography
     */
    public static function plainText(Node $node, array $symbols = [], bool $smartTypography = true): string
    {
        $field = match ($node->type) {
            'text', 'code', 'code_block', 'math', 'literal_inline' => 'value',
            'image' => 'alt',
            'abbreviation', 'xref' => 'key',
            'autolink' => isset($node->f['text']) ? 'text' : 'href',
            'smart_punctuation' => $smartTypography ? 'glyph' : 'source',
            'mention' => isset($node->f['label']) ? 'label' : 'target',
            'symbol', 'tag' => 'name',
            default => null,
        };
        $text = $field !== null && is_string($node->f[$field] ?? null) ? $node->f[$field] : '';
        $text = match ($node->type) {
            'mention' => $field === 'target' ? '@' . $text : $text,
            'tag' => '#' . $text,
            'symbol' => $symbols[$text] ?? ':' . $text . ':',
            'non_breaking_space' => "\u{00A0}",
            default => $text,
        };
        if (in_array($node->type, ['soft_break', 'hard_break'], true)) {
            return "\n";
        }
        foreach ($node->children ?? [] as $index => $child) {
            if ($index > 0 && in_array($node->type, ['document', 'list', 'block_quote'], true)) {
                $text .= "\n";
            }
            $text .= self::plainText($child, $symbols, $smartTypography);
        }

        return $text;
    }

    /**
     * @return array{rule: string, message: string, line: int, column: int}
     */
    private static function finding(Diagnostic $diagnostic, SourcePositions $positions, bool $atIncludeSite = false): array
    {
        $range = $diagnostic->range;
        // Without a file in the result, a finding in included text points at the outermost include.
        if ($atIncludeSite && ($diagnostic->includedBy ?? []) !== []) {
            $range = $diagnostic->includedBy[0]->range;
        }
        [$line, $column] = $positions->at(max(0, $range->startOffset ?? 0));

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
        // What a resolver answers can change while the source stays the same; a file key covers includes itself.
        if ($kind === 'string' && ($options['includeResolver'] ?? $options['includes']) !== null) {
            return null;
        }
        $social = is_array($options['social']) ? $options['social'] : [];
        if (isset($social['resolveMention']) || isset($social['resolveTag'])) {
            return null;
        }
        $keyOptions = $options;
        unset($keyOptions['cache'], $keyOptions['presets']);
        array_walk_recursive($keyOptions, static function (mixed &$value): void {
            if ($value instanceof BackedEnum) {
                $value = $value->value;
            }
        });
        if (self::containsObject($keyOptions)) {
            return null;
        }
        $prefix = $cache['prefix'] ?? 'carve_';
        if (!is_string($prefix)) {
            throw new InvalidArgumentException('Invalid Carve cache prefix.');
        }

        return $prefix . hash('sha256', serialize([
            Carve::class, self::installedVersions(),
            $kind, $source, $cache['version'] ?? null, $keyOptions,
        ]));
    }

    /**
     * The installed engine and plugin: an update of either one can change the cached result. A path repository may
     * have no commit, so the version counts too.
     *
     * @return array<array{string|null, string|null}>
     */
    private static function installedVersions(): array
    {
        return array_map(
            static fn (string $package): array => InstalledVersions::isInstalled($package)
                ? [InstalledVersions::getVersion($package), InstalledVersions::getReference($package)] : [null, null],
            ['markup-carve/carve-php', 'markup-carve/cakephp-carve'],
        );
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
