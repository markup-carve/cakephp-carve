# Configuration

Copy the keys you use from [`config/app.example.php`](https://github.com/markup-carve/cakephp-carve/blob/main/config/app.example.php) into your CakePHP configuration. The plugin's 0.2 options are documented in [rendering and options](rendering-and-options.md). Use `rawHtml` and `urlPolicy` for trust, `profile` for permitted markup, `includeRoot` or `includeResolver` for includes, `extensions` for Carve definitions or names, `renderers` for extension renderers, and `writers` for custom output targets.

The 0.1 keys `safeMode`, `xhtml`, `strict`, `warnings`, `onDisallowed`, and `roundTripMode` have no direct 0.2 mapping. Use `softBreak` for the engine's line break mode, `headingIds` for heading IDs, and `social` for mention and tag links. The plugin rejects unknown options, in the `Carve` configuration, in the renderer's constructor and on a call, so old security configuration cannot be mistaken for an active policy. A custom renderer implementing `CarveRendererInterface` also implements `textLength()` so validation measures included content, and can implement `LintsWithOptions` so validation passes the selected preset and its lint rules to `lintWith()`; without it, validation filters the findings of `lint()`.

`preset` names the preset that applies when a call selects none.

The `renderers` option maps extension names to `standard`, a closure, a `NodeRenderer`, or a `StandardRenderer`. Set the options of a standard renderer on its extension entry, for example `['type' => 'tabs', 'mode' => 'aria']`. The plugin registers the standard renderer for each configured table of contents extension. An entry in `renderers` for the same extension takes precedence.
