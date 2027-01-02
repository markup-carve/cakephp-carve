/** Find and replace, counts, drafts, uploads and the menu triggers. */
import test from 'node:test';
import assert from 'node:assert/strict';
import { Window } from 'happy-dom';

const win = new Window({ url: 'http://localhost/articles/edit' });
globalThis.window = win;
globalThis.document = win.document;
for (const key of ['DOMParser', 'Node', 'Element', 'HTMLElement', 'KeyboardEvent', 'getComputedStyle', 'MutationObserver', 'requestAnimationFrame', 'cancelAnimationFrame', 'innerHeight', 'innerWidth']) {
  globalThis[key] ??= win[key];
}
globalThis.Event = win.Event;

const { mount } = await import('../../assets/carve-editor.js');
const { countText } = await import('../../assets/count.js');
const { findState } = await import('../../assets/find.js');
const { suggestionAt } = await import('../../assets/suggest.js');
const { CellSelection } = await import('@tiptap/pm/tables');

const wait = ms => new Promise(resolve => setTimeout(resolve, ms));

function open(source, options = {}) {
  document.body.innerHTML = '<form><input type="hidden" name="_csrfToken" value="t0k"><textarea name="body"></textarea></form>';
  const textarea = document.querySelector('textarea');
  textarea.defaultValue = source;
  textarea.value = source;
  return mount(textarea, options);
}

test('find sees text across marks, and replacing keeps them', () => {
  const control = open('A {*ca*}rve and Carve, (c).\n');
  control.editor.commands.setFind('carve');
  assert.equal(findState(control.editor).matches.length, 2);
  control.editor.commands.replaceAllMatches('text');
  control.flush();
  assert.equal(control.textarea.value, 'A *text* and text, (c).\n');
  control.editor.commands.setFind('(c).');
  control.editor.commands.replaceMatch('');
  control.flush();
  assert.equal(control.textarea.value, 'A *text* and text,\n');
  control.editor.commands.undo();
  control.editor.commands.undo();
  control.flush();
  assert.equal(control.textarea.value, 'A {*ca*}rve and Carve, (c).\n');
});

test('match case, and a replacement that contains the query', () => {
  const control = open('Aa a\n');
  control.editor.commands.setFind('a', true);
  control.editor.commands.replaceAllMatches('aa');
  control.flush();
  assert.equal(control.textarea.value, 'Aaa aa\n');
});

test('words and characters', () => {
  assert.deepEqual(countText('Größe: 3 Äpfel\nEnde 👍'), { words: 4, characters: 20 });
  open('One *two*.\n\n- three\n', { count: true });
  assert.equal(document.querySelector('.carve-editor-count').textContent, 'Words: 3 · Characters: 13');
});

test('a draft is offered, restored, and dropped once the page shows it', () => {
  let control = open('Saved.\n', { draft: 'a' });
  control.editor.commands.setTextSelection(6);
  control.editor.commands.insertContent(' More');
  control.flush();
  const draft = control.textarea.value;
  assert.notEqual(draft, 'Saved.\n');
  control.destroy();

  control = open('Saved.\n', { draft: 'a' });
  const offer = document.querySelector('.carve-editor-draft');
  assert.equal(offer.hidden, false);
  offer.querySelector('button').click();
  assert.equal(control.textarea.value, draft);
  assert.equal(offer.hidden, true);
  control.destroy();

  control = open(draft, { draft: 'a' });
  assert.equal(document.querySelector('.carve-editor-draft').hidden, true);
  assert.equal(window.localStorage.getItem('carve-editor:a'), null);
});

test('typing does not overwrite an older draft before the user decides', () => {
  window.localStorage.setItem('carve-editor:b', JSON.stringify({ source: 'Old draft\n', time: Date.now() }));
  const control = open('Saved.\n', { draft: 'b' });
  control.editor.commands.insertContent('x');
  control.flush();
  assert.match(window.localStorage.getItem('carve-editor:b'), /Old draft/);
});

test('an upload goes where it was dropped, also when text changed before it', async () => {
  let finish;
  const calls = [];
  globalThis.fetch = (url, init) => {
    calls.push([url, init.headers['X-CSRF-Token'], init.body.get('file').name]);
    return new Promise(resolve => { finish = resolve; });
  };
  const control = open('One.\n\nTwo.\n', { uploadUrl: '/upload' });
  control.editor.commands.uploadImages([new File(['x'], 'my cat.png', { type: 'image/png' })], 5);
  await wait(5);
  assert.deepEqual(calls, [['/upload', 't0k', 'my cat.png']]);
  control.editor.commands.insertContentAt(1, 'Zero. ');
  const submit = new Event('submit', { cancelable: true });
  control.textarea.form.dispatchEvent(submit);
  assert.equal(submit.defaultPrevented, true);
  finish({ ok: true, json: async () => ({ url: '/files/cat.png' }) });
  await wait(5);
  control.flush();
  assert.equal(control.textarea.value, 'Zero. One.![my cat](/files/cat.png)\n\nTwo.\n');
});

