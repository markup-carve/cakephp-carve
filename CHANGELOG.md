# Changelog

## [Unreleased]

## [0.2.3] - 2026-12-30

### Breaking

- Unknown keys in the `Carve` config or the renderer's constructor throw `InvalidArgumentException`, as the configuration guide already said. Remove leftover 0.1 keys and typos (#41).
- With `strictLosses` on, a render with a loss throws `CarveRenderError`. It used to return empty HTML (#41).
- In a `.crv` layout with a heading above `{{content}}`, the body sits inside that heading's `<section>`. Check CSS that expects it next to the section (#41).
- A document reads at most 1,000 includes; carve-php 0.2.4 leaves later ones unexpanded and reports `include-budget`. Split larger documents (#44).
- Djot import needs `php-collective/djot` 0.1.37. Composer refuses later versions (#44).

### Fixes

- Validation rejects a profile violation that comes after 100 other losses, and `suppressedWarnings()` counts what `warnings()` leaves out (#41).
- Length limits count URLs, symbols, mentions, tags, math and typography (#41).
- Text, Markdown and ANSI output apply the profile, `headingIds` and the exporters of extensions. Markdown also applies the heading shift and `social` (#41).
- Includes are resolved once per render, so the HTML and `dependencies()` describe the same content. A file that includes itself is refused at once (#41).
- With `includeRoot` set, a custom include resolver no longer gets stale cached output (#41).
- An update of the plugin alone no longer serves HTML that the previous version cached (#43).
- `toc()` lists only the headings in the HTML, with their visible text (#41).
- A configured `preset` applies when a call selects none (#41).
- HTML with `roundtrip` keeps snippet references (#41).
- `lintFile()` gives the right positions in text from a custom resolver, and a render warning about included text points at its include (#41).
- Commands write tags such as `<info>` in a document to stdout unchanged. `convert` refuses a directory, and `lint` reports a finding in an included file once (#41).
- Saving a number or boolean in a source field updates the generated fields (#41).
- A `.crv` layout is read as one document, so link definitions and footnotes work across `{{content}}` (#41).

### Improvements

- Require carve-php 0.2.4. Its `table_chart` extension draws charts from tables (#44).
- Positions of lint findings and warnings no longer take quadratic time on long sources (#41).
- `ext-dom` is listed as a suggested extension; every import needs it (#41).
- The guides and the example config name the output writer an application can replace: the target `text` (#43).
- The Composer package no longer contains the docs build script (#43).

## [0.2.2] - 2026-12-19

### Fixes

- `lintRules` in `CarveValidation` turns the listed style rules on; with carve-php 0.2.3 they are off by default and a listed rule never fired (#39).
- Lint uses the configured `headingIds`, so links to generated heading IDs are no longer reported as broken (#39).
- `lintFile()` with includes lints in one pass, and a finding in included text from `lint()` points at its include (#39).
- A leading byte order mark no longer shifts lint columns on the first line (#39).

### Improvements

- New `rules` option turns lint rules on or off for `lint()`, `lintFile()` and validation, per rule across config, preset and call (#39).
- New `platforms` option runs the `platform-*` lint rules (#39).
- New `lintWith()` lints a string with call options; validation uses the selected preset (#39).
- `bin/cake carve lint --rule <id>[=on|off]` (#39).
- Require carve-php 0.2.3 (#39).

## [0.2.1] - 2026-12-12

### Fixes

- Support the typed Carve PHP 0.2.1 options, document tree, diagnostics, includes, and import results (#34).
- Accept enum values in renderer and extension configuration (#35).

### Improvements

- Require the published Carve PHP 0.2.1 engine (#34).
- Document the CakePHP adapter changes for the 0.2.1 upgrade (#36).
- Complete the release merge citations (#37, #38).

## [0.2.0] - 2026-12-04

### Breaking

- Port the CakePHP plugin to the published Carve 0.2 engine. Rendering, includes, formatting, linting, diagnostics, and HTML import use the 0.2 API; engine imports are `MarkupCarve\Carve\Carve`, and 0.1 code paths are gone (#9, #10).
- Replace safe mode settings with `rawHtml` and URL policy, and accept 0.2 extension definitions (#9).
- Remove the BBCode importer; carve-php 0.2 has none (#9).
- Code blocks use a plain-text fallback when no 0.2 grammar is configured.

### Fixes

- Key the render cache on the installed carve-php commit, so an engine upgrade no longer serves HTML from the previous engine (#17).

### Improvements

- Requires the published carve-php 0.2.0 engine.
- Text, Markdown, and ANSI output use the engine's built-in writers (#12).
- Configure named 0.2 extension bundles through `extensions`, for example `heading_permalinks`, `autolink`, `table_of_contents`, `wikilinks`, `citations`, and `default_attributes` (#14).
- Markdown and Djot import work again on 0.2; `markdown` and `gfm` both read GitHub Flavored Markdown (#16). Install `league/commonmark` or `php-collective/djot` to use them (#20).
- Extension entries accept the `MarkupCarve\Carve\Extension\Name` cases from carve-php, as the entry itself or as its `type`. `tabs` takes `mode` (`css` or `aria`) and `external_links` takes `internal_hosts` (#27).
- PlantUML fences are named `carve.plantuml.plantuml` and `carve.plantuml.puml`; their HTML is unchanged (#27).
- A configured table of contents renders through carve-php's standard renderer; a renderer the host registers for the same name wins (#26).

**Full Changelog**: https://github.com/markup-carve/cakephp-carve/compare/0.1.4...0.2.0

## [0.1.4] - 2026-11-12

Rendering, conversion, linting and formatting now follow the published carve-php 0.1.17 engine.

### Breaking

- HTML results from `toHtml()`, `render()->html()`, `renderFile()`, `CarveHelper` and `CarveView` no longer end with a final line feed, as the Carve HTML API specifies (#6).
- HTML import no longer reads `data-djot-*` attributes (markup-carve/carve#5735).
- The lint rule alias `a11y/heading-jump` is gone; use `heading-level-skip` in disable comments and rule lists.

### Improvements

- Requires `markup-carve/carve-php` 0.1.17.
- `carve format` writes thematic breaks as `***`, header cells as `|=`, and table alignment in braces (`|={>}`). The old `|=>` spelling is still read and is reported by the `deprecated-cell-alignment` lint rule.

**Full Changelog**: https://github.com/markup-carve/cakephp-carve/compare/0.1.3...0.1.4

## [0.1.3] - 2026-10-24

Rendering and conversion now follow the published carve-php 0.1.15 engine.

### Fixes

- Table spans, wrapped attributes in definitions and quotes, and lone `+` markers follow the current Carve rules through carve-php 0.1.15.

### Improvements

- The guide now covers the plugin from installation through rendering, validation, caching, and commands (#3).

**Full Changelog**: https://github.com/markup-carve/cakephp-carve/compare/0.1.2...0.1.3

## [0.1.2] - 2026-10-23

- `rawHtml` applies only to `safeMode: true`; `'strict'` and an explicit `SafeMode` instance keep their own raw HTML handling, so `allow` can no longer loosen them.
- Render, convert, and format commands replace output files with checked atomic writes; they need write access to the target's directory, and a file owned by another user is refused rather than handed to the current user.
- Configured extensions run for text, Markdown, and ANSI output.
- `CarveBehavior` regenerates its text and TOC fields when one of them was changed directly, as it already did for the HTML field.
- Layout placeholder values cannot introduce a second `{{content}}` slot.
- Diagram presets `d2`, `graphviz`, `wavedrom`, `abc`, `vega_lite`, and `chart` are available by name.
- File render reports expose `dependencies()` and `suppressedWarnings()`.
- `CarveRenderer::lintFile()` lints includes with the configured resolver; `carve lint` uses it.
- `carve render --format html|text|markdown|ansi` and `CarveRenderer::toAnsi()`.
- `carve format --align-tables`; `format()` takes `$alignTables`.
- `CarveHelper::file()`, `lint()` and `format()`.
- Validation option `strict` fails on any parse warning and names them. It used to be passed to the engine as strict parsing, undocumented.
- `rawHtml` (`strip`, `escape`, `allow`) sets raw HTML handling under `safeMode: true`; the default stays the engine's.
- `cache.version` enters the cache key and allows caching extension instances, closures and `renderers`; a closure is keyed by where it is defined and the values it captures, and one whose captured values cannot be serialized is not cached.
- `includeResolver` takes a custom include resolver; `IncludeCacheKeyProvider` lets it take part in the file cache.
- `CarveRendererInterface` gains `toAnsi()`, `renderFileAs()`, and `lintFile()`, and `format()` gains an optional `$alignTables`; custom renderers need to implement these additions.

## [0.1.1] - 2026-10-23

- `CarveBehavior` no longer saves a generated field set directly while its source field is not loaded; such a value is discarded instead of stored unrendered.
- File and string renders no longer share render cache keys.
- A relative `includeRoot` now expands includes instead of failing.
- `RenderedCarve::meta()` reads YAML frontmatter through `symfony/yaml` when installed; it used to need the `yaml` PHP extension and returned nothing without it.
- `labels`, `roundTripMode` and `renderers` options pass through to the engine.

## [0.1.0] - 2026-10-23

- Initial release of the CakePHP 5 Carve plugin.
- Add rendering, views, validation, behavior, commands, caching, and extensions.
