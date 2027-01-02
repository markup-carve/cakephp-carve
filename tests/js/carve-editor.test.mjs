/** The editor as a form field: what reaches the textarea, and when. */
import test from 'node:test';
import assert from 'node:assert/strict';
import { Window } from 'happy-dom';

const win = new Window({ url: 'http://localhost/' });
globalThis.window = win;
globalThis.document = win.document;
for (const key of ['DOMParser', 'Node', 'Element', 'HTMLElement', 'Event', 'KeyboardEvent', 'getComputedStyle', 'MutationObserver', 'requestAnimationFrame', 'cancelAnimationFrame', 'innerHeight', 'innerWidth']) {
  globalThis[key] ??= win[key];
}
globalThis.Event = win.Event;

const { mount, mountAll } = await import('../../assets/carve-editor.js');

const wait = ms => new Promise(resolve => setTimeout(resolve, ms));

function field(source, attributes = '') {
  document.body.innerHTML = `<form><label for="body">Body</label><textarea id="body" name="body" data-carve-editor="{}" ${attributes}></textarea><button>Save</button></form>`;
  const textarea = document.querySelector('textarea');
  textarea.defaultValue = source;
  textarea.value = source;
  return textarea;
}

test('text nobody edited stays exactly as it was', () => {
  const source = '# A\n\n* one\n* two\n\n\n{.box}\n::: note "T"\n- [?] maybe\n:::\n';
  const textarea = field(source);
  const control = mount(textarea);
  control.setMode('source');
  control.setMode('visual');
  textarea.form.dispatchEvent(new Event('submit'));
  assert.equal(textarea.value, source);
});

test('an edit is in the textarea after a pause, and at once on submit', async () => {
  const textarea = field('Some text.\n');
  const control = mount(textarea);
  let inputs = 0;
  textarea.addEventListener('input', () => inputs++);
  control.editor.chain().selectAll().toggleBold().run();
  assert.equal(textarea.value, 'Some text.\n');
  await wait(250);
  assert.equal(textarea.value, '*Some text.*\n');
  assert.equal(inputs, 1);
  control.editor.chain().selectAll().toggleBold().toggleItalic().run();
  textarea.form.dispatchEvent(new Event('submit'));
  assert.equal(textarea.value, '/Some text./\n');
});

test('the editor adds no form field of its own', () => {
  const textarea = field('See [x](https://example.org).\n');
  const control = mount(textarea);
  control.editor.commands.setTextSelection(6);
  document.querySelector('[data-action="link"]').click();
  assert.equal(document.querySelectorAll('.carve-editor-panel input').length, 1);
  assert.deepEqual([...document.querySelectorAll('[name]')], [textarea]);
  assert.ok([...document.querySelectorAll('.carve-editor button')].every(button => button.type === 'button'));
});

test('the link panel sets and removes a link', () => {
  const textarea = field('Carve\n');
  const control = mount(textarea);
  control.editor.commands.selectAll();
  document.querySelector('[data-action="link"]').click();
  const input = document.querySelector('.carve-editor-panel input');
  input.value = 'https://example.org';
  input.dispatchEvent(new KeyboardEvent('keydown', { key: 'Enter', bubbles: true, cancelable: true }));
  control.flush();
  assert.equal(textarea.value, '[Carve](https://example.org)\n');
  control.editor.commands.setTextSelection(3);
  document.querySelector('[data-action="link"]').click();
  [...document.querySelectorAll('.carve-editor-panel button')].find(button => button.textContent === 'Remove').click();
  control.flush();
  assert.equal(textarea.value, 'Carve\n');
});

test('source edits reach the visual view, and undo does not bring back the old text', () => {
  const textarea = field('Old.\n');
  const control = mount(textarea);
  control.setMode('source');
  assert.equal(textarea.hidden, false);
  textarea.value = '= New\n';
  control.setMode('visual');
  assert.equal(control.editor.getText(), 'New');
  control.editor.commands.undo();
  assert.equal(control.editor.getText(), 'New');
});

test('a form reset restores the loaded text', async () => {
  const textarea = field('Loaded.\n');
  const control = mount(textarea);
  control.editor.commands.insertContent('x');
  textarea.form.reset();
  await wait(10);
  assert.equal(textarea.value, 'Loaded.\n');
  assert.equal(control.editor.getText(), 'Loaded.');
});

test('a read-only field cannot be edited', () => {
  const control = mount(field('Text.\n', 'readonly'));
  assert.equal(control.editor.isEditable, false);
  assert.equal(document.querySelector('.carve-editor-toolbar').hidden, true);
});