test('a failed upload names the reason and leaves the text alone', async () => {
  globalThis.fetch = async () => ({ ok: false, json: async () => ({ message: 'Too large.' }) });
  const control = open('One.\n', { uploadUrl: '/upload' });
  control.editor.commands.uploadImages([new File(['x'], 'a.png', { type: 'image/png' })]);
  await wait(5);
  assert.equal(document.querySelector('.carve-editor-notice').textContent, 'Upload failed: a.png. Too large.');
  assert.equal(document.querySelector('.carve-editor-pending'), null);
  control.flush();
  assert.equal(control.textarea.value, 'One.\n');
});

test('where the menus open', () => {
  const at = (source, position, triggers = ['/', '@', '#']) => {
    const { editor } = open(source);
    editor.commands.setTextSelection(position);
    return suggestionAt(editor.state, triggers);
  };
  const { editor } = open('');
  editor.commands.insertContent('/hea');
  assert.deepEqual(suggestionAt(editor.state, ['/']), { trigger: '/', query: 'hea', from: 1 });
  editor.commands.insertContent('/');
  assert.equal(suggestionAt(editor.state, ['/']), null);
  editor.commands.setContent('<p>Ask @jo</p>');
  editor.commands.setTextSelection(8);
  assert.deepEqual(suggestionAt(editor.state, ['@']), { trigger: '@', query: 'jo', from: 5 });
  assert.equal(suggestionAt(editor.state, ['/', '#']), null);
  editor.commands.setContent('<p>me@example</p>');
  editor.commands.setTextSelection(11);
  assert.equal(suggestionAt(editor.state, ['@']), null);
  assert.equal(at('`@jo`\n', 4), null);
  assert.equal(at('```\n/x\n```\n', 3), null);
});

test('cells merge in one direction only, with their texts on one line', () => {
  const merge = (from, to) => {
    const control = open('|= F |= S |\n| a | *b* |\n| | d |\n');
    const { editor } = control;
    const cells = [];
    editor.state.doc.descendants((node, pos) => { if (/^table(Cell|Header)$/.test(node.type.name)) cells.push(pos); });
    editor.view.dispatch(editor.state.tr.setSelection(CellSelection.create(editor.state.doc, cells[from], cells[to])));
    const button = document.querySelector('[data-action="mergeCells"]');
    const before = editor.state.doc;
    button.click();
    if (editor.state.doc.eq(before)) return document.querySelector('.carve-editor-notice').textContent;
    control.flush();
    const merged = control.textarea.value;
    document.querySelector('[data-action="splitCell"]').click();
    control.flush();
    return [merged, control.textarea.value];
  };
  assert.equal(merge(2, 5), 'Carve cannot store these cells as one.');
  assert.deepEqual(merge(2, 3), ['|= F |= S |\n| a *b* | < |\n| | d |\n', '|= F |= S |\n| a *b* | |\n| | d |\n']);
  assert.deepEqual(merge(3, 5), ['|= F |= S |\n| a | *b* d |\n| | ^ |\n', '|= F |= S |\n| a | *b* d |\n| | |\n']);
});

const grid = (source, from, to) => {
  const { editor } = open(source);
  const cells = [];
  editor.state.doc.descendants((node, pos) => { if (/^table(Cell|Header)$/.test(node.type.name)) cells.push(pos); });
  editor.view.dispatch(editor.state.tr.setSelection(CellSelection.create(editor.state.doc, cells[from], cells[to])));
  const before = editor.state.doc;
  document.querySelector('[data-action="mergeCells"]').click();
  return editor.state.doc.eq(before);
};

test('cells do not merge through a wider cell, or from the head into the body', () => {
  assert.equal(grid('| a | b | c |\n| d | < | e |\n| f | g | h |\n', 0, 5), true);
  assert.equal(grid('|= F |= S |\n| a | b |\n', 0, 2), true);
  assert.equal(grid('|= F |= S |\n| a | b |\n| c | d |\n', 2, 4), false);
  assert.equal(grid('{header-rows=2}\n|= F |= S |\n| a |= b |\n| c | d |\n', 1, 3), false);
  assert.equal(grid('{header-rows=2}\n|= F |= S |\n| a |= b |\n| c | d |\n', 3, 5), true);
});

const png = name => new File(['x'], name, { type: 'image/png' });

