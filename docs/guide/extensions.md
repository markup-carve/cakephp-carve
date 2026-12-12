# Extensions in Carve 0.2

The 0.2 extension API takes `ExtensionDefinition`, `ExtensionProvider`, or names and option arrays in `extensions`. Names map to carve-php bundle factories. For example, `heading_permalinks`, `autolink`, `table_of_contents`, `wikilinks`, `citations`, and `default_attributes` run through the engine.

```php
$renderer = new \MarkupCarve\CakeCarve\Carve\CarveRenderer([
    'extensions' => [$provider],
]);
```

Use `ExtensionFactory::types()` for the supported names. Array entries use a `type` and snake case factory options, for example `['type' => 'wikilinks', 'url_template' => '/wiki/{page}']`. Unknown options fail. Bundle document transforms run during HTML rendering. Configure the `social` engine option for mentions; the old `mentions` name reports an error.

carve-php's `MarkupCarve\Carve\Extension\Name` enum holds the same names, so a case works wherever a name string does, also as the `type` of an array entry:

```php
use MarkupCarve\Carve\Extension\Name;
use MarkupCarve\Carve\Extension\TabsMode;

$renderer = new \MarkupCarve\CakeCarve\Carve\CarveRenderer([
    'extensions' => [
        'heading_permalinks',
        Name::Autolink,
        ['type' => Name::Tabs, 'mode' => TabsMode::Aria], // Or 'aria'.
        ['type' => Name::ExternalLinks, 'internal_hosts' => ['example.com']],
    ],
]);
```

Enum-backed extension options accept their carve-php enum cases or string values. For example, citations accept `CitationMode::Numbered` or `'numbered'`; catalog options such as table of contents list type work the same way.
