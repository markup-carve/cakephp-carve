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