test('a toolbar lists only the chosen buttons, and labels are replaced by key', () => {
  const textarea = field('Text.\n');
  textarea.dataset.carveEditor = JSON.stringify({ toolbar: ['bold', '|', 'link'], labels: { bold: 'Fett' } });
  assert.equal(mountAll().length, 1);
  const buttons = [...document.querySelectorAll('.carve-editor-toolbar > :not(.is-context) button')];
  assert.deepEqual(buttons.map(button => button.getAttribute('aria-label')), ['Fett', 'Link']);
});

test('broken options leave a plain textarea', () => {
  const textarea = field('Text.\n');
  textarea.dataset.carveEditor = '{';
  const { error } = console;
  console.error = () => {};
  assert.deepEqual(mountAll(), []);
  console.error = error;
  assert.equal(textarea.hidden, false);
  assert.equal(document.querySelector('.carve-editor'), null);
});

test('destroy gives the textarea back', () => {
  const textarea = field('Text.\n');
  const control = mount(textarea);
  control.editor.chain().selectAll().toggleBold().run();
  control.destroy();
  assert.equal(textarea.value, '*Text.*\n');
  assert.equal(textarea.parentNode, document.querySelector('form'));
  assert.equal(document.querySelector('.carve-editor'), null);
});

test('a cleared field is empty, so a required one is missing', () => {
  const textarea = field('Text.\n', 'required');
  const control = mount(textarea);
  control.editor.chain().selectAll().deleteSelection().run();
  control.flush();
  assert.equal(textarea.value, '');
});

test('the URL policy holds for what the user adds', () => {
  const textarea = field('Text.\n');
  const control = mount(textarea, { urlPolicy: { allow: ['https'] } });
  const add = address => {
    document.querySelector('[data-action="image"]').click();
    const input = document.querySelector('.carve-editor-panel input');
    input.value = address;
    input.dispatchEvent(new KeyboardEvent('keydown', { key: 'Enter', bubbles: true, cancelable: true }));
  };
  add('http://example.org/a.png');
  assert.equal(document.querySelector('.carve-editor-notice').textContent, 'This address is not allowed.');
  assert.equal(document.querySelector('.carve-editor-content img[src]'), null);
  control.editor.commands.setImage({ src: 'http://example.org/a.png' });
  assert.equal(document.querySelector('.carve-editor-content img:not(.ProseMirror-separator)').getAttribute('src'), 'data:,');
  control.editor.commands.undo();
  control.editor.commands.selectAll();
  assert.equal(control.editor.commands.setLink({ href: 'http://example.org' }), false);
  assert.equal(control.editor.commands.setLink({ href: 'https://example.org' }), true);
});

test('a field that fails leaves its neighbor alone', () => {
  document.body.innerHTML = '<form><textarea name="a" data-carve-editor="{}">A</textarea><textarea name="b" data-carve-editor="{">B</textarea></form>';
  const { error } = console;
  console.error = () => {};
  assert.equal(mountAll().length, 1);
  console.error = error;
  assert.deepEqual([...document.querySelectorAll('textarea')].map(({ name, hidden }) => [name, hidden]), [['a', true], ['b', false]]);
  assert.equal(document.querySelectorAll('.carve-editor').length, 1);
});

test('source the editor cannot load is not replaced by the old document', () => {
  const textarea = field('Old.\n');
  const control = mount(textarea);
  control.setMode('source');
  textarea.value = 'New.\n';
  const { error } = console;
  console.error = () => {};
  const { commandManager } = control.editor;
  Object.defineProperty(control.editor, 'commands', { configurable: true, value: { ...commandManager.commands, setCarveContent: () => { throw new Error('no'); } } });
  control.setMode('visual');
  control.setMode('visual');
  assert.equal(textarea.hidden, false);
  delete control.editor.commands;
  console.error = error;
  control.setMode('visual');
  assert.equal(control.editor.getText(), 'New.');
});

test('length limits hold for visual edits', () => {
  const textarea = field('One.\n', 'maxlength="8"');
  const control = mount(textarea);
  control.editor.commands.insertContent('12345678');
  textarea.form.dispatchEvent(new Event('click', { bubbles: true }));
  assert.equal(textarea.checkValidity(), false);
  control.editor.commands.undo();
  control.flush();
  assert.equal(textarea.checkValidity(), true);
});

