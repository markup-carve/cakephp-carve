/**
 * Visual editor for a textarea that holds Carve source.
 *
 * The textarea stays the form field: an edit writes Carve into it, and text nobody edited is
 * submitted exactly as it was loaded. Nothing in here may carry a `name`, or it would be submitted
 * and CakePHP's form protection would reject the request.
 */
import { Editor } from '@tiptap/core';
import { EditorState } from '@tiptap/pm/state';
import { AST_VERSION, CarveWriteError, isUrlAllowed, parse, parseWithLayout, treesEqual, write, writeWithDiagnostics } from '@markup-carve/carve';
import { CarveKit, carveToProseMirror, proseMirrorToTree, serializeToCarve } from '@markup-carve/carve-grammars/tiptap';
import { countText } from './count.js';
import { draftStore } from './draft.js';
import { CarveFind } from './find.js';
import { CarveSuggest } from './suggest.js';
import { CarveUpload, sendFile } from './upload.js';
import { blockCommands, createToolbar } from './toolbar.js';
import { resolveLabels } from './labels.js';

const engine = { AST_VERSION, parse, parseWithLayout, treesEqual, write };
const WRITE_DELAY = 150;
const mounted = new WeakMap();
const roots = new WeakMap();
let count = 0;

/** Carve source for the editor's document; `losses` takes what the source could not hold. */
function toCarve(editor, source, losses) {
  const json = editor.getJSON();
  try {
    const written = serializeToCarve(json, { engine, source });
    // The writer ends an empty document with a line feed, which a required field would take for an answer.
    return written === source || written.trim() ? written : '';
  } catch (error) {
    if (!(error instanceof CarveWriteError)) throw error;
    const written = writeWithDiagnostics(proseMirrorToTree(json));
    losses.push(...written.diagnostics);
    return written.source;
  }
}

function readOptions(textarea) {
  const json = textarea.dataset.carveEditor;
  return json ? JSON.parse(json) : {};
}

/** Ask the application for names: a JSON list of strings or of `{ name, label }`. */
async function lookUp(address, query) {
  const url = new URL(address, document.baseURI);
  url.searchParams.set('q', query);
  const response = await fetch(url, { credentials: 'same-origin', headers: { Accept: 'application/json' } });
  if (!response.ok) throw new Error(`${response.status} ${url.pathname}`);
  const answer = await response.json();
  return answer.map(entry => typeof entry === 'string' ? { name: entry } : entry);
}

/**
 * Put the editor in front of a textarea.
 *
 * @param {HTMLTextAreaElement} textarea
 * @param {object} [options]
 * @param {string[]} [options.toolbar]
 * @param {Record<string, string>} [options.labels]
 * @param {'visual' | 'source'} [options.mode]
 * @param {object} [options.urlPolicy]
 * @param {boolean} [options.slashMenu] Default true.
 * @param {boolean} [options.count] Show words and characters.
 * @param {string} [options.draft] Keep unsaved text in this browser under this name.
 * @param {string} [options.uploadUrl]
 * @param {string} [options.mentionUrl]
 * @param {string} [options.tagUrl]
 */
