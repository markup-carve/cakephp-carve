# Visual editor

`CarveEditorHelper` renders a form field with a visual (WYSIWYG) editor. The field is an ordinary textarea that holds Carve source, so your table, entity, and validation stay as they are.

## Add the field

Load the helper in `src/View/AppView.php`:

```php
public function initialize(): void
{
    parent::initialize();
    $this->addHelper('MarkupCarve/CakeCarve.CarveEditor');
}
```

Use it in a form:

```php
<?= $this->Form->create($article) ?>
<?= $this->CarveEditor->control('body') ?>
<?= $this->Form->button(__('Save')) ?>
<?= $this->Form->end() ?>
```

The second argument takes the options of `FormHelper::control()`, such as `label`, `required`, or `rows`.

The plugin contains the built script, so the application needs no npm packages and no CDN. The helper adds the script and the stylesheet to the `script` and `css` blocks. Your layout has to print both with `$this->fetch('css')` and `$this->fetch('script')`, as the CakePHP skeleton does. CakePHP serves plugin assets by itself during development. For production, link them into your webroot:

```sh
bin/cake plugin assets symlink
```

## What gets saved

- Text that nobody edited is submitted exactly as it was loaded. After an edit, the blocks it did not touch keep their spelling.
- The Source tab shows the Carve source, and edits there appear in the Visual tab.
- Without JavaScript, or when the editor cannot load the text, the field remains a textarea with the source.
- When Carve has no spelling for an edit, a message below the editor says so.

The editor does not check what a user submits. Use [validation](validation.md) and a [profile](safe-mode.md) for text from people you do not trust, as with any other field.

## Options

Set options when you add the helper, or for one field under `editor`:

```php
$this->addHelper('MarkupCarve/CakeCarve.CarveEditor', [
    'labels' => ['bold' => __('Bold'), 'link' => __('Link')],
]);

echo $this->CarveEditor->control('comment', [
    'editor' => ['toolbar' => ['bold', 'italic', '|', 'link', 'bulletList']],
]);
```

| Option | Default | Meaning |
| --- | --- | --- |
| `toolbar` | all buttons | Button names in order. `'|'` starts a new group. |
| `labels` | English | Texts of the editor by key, listed in [`assets/labels.js`](https://github.com/markup-carve/cakephp-carve/blob/main/assets/labels.js). Callout types are `callout_note`, `callout_tip`, and so on. |
| `mode` | `visual` | The tab the field opens in, `visual` or `source`. |
| `assets` | `true` | `false` when the application loads the script and the stylesheet itself. |

The button names are `blockType`, `bold`, `italic`, `underline`, `strike`, `highlight`, `superscript`, `subscript`, `code`, `link`, `image`, `bulletList`, `orderedList`, `taskList`, `quote`, `codeBlock`, `note`, `table`, `rule`, `undo`, and `redo`. Leaving a button out does not forbid the markup: a user can still type it.

The editor follows `Carve.urlPolicy` from your [configuration](configuration.md) and does not load links or images the policy denies.

## Content Security Policy

CakePHP adds the nonces of its CSP middleware to the script and the stylesheet. The editor reuses the nonce of the stylesheet for the styles it adds, so it needs no `unsafe-inline`.

## Change the look

Override the custom properties after the plugin's stylesheet:

```css
.carve-editor {
  --carve-editor-accent: #b5179e;
  --carve-editor-height: 24rem;
}
```

The others are `--carve-editor-border`, `--carve-editor-background`, `--carve-editor-bar`, `--carve-editor-text`, and `--carve-editor-active`.

## Use it from JavaScript

Fields in the page mount by themselves. For a form that is added later, call `mountAll()` with its container:

```js
const [editor] = window.CarveEditor.mountAll(document.querySelector('#dialog'))

editor.flush() // Write a pending edit to the textarea now.
editor.destroy() // Remove the editor and keep the textarea.
```

The editor writes an edit to the textarea after a short pause, when the focus leaves it, and when the form is submitted. Each write fires `input` and `change` on the textarea. Call `flush()` before you read the value in a script of your own.
