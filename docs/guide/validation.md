# Validate Carve input

Add the validator rule to reject content that exceeds a length limit or uses markup your application does not allow.

## Validate a visitor comment

In a table's `validationDefault()` method:

```php
$validator->setProvider('carve', \MarkupCarve\CakeCarve\Validation\CarveValidation::class)
    ->add('body', 'carve', [
        'rule' => ['valid', ['preset' => 'comment', 'profile' => 'comment', 'maxLength' => 500]],
        'provider' => 'carve',
    ]);
```

For a five-character limit, `CarveValidation::valid('Hello world', ['preset' => 'comment', 'maxLength' => 5])` returns `Carve content is too long.` Length is measured from resolved Carve text nodes, including content from a configured include resolver, bare URLs, symbols, mentions, tags, and math. A cross-reference counts the ID it names. Empty values pass this rule; add CakePHP presence and nonempty rules when content is required.

## Choose rule options

| Option | Default | What it does |
| --- | --- | --- |
| `preset` | `default` | Uses a configured render preset. |
| `profile` | From preset or config | Limits markup; `comment` suits visitor text. |
| `strict` | `false` | Rejects parse warnings. |
| `lint` | `false` | Rejects lint findings. |
| `lintRules` | All default rules | Limits lint checks to listed rule IDs and turns listed style rules on. |
| `ignoreLintRules` | `[]` | Excludes listed lint rule IDs and turns them off. |
| `minLength` | None | Requires a minimum plain text length. |
| `maxLength` | None | Sets a maximum plain text length. |

Style rules that are off by default in carve-php 0.2.3 (`heading-marker-mixed`, `plus-attach`, `table-column-arity` and others) fire when `lintRules` names them:

```php
$validator->add('body', 'carve', [
    'rule' => ['valid', ['lint' => true, 'lintRules' => ['heading-marker-mixed', 'duplicate-id']]],
    'provider' => 'carve',
]);
```

`CarveValidation::valid("# A\n\n== B\n", ['lint' => true, 'lintRules' => ['heading-marker-mixed']])` returns `Carve content has lint findings: 1:1 heading-marker-mixed: ...`; without `lintRules` the same text passes. The `rules` and `platforms` settings of the config and of the selected `preset` apply too; `lintRules` and `ignoreLintRules` win over them. IDs that are not configurable lint rules, such as `duplicate-id`, only filter findings.

Profile violations return `Carve content contains markup disallowed by its profile.` Lint and parse messages show up to three findings with line, column, rule, and message. The plugin maps Carve diagnostic codes to rule names and byte offsets to line and column. See [safe mode](safe-mode.md) for render settings to pair with validation.