test('a field locked later cannot be edited, and can be unlocked', async () => {
  const textarea = field('Text.\n');
  const control = mount(textarea);
  textarea.readOnly = true;
  await wait(20);
  assert.equal(control.editor.isEditable, false);
  assert.equal(document.querySelector('.carve-editor-toolbar').hidden, true);
  textarea.readOnly = false;
  await wait(20);
  assert.equal(control.editor.isEditable, true);
});

test('a canceled reset keeps the edit', async () => {
  const textarea = field('Text.\n');
  const control = mount(textarea);
  textarea.form.addEventListener('reset', event => event.preventDefault());
  control.editor.chain().selectAll().toggleBold().run();
  textarea.form.dispatchEvent(new Event('reset', { cancelable: true }));
  await wait(10);
  control.flush();
  assert.equal(textarea.value, '*Text.*\n');
});

test('an empty structure is not an empty field', () => {
  const textarea = field('');
  const control = mount(textarea);
  control.editor.commands.insertTable({ rows: 2, cols: 2, withHeaderRow: true });
  control.flush();
  assert.match(textarea.value, /^\|=/);
});

test('links without an allowed or known address load and stay as they are', () => {
  for (const source of ['[a](http://example.org)\n', '[b][unresolved]\n']) {
    const textarea = field(source);
    const control = mount(textarea, { urlPolicy: { allow: ['https'] } });
    assert.equal(document.querySelector('.carve-editor-content [href^="http:"]'), null);
    control.editor.commands.insertContentAt(control.editor.state.doc.content.size - 1, ' x');
    control.flush();
    assert.equal(textarea.value, source.replace('\n', ' x\n'));
  }
});

test('a reset that cannot load does not bring back the pending edit', async () => {
  const textarea = field('Loaded.\n');
  const control = mount(textarea);
  control.editor.chain().selectAll().toggleBold().run();
  const { commands } = control.editor.commandManager;
  Object.defineProperty(control.editor, 'commands', { configurable: true, value: { ...commands, setCarveContent: () => { throw new Error('no'); } } });
  const { error } = console;
  console.error = () => {};
  textarea.form.reset();
  await wait(200);
  assert.equal(textarea.value, 'Loaded.\n');
  assert.equal(textarea.hidden, false);
  control.setMode('visual');
  assert.equal(textarea.hidden, false);
  delete control.editor.commands;
  console.error = error;
  control.setMode('visual');
  assert.equal(control.editor.getText(), 'Loaded.');
  control.editor.commands.insertContent('x');
  control.flush();
  assert.equal(textarea.value.includes('*'), false);
});

test('the length error goes away with the text, and the application keeps its own', () => {
  const long = () => {
    const textarea = field('One.\n', 'maxlength="8"');
    const control = mount(textarea);
    control.editor.commands.insertContent('12345678');
    control.flush();
    assert.equal(textarea.validity.customError, true);
    return [textarea, control];
  };
  let [textarea, control] = long();
  control.setMode('source');
  textarea.value = 'Short\n';
  textarea.dispatchEvent(new Event('input', { bubbles: true }));
  assert.equal(textarea.checkValidity(), true);

  [textarea, control] = long();
  control.destroy();
  assert.equal(textarea.validity.customError, false);

  [textarea, control] = long();
  textarea.addEventListener('change', () => textarea.setCustomValidity('Mine'));
  control.editor.commands.undo();
  control.flush();
  assert.equal(textarea.validationMessage, 'Mine');
});

test('a length error survives a lock and goes away afterwards', async () => {
  const textarea = field('One.\n', 'maxlength="8"');
  // Browsers show no message for a field that is barred from validation.
  const message = Object.getOwnPropertyDescriptor(Object.getPrototypeOf(textarea), 'validationMessage');
  Object.defineProperty(textarea, 'validationMessage', { get() { return this.readOnly ? '' : message.get.call(this); } });
  Object.defineProperty(textarea, 'willValidate', { get() { return !this.readOnly; } });
  const control = mount(textarea);
  control.editor.commands.insertContent('12345678');
  control.flush();
  textarea.readOnly = true;
  await wait(20);
  textarea.form.dispatchEvent(new Event('click', { bubbles: true }));
  textarea.readOnly = false;
  await wait(20);
  assert.equal(textarea.validity.customError, true);
  control.editor.commands.undo();
  control.flush();
  assert.equal(textarea.validity.customError, false);

  control.editor.commands.redo();
  control.flush();
  textarea.setCustomValidity('Mine');
  textarea.readOnly = true;
  await wait(20);
  textarea.readOnly = false;
  await wait(20);
  assert.equal(textarea.validationMessage, 'Mine');
});
