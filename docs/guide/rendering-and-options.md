# Rendering and options in Carve 0.2

The plugin uses the `MarkupCarve\Carve\Carve` engine.

```php
use MarkupCarve\CakeCarve\Carve\CarveRenderer;

$renderer = new CarveRenderer();
echo $renderer->toHtml('Hello, *CakePHP*.');
```

```html
<p>Hello, <strong>CakePHP</strong>.</p>
```

`toHtml()` returns an HTML fragment. By default, headings render inside section elements. `render()` returns a `RenderedCarve` with `html()`, `toc()`, `warnings()`, `suppressedWarnings()`, `dependencies()`, `meta()`, and `hasFrontmatter()`. `toc()` lists the headings the HTML holds with their visible text, so a heading the profile turns into text is not in it. `warnings()` lists up to 100 render losses and always the first one of each rule; `suppressedWarnings()` counts the rest. A warning about included text points at its include. Frontmatter is core syntax in 0.2; it needs no extension registration. JSON metadata works directly, while YAML needs `symfony/yaml` or PHP's `yaml` extension.

```php
$result = $renderer->render("---json\n{\"title\":\"Hello\"}\n---\n\n# Hello\n");
echo $result->meta('title');
```

## Options

The merge order is defaults, application `Carve` config, selected preset, then options on the call. The engine validates its options. Old 0.1 option names are rejected instead of being silently ignored.

Use carve-php enum cases for `profile`, `mode`, `softBreak`, and `headingIds`, or their string values. For example, `'profile' => RenderProfile::Comment` and `'profile' => 'comment'` are equivalent. Import `MarkupCarve\Carve\Option\RenderProfile` for the enum form. Invalid values raise an error naming the option.

| Option | Values | Default | Purpose |
| --- | --- | --- | --- |
| `rawHtml` | Boolean | `false` | Allow explicit raw HTML when the source is trusted. |
| `urlPolicy` | Scheme deny or allow list | Denies dangerous schemes | Filter link and image URLs. |
| `profile` | `full`, `article`, `comment`, `minimal` | `full` | Limit supported markup. |
| `mode` | `interactive`, `static` | `interactive` | Select render mode. |
| `sections` | Boolean | `true` | Wrap headings and following content in sections. |
| `smartTypography` | Boolean | `true` | Enable typographic substitutions. |
| `softBreak` | `newline`, `space`, `br` | `newline` | Render soft line breaks. |
| `headingIds` | Engine heading ID mode | `keep-case` | Choose generated heading IDs. |
| `idPrefix` | String | Empty | Put a prefix before every ID in the HTML and every link to one, so several texts can share a page. |
| `social` | Mention and tag URL options | Empty | Link social references. |
| `sourceLines` | Boolean | `false` | Add source positions to HTML. |
| `strictLosses` | Boolean | `false` | Treat render losses as errors: a render or an export with one throws. |
| `roundtrip` | Boolean | `false` | Emit roundtrip carriers in HTML and Markdown. |
| `rules` | Lint rule ID to `on`, `off`, boolean, or `RuleState` | Empty | Turn lint rules on or off for `lint()` and `lintFile()`. |
| `platforms` | `github` or `Platform` cases | Empty | Run the platform lint rules (`platform-issue-reference`, `platform-mention-token`). |
| `symbols`, `labels` | Name to string map | Empty | Override symbols and UI labels. |
| `includeRoot` | Absolute path or `null` | `null` | Confine file includes to this root. |
| `includeResolver` | Carve resolver or callable | `null` | Supply custom include content. |
| `extensions` | Carve definitions, providers, or named bundles | Empty | Register 0.2 extensions. |
| `writers` | Carve output writer instances | Empty | Register output targets. |
| `cache` | `false` or Cake cache config map | `false` | Cache rendered results. |
| `presets`, `preset` | Named option maps, name | `default` | Reuse option sets. |

The `comment` preset selects the comment profile. The `trusted` preset enables raw HTML. Neither preset weakens the URL policy. Use `rawHtml` only for trusted authors.

## Files and includes

```php
$result = $renderer->renderFile(ROOT . '/content/article.crv', [
    'includeRoot' => ROOT . '/content',
]);
```

`includeRoot` must be absolute and contain the entry file. A document reads at most 1,000 includes; later ones stay unexpanded and a warning reports `include-budget`. A custom `includeResolver` takes precedence and implements `IncludeResolver::resolve(IncludeRequest $request): IncludeResponse`, or is a callable with the same signature. Legacy callables accepting and returning arrays also work. The result exposes each include path, resolved state, and dependency identity. Each include is resolved once per render. `lintFile()` uses the same resolver configuration and gives a finding in included text the resolver's `id` as `file`, with the line and column in that text.

## Formatting, linting, and import

```php
$source = $renderer->format("a  \nb\n");
$findings = $renderer->lint("{#a}\nx\n\n{#a}\ny\n");
$imported = $renderer->import('<p>Hi <em>there</em></p>', 'html');
```

Since carve-php 0.2.3, style rules such as `heading-marker-mixed`, `plus-attach` and `table-column-arity` are off by default. Turn them on with the `rules` option, in the `Carve` config or per call:

```php
$renderer = new CarveRenderer(['rules' => ['heading-marker-mixed' => 'on']]);
$findings = $renderer->lint("# A\n\n== B\n");
// [['rule' => 'heading-marker-mixed', 'line' => 1, 'column' => 1, ...]]

$findings = $renderer->lintWith("# A\n\n== B\n", ['preset' => 'comment', 'rules' => ['plus-attach' => 'on']]);
$findings = $renderer->lintFile(ROOT . '/content/article.crv', ['rules' => ['heading-marker-mixed' => 'off']]);
```

`lintWith()` lints a string with call options, as `lintFile()` does for a file. Settings merge per rule: a call can switch one rule without dropping the configured ones. An unknown rule ID raises `InvalidArgumentException`. The `platform-*` rules run only when `platforms` lists `github`, for example `['platforms' => ['github']]` reports `#123` as `platform-issue-reference`; `rules` can still turn one of them off.

`format()` uses the 0.2 canonical source writer. `lint()` exposes the 0.2 diagnostic code as `rule`, with message, line, and column. HTML import returns canonical 0.2 source and diagnostics. Markdown, GFM, and Djot imports use the 0.2 importer. BBCode import is unavailable.

## Output writers

The `toText()`, `toMarkdown()`, `toAnsi()`, helper, behavior, and CLI methods remain available. They select a writer from `Carve::writers()` plus any instances in `writers`. The engine registers the text, Markdown, and ANSI writers. An application can register its own writer for the target `text`, which replaces the text output. carve-php reserves the targets `markdown`, `plain`, and `ansi` for its own writers.

```php
$renderer = new CarveRenderer(['writers' => [$yourTextWriter]]);
echo $renderer->toText('Hello');
```

The exports use the same `profile`, `urlPolicy`, `smartTypography`, `headingIds`, and `extensions` as the HTML, including the exporters an extension registers. Markdown also applies `social` and a `heading_levels` offset, which the engine's text and ANSI exports do not read. Document transforms run for HTML only.

A writer implements `MarkupCarve\Carve\Output\OutputWriter`. Registration is per renderer call, so one application's writer cannot change another application's registry.