export function mount(textarea, options = readOptions(textarea)) {
  if (mounted.has(textarea)) return mounted.get(textarea);

  const labels = resolveLabels(options.labels);
  const id = `carve-editor-${++count}`;
  const load = source => carveToProseMirror(source, { engine, ...(options.urlPolicy && { urlPolicy: options.urlPolicy }) });
  const allowed = url => isUrlAllowed(url, options.urlPolicy);
  const locked = () => textarea.matches(':disabled') || textarea.readOnly;
  const abort = new AbortController();
  const on = (target, type, listener, capture = false) => target.addEventListener(type, listener, { signal: abort.signal, capture });

  const root = document.createElement('div');
  root.className = 'carve-editor';
  const tabs = document.createElement('div');
  tabs.className = 'carve-editor-tabs';
  tabs.setAttribute('role', 'group');
  tabs.setAttribute('aria-label', labels.mode);
  const modeButtons = Object.fromEntries(['visual', 'source'].map(mode => {
    const button = document.createElement('button');
    button.type = 'button';
    button.textContent = labels[mode];
    button.dataset.mode = mode;
    on(button, 'click', () => setMode(mode, true));
    tabs.append(button);
    return [mode, button];
  }));
  const surface = document.createElement('div');
  surface.className = 'carve-editor-surface';
  const notice = document.createElement('p');
  notice.className = 'carve-editor-notice';
  notice.id = `${id}-notice`;
  notice.setAttribute('role', 'status');
  const counter = document.createElement('p');
  counter.className = 'carve-editor-count';
  counter.hidden = !options.count;
  const offer = document.createElement('div');
  offer.className = 'carve-editor-draft';
  offer.setAttribute('role', 'status');
  offer.hidden = true;
  textarea.before(root);
  roots.set(textarea, root);

  const fieldLabels = [...textarea.labels ?? []];
  fieldLabels.forEach((label, index) => { label.id ||= `${id}-label-${index}`; });
  const name = fieldLabels.length
    ? { 'aria-labelledby': fieldLabels.map(label => label.id).join(' ') }
    : { 'aria-label': textarea.getAttribute('aria-label') ?? labels.editor };
  const describedBy = [textarea.getAttribute('aria-describedby'), notice.id].filter(Boolean).join(' ');

  let loaded = textarea.value;
  let current = loaded;
  let mode = null;
  let timer = null;
  let noticeTimer = null;
  let lengthError = '';

  const names = (trigger, address) => async query => (await lookUp(address, query)).map(({ name: target, label }) => ({
    label: label ?? target,
    detail: label && label !== target ? trigger + target : '',
    run: (view, range) => {
      const source = trigger + target;
      const { content } = load(source).content?.[0] ?? {};
      view.chain().focus().insertContentAt(range, [...content ?? [{ type: 'text', text: source }], { type: 'text', text: ' ' }]).run();
    },
  }));
  const sources = {
    ...(options.slashMenu !== false && { '/': query => blockCommands(toolbar, query) }),
    ...(options.mentionUrl && { '@': names('@', options.mentionUrl) }),
    ...(options.tagUrl && { '#': names('#', options.tagUrl) }),
  };

  /** A table as it is after saving and loading, or null when Carve cannot store it. */
  const reread = table => {
    try {
      return load(serializeToCarve({ type: 'doc', content: [table] }, { engine })).content.find(node => node.type === 'table') ?? null;
    } catch {
      return null;
    }
  };

  const editor = new Editor({
    element: surface,
    // A trailing paragraph would be an edit nobody made.
    extensions: [
      CarveKit.configure({
        starterKit: { trailingNode: false },
        link: { openOnClick: false, isAllowedUri: (url, { defaultValidate }) => allowed(url ?? '') && defaultValidate(url) },
        // An empty data URL: the browser must not request a denied image. The document keeps its address.
        image: { resolveSrc: src => allowed(src) ? src : 'data:,' },
      }),
      CarveFind.configure({ open: () => toolbar.open('find') }),
      CarveSuggest.configure({ sources, root, id: `${id}-suggest`, label: labels.suggestions }),
      CarveUpload.configure({
        send: options.uploadUrl && (async file => {
          const answer = await sendFile(options.uploadUrl, file, textarea.form);
          if (!allowed(answer.url)) throw new Error(labels.denied);
          return answer;
        }),
        pendingLabel: labels.uploading,
        onError: (file, error) => say(`${labels.uploadFailed} ${file.name}. ${error.message}`.trim()),
      }),
    ],
    content: load(loaded),
    editable: !locked(),
    injectNonce: document.querySelector('link[href*="carve-editor"]')?.nonce || undefined,
    editorProps: {
      attributes: {
        class: 'carve-editor-content',
        role: 'textbox',
        'aria-multiline': 'true',
        'aria-describedby': describedBy,
        ...(textarea.required && { 'aria-required': 'true' }),
        ...(textarea.getAttribute('aria-invalid') && { 'aria-invalid': textarea.getAttribute('aria-invalid') }),
        ...name,
      },
    },
    onUpdate: () => {
      say('');
      clearTimeout(timer);
      timer = setTimeout(flush, WRITE_DELAY);
    },
  });
  const toolbar = createToolbar(editor, { items: options.toolbar, labels, id, on, allowed, say, reread, upload: Boolean(options.uploadUrl) });
  const bar = document.createElement('div');
  bar.className = 'carve-editor-bar';
  bar.append(toolbar.element, tabs);
  root.append(offer, bar, toolbar.panel, surface, textarea, notice, counter);

  /** Write a pending edit to the textarea. */
  function flush() {
    if (timer === null) return;
    clearTimeout(timer);
    timer = null;
    showCount();
    const losses = [];
    current = toCarve(editor, loaded, losses);
    // Not at once: a line that appears on mousedown moves the submit button from under the pointer.
    if (losses.length) noticeTimer = setTimeout(() => say(`${labels.loss} ${losses.map(loss => loss.message).join(' ')}`), 300);
    if (textarea.value === current) return;
    textarea.value = current;
    textarea.dispatchEvent(new Event('input', { bubbles: true }));
    textarea.dispatchEvent(new Event('change', { bubbles: true }));
    checkLength();
  }

  /** The browser checks `maxlength` and `minlength` only for text typed into the textarea itself. */
  function checkLength() {
    const { length } = textarea.value;
    const edited = textarea.value !== textarea.defaultValue;
    const limit = edited && textarea.maxLength >= 0 && length > textarea.maxLength ? textarea.maxLength
      : edited && length && textarea.minLength > length ? textarea.minLength : null;
    setLengthError(limit === null ? '' : `${labels.length} ${length} / ${limit}`);
  }

  /** Leaves an error alone that the application set. */
  function setLengthError(message) {
    // A locked field shows no message, so whose error it has is unknown until it is unlocked and checked again.
    if (textarea.willValidate === false) return;
    const foreign = textarea.validity.customError && textarea.validationMessage !== lengthError;
    if (!foreign && (message || lengthError)) textarea.setCustomValidity(message);
    lengthError = foreign ? '' : message;
  }

  function beforeSubmit() {
    flush();
    checkLength();
  }

  function say(message) {
    clearTimeout(noticeTimer);
    notice.textContent = message;
  }

  function showCount() {
    if (!options.count) return;
    const { words, characters } = countText(editor.getText({ blockSeparator: '\n' }));
    counter.textContent = `${labels.words}: ${words} · ${labels.characters}: ${characters}`;
  }

  /** Show the textarea's text in the editor, with an undo history of its own. Throws for source the editor cannot show. */
  function reload() {
    const source = textarea.value;
    // A pending edit belongs to the text that is replaced, also when loading fails.
    clearTimeout(timer);
    timer = null;
    current = null;
    editor.commands.dropUploads();
    editor.commands.setCarveContent(load(source), { emitUpdate: false });
    loaded = source;
    current = source;
    const { doc, plugins } = editor.state;
    editor.view.updateState(EditorState.create({ doc, plugins }));
    toolbar.update();
    showCount();
  }

  function unreadable(error) {
    console.error(error);
    say(labels.unreadable);
  }

  function setMode(next, focus = false, force = false) {
    if (next === mode) return;
    if (next === 'source') {
      // The image goes into the visual document, which would then replace what is typed in the source.
      if (editor.storage.carveUpload.pending && !force) {
        say(labels.uploadPending);
        return;
      }
      flush();
    } else if (textarea.value !== current) {
      try {
        reload();
      } catch (error) {
        // Source the editor cannot show stays in the textarea, where it can still be edited and saved.
        unreadable(error);
        return;
      }
    }
    mode = next;
    const visual = mode === 'visual';
    root.dataset.mode = mode;
    surface.hidden = !visual;
    textarea.hidden = visual;
    counter.hidden = !options.count || !visual;
    toolbar.show(visual && !locked());
    for (const [key, button] of Object.entries(modeButtons)) button.setAttribute('aria-pressed', String(key === mode));
    if (focus) visual ? editor.commands.focus() : textarea.focus();
  }

  for (const label of fieldLabels) {
    on(label, 'click', event => {
      if (mode !== 'visual' || event.target.closest('a, button, input, select')) return;
      event.preventDefault();
      editor.commands.focus();
    });
  }
  // The browser cannot point at a hidden field, and would block the submit without a word.
  on(textarea, 'invalid', event => {
    if (mode !== 'visual') return;
    event.preventDefault();
    // A handler of the application may have cleared the message by now.
    checkLength();
    say(textarea.validationMessage);
    editor.commands.focus();
  });
  on(root, 'focusout', flush);
  on(textarea, 'input', checkLength);
  if (options.draft) keepDraft(draftStore(options.draft));
  if (textarea.form) {
    // A click on the submit button validates before `submit` fires, so the field has to be current by then.
    on(textarea.form, 'click', beforeSubmit, true);
    on(textarea.form, 'keydown', event => { if (event.key === 'Enter' && !surface.contains(event.target)) beforeSubmit(); }, true);
    on(textarea.form, 'submit', event => {
      flush();
      if (!editor.storage.carveUpload.pending) return;
      event.preventDefault();
      event.stopImmediatePropagation();
      say(labels.uploadPending);
    }, true);
    // The fields change after the event, and a later listener can still cancel it.
    on(textarea.form, 'reset', event => setTimeout(() => {
      if (abort.signal.aborted || event.defaultPrevented) return;
      checkLength();
      try {
        reload();
        say('');
      } catch (error) {
        setMode('source', false, true);
        unreadable(error);
      }
    }));
  }
  const locks = new MutationObserver(() => {
    if (editor.isEditable !== locked()) return;
    flush();
    editor.setEditable(!locked(), false);
    toolbar.show(mode === 'visual' && !locked());
    checkLength();
    lockOffer();
  });
  for (let element = textarea; element; element = element.parentElement?.closest('fieldset')) {
    locks.observe(element, { attributes: true, attributeFilter: ['disabled', 'readonly'] });
  }

  function lockOffer() {
    for (const button of offer.children) button.disabled = locked();
  }

  /** Store edits under the draft's name. Until an older draft is restored or discarded, it is not overwritten. */
  function keepDraft(store) {
    const shown = textarea.value;
    const draft = store.read(shown);
    const keep = () => textarea.value === shown ? store.drop() : store.write(textarea.value);
    const action = (label, run) => {
      const button = document.createElement('button');
      button.type = 'button';
      button.textContent = label;
      on(button, 'click', () => {
        offer.hidden = true;
        run();
        if (mode === 'visual') editor.commands.focus();
        else textarea.focus();
      });
      offer.append(' ', button);
    };
    if (draft) {
      offer.textContent = `${labels.draftFound} ${new Date(draft.time).toLocaleString(document.documentElement.lang || undefined)}`;
      action(labels.draftRestore, () => {
        textarea.value = draft.source;
        reload();
        textarea.dispatchEvent(new Event('input', { bubbles: true }));
        textarea.dispatchEvent(new Event('change', { bubbles: true }));
      });
      action(labels.draftDiscard, () => {
        flush();
        keep();
      });
      offer.hidden = false;
      lockOffer();
    }
    on(textarea, 'input', () => { if (offer.hidden) keep(); });
  }

  showCount();
  setMode(options.mode === 'source' ? 'source' : 'visual');

  const control = {
    editor,
    textarea,
    flush,
    reload,
    setMode: (next, focus) => setMode(next, focus),
    destroy() {
      flush();
      clearTimeout(noticeTimer);
      abort.abort();
      locks.disconnect();
      setLengthError('');
      editor.destroy();
      root.replaceWith(textarea);
      textarea.hidden = false;
      mounted.delete(textarea);
      roots.delete(textarea);
    },
  };
  mounted.set(textarea, control);

  return control;
}

/** Mount every `textarea[data-carve-editor]` below `scope`. A field that fails stays a plain textarea. */
export function mountAll(scope = document) {
  return [...scope.querySelectorAll('textarea[data-carve-editor]')].flatMap(textarea => {
    try {
      return [mount(textarea)];
    } catch (error) {
      console.error(error);
      const root = roots.get(textarea);
      if (root?.contains(textarea)) root.before(textarea);
      root?.remove();
      roots.delete(textarea);
      textarea.hidden = false;
      return [];
    }
  });
}

if (typeof window !== 'undefined') {
  window.CarveEditor = { mount, mountAll };
  // A module runs after the document is parsed, unless an application loads it later by itself.
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', () => mountAll());
  else mountAll();
}