function uploads(source) {
  const answers = {};
  globalThis.fetch = (url, init) => new Promise(resolve => {
    const { name } = init.body.get('file');
    answers[name] = () => resolve({ ok: true, json: async () => ({ url: `/${name}` }) });
  });
  return [open(source, { uploadUrl: '/upload' }), answers];
}

test('images of one batch keep the order of the files, and the cursor stays', async () => {
  const [control, answers] = uploads('One.\n\nTwo.\n');
  control.editor.commands.setTextSelection(8);
  control.editor.commands.uploadImages([png('a.png'), png('b.png')], 5);
  await wait(5);
  answers['b.png']();
  await wait(5);
  answers['a.png']();
  await wait(5);
  control.editor.commands.insertContent('x');
  control.flush();
  assert.equal(control.textarea.value, 'One.![a](/a.png)![b](/b.png)\n\nTxwo.\n');
});

test('the source view waits for an upload', async () => {
  const [control, answers] = uploads('One.\n');
  control.editor.commands.uploadImages([png('a.png')]);
  control.setMode('source');
  assert.equal(control.textarea.hidden, true);
  await wait(5);
  control.setMode('source');
  assert.equal(control.textarea.hidden, true);
  answers['a.png']();
  await wait(5);
  control.setMode('source');
  assert.equal(control.textarea.hidden, false);
  assert.match(control.textarea.value, /a\.png/);
});

test('discarding an old draft keeps what was typed meanwhile', () => {
  window.localStorage.setItem('carve-editor:c', JSON.stringify({ source: 'Old draft\n', time: Date.now() }));
  const control = open('Saved.\n', { draft: 'c' });
  control.editor.commands.insertContentAt(1, 'New ');
  document.querySelectorAll('.carve-editor-draft button')[1].click();
  assert.equal(JSON.parse(window.localStorage.getItem('carve-editor:c')).source, 'New Saved.\n');
});

test('a draft cannot be restored into a locked field', async () => {
  window.localStorage.setItem('carve-editor:d', JSON.stringify({ source: 'Old draft\n', time: Date.now() }));
  const control = open('Saved.\n', { draft: 'd' });
  control.textarea.readOnly = true;
  await wait(20);
  document.querySelector('.carve-editor-draft button').click();
  assert.equal(control.textarea.value, 'Saved.\n');
});

test('the match count follows the document', () => {
  const control = open('a b a\n');
  document.querySelector('[data-action="find"]').click();
  const query = document.querySelector('.carve-editor-panel input');
  query.value = 'a';
  query.dispatchEvent(new Event('input'));
  const output = document.querySelector('.carve-editor-panel output');
  assert.match(output.textContent, /\/ 2$/);
  control.editor.commands.insertContentAt(1, 'a ');
  assert.match(output.textContent, /\/ 3$/);
});

test('a reset that cannot load shows the source and drops the running upload', async () => {
  const [control, answers] = uploads('One.\n');
  control.editor.commands.insertContentAt(1, 'Edit ');
  control.editor.commands.uploadImages([png('a.png')]);
  await wait(5);
  const { commands } = control.editor.commandManager;
  Object.defineProperty(control.editor, 'commands', { configurable: true, value: { ...commands, setCarveContent: () => { throw new Error('no'); } } });
  const { error } = console;
  console.error = () => {};
  control.textarea.form.reset();
  await wait(10);
  console.error = error;
  delete control.editor.commands;
  assert.equal(control.textarea.hidden, false);
  answers['a.png']();
  await wait(200);
  assert.equal(control.textarea.value, 'One.\n');
});

test('a reload in the same turn leaves no upload behind', async () => {
  const [control, answers] = uploads('Old.\n');
  const files = [png('a.png')];
  control.editor.commands.uploadImages(files);
  files.length = 0;
  assert.equal(control.editor.storage.carveUpload.pending, 1);
  control.textarea.value = 'New.\n';
  control.reload();
  assert.equal(control.editor.storage.carveUpload.pending, 0);
  await wait(5);
  assert.deepEqual(answers, {});
  control.flush();
  assert.equal(control.textarea.value, 'New.\n');
});

test('a dropped upload does not block saving or report an error', async () => {
  let fail;
  globalThis.fetch = () => new Promise((resolve, reject) => { fail = reject; });
  const control = open('Old.\n', { uploadUrl: '/upload' });
  control.editor.commands.uploadImages([png('a.png')]);
  await wait(5);
  control.reload();
  const submit = new Event('submit', { cancelable: true });
  control.textarea.form.dispatchEvent(submit);
  assert.equal(submit.defaultPrevented, false);
  fail(new Error('late'));
  await wait(5);
  assert.equal(document.querySelector('.carve-editor-notice').textContent, '');
});
