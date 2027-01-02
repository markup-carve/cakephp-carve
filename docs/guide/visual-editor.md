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
| `slashMenu` | `true` | `/` in an empty paragraph offers headings, lists, tables, and the other blocks of the toolbar. |
| `count` | `false` | Shows the number of words and characters. |
| `draft` | `false` | Keeps unsaved text in the browser, see [drafts](#drafts). |
| `uploadUrl` | `null` | Your action for [image uploads](#image-uploads). |
| `mentionUrl`, `tagUrl` | `null` | Your actions for [suggestions](#mentions-and-tags) behind `@` and `#`. |
| `assets` | `true` | `false` when the application loads the script and the stylesheet itself. |

The button names are `blockType`, `bold`, `italic`, `underline`, `strike`, `highlight`, `superscript`, `subscript`, `code`, `link`, `image`, `bulletList`, `orderedList`, `taskList`, `quote`, `codeBlock`, `note`, `table`, `rule`, `find`, `undo`, and `redo`. Leaving a button out does not forbid the markup: a user can still type it.

The editor follows `Carve.urlPolicy` from your [configuration](configuration.md) and does not load links or images the policy denies.

`Ctrl+F` (`Cmd+F` on a Mac) in the editor opens find and replace for the field.

In a table, selected cells can be merged within one row or one column. Carve has no spelling for a cell that covers rows and columns at once, or for one that reaches from the head into the body. The editor then says so and leaves the cells alone.

## Image uploads

With `uploadUrl`, a user can choose, paste, or drop images. Each one is sent as a `POST` request with the field `file` and the CSRF token of the form. Your action stores it and answers with its address:

```php
public function upload(): Response
{
    $this->request->allowMethod('post');
    $file = $this->request->getUploadedFile('file');
    $types = ['image/png' => 'png', 'image/jpeg' => 'jpg', 'image/webp' => 'webp'];
    $type = $file instanceof UploadedFileInterface && $file->getError() === UPLOAD_ERR_OK
        ? (new finfo(FILEINFO_MIME_TYPE))->buffer((string)$file->getStream())
        : null;
    if (!isset($types[$type]) || $file->getSize() > 5_000_000) {
        return $this->response->withStatus(422)->withType('json')
            ->withStringBody(json_encode(['message' => __('Choose an image of up to 5 MB.')]));
    }

    $name = Text::uuid() . '.' . $types[$type];
    $file->moveTo(WWW_ROOT . 'files' . DS . $name);

    return $this->response->withType('json')
        ->withStringBody(json_encode(['url' => '/files/' . $name]));
}
```

```php
<?= $this->CarveEditor->control('body', ['editor' => ['uploadUrl' => ['action' => 'upload']]]) ?>
```

An optional `alt` in the answer becomes the description of the image; otherwise the editor uses the file name. With an error status, the user sees `message`. If the controller uses the `FormProtection` component, add the action to its `unlockedActions`. Decide in this action who may upload: the editor does not.

## Mentions and tags

`mentionUrl` and `tagUrl` get what the user typed behind `@` or `#` in the query parameter `q`. Answer with a JSON list of names, or of objects with a `name` for the source and a `label` for the menu:

```json
[
  { "name": "ada", "label": "Ada Lovelace" },
  { "name": "alan", "label": "Alan Turing" }
]
```

Choosing the first entry writes `@ada`. Letters outside ASCII cannot be part of a Carve mention or tag, so use a name without them. The `social` [option](rendering-and-options.md) turns mentions and tags into links.

## Drafts

With `draft`, the editor keeps unsaved text in the browser's local storage. When the user comes back and the page shows a different text, the editor offers to restore or discard the draft. A draft is removed once the page shows the same text, or after seven days.

`true` names the draft after the URL and the field. Pass a name of your own when several URLs edit the same record, or to keep the drafts of different users apart:

```php
'draft' => 'article-' . $article->id . '-' . $userId,
```

Other people who use the same browser profile can read a draft. Leave the option off for confidential text.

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
