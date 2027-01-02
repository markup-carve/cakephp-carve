/** The editor's toolbar: one tab stop, arrow keys between its controls. */
import { CellSelection, mergeCells, selectedRect } from '@tiptap/pm/tables';
import { findState } from './find.js';

const svg = body => `<svg viewBox="0 0 16 16" width="16" height="16" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">${body}</svg>`;
const CALLOUTS = ['note', 'tip', 'info', 'success', 'warning', 'danger', 'example', 'quote'];

const BUTTONS = {
  bold: { icon: '<b>B</b>', active: 'bold', run: chain => chain.toggleBold() },
  italic: { icon: '<i>I</i>', active: 'italic', run: chain => chain.toggleItalic() },
  underline: { icon: '<u>U</u>', active: 'underline', run: chain => chain.toggleUnderline() },
  strike: { icon: '<s>S</s>', active: 'strike', run: chain => chain.toggleStrike() },
  highlight: { icon: '<mark>H</mark>', active: 'highlight', run: chain => chain.toggleHighlight() },
  superscript: { icon: 'x<sup>2</sup>', active: 'superscript', run: chain => chain.toggleSuperscript() },
  subscript: { icon: 'x<sub>2</sub>', active: 'subscript', run: chain => chain.toggleSubscript() },
  code: { icon: svg('<path d="M5.5 4.5 2 8l3.5 3.5M10.5 4.5 14 8l-3.5 3.5"/>'), active: 'code', run: chain => chain.toggleCode() },
  link: { icon: svg('<path d="M6.5 9.5a2.5 2.5 0 0 0 3.5 0l2.5-2.5A2.5 2.5 0 0 0 9 3.5l-1 1M9.5 6.5a2.5 2.5 0 0 0-3.5 0L3.5 9A2.5 2.5 0 0 0 7 12.5l1-1"/>'), active: 'link', panel: 'link' },
  image: { icon: svg('<rect x="2" y="3" width="12" height="10" rx="1"/><circle cx="5.5" cy="6.5" r="1"/><path d="m2.5 12 3.5-3.5 2 2 2.5-3L14 11"/>'), active: 'image', panel: 'image' },
  bulletList: { icon: svg('<path d="M6 4h8M6 8h8M6 12h8M2.5 4h.01M2.5 8h.01M2.5 12h.01"/>'), active: 'bulletList', run: chain => chain.toggleBulletList() },
  orderedList: { icon: svg('<path d="M7 4h7M7 8h7M7 12h7M2.5 3l1-.5v3.5M2.3 10.3c.3-.9 2-.7 1.7.4L2.3 13H4.2"/>'), active: 'orderedList', run: chain => chain.toggleOrderedList() },
  taskList: { icon: svg('<rect x="2" y="2.5" width="4" height="4" rx=".5"/><rect x="2" y="9.5" width="4" height="4" rx=".5"/><path d="m3 4.5.8.8L5.2 3.8M9 4.5h5M9 11.5h5"/>'), active: 'taskList', run: chain => chain.toggleTaskList() },
  quote: { icon: svg('<path d="M3 3v10M6.5 5H14M6.5 8H14M6.5 11H11"/>'), active: 'blockquote', run: chain => chain.toggleBlockquote() },
  codeBlock: { icon: svg('<rect x="2" y="3" width="12" height="10" rx="1"/><path d="m5 6.5 1.5 1.5L5 9.5M8.5 9.5H11"/>'), active: 'codeBlock', run: chain => chain.toggleCodeBlock() },
  note: { icon: svg('<circle cx="8" cy="8" r="6"/><path d="M8 7.5V11M8 5h.01"/>'), active: 'carveAdmonition', run: chain => chain.toggleWrap('carveAdmonition', { kind: 'note' }) },
  table: { icon: svg('<rect x="2" y="3" width="12" height="10" rx="1"/><path d="M2 6.5h12M2 9.8h12M6.5 6.5V13"/>'), active: 'table', run: chain => chain.insertTable({ rows: 3, cols: 3, withHeaderRow: true }) },
  rule: { icon: svg('<path d="M2 8h12"/>'), run: chain => chain.setHorizontalRule() },
  find: { icon: svg('<circle cx="7" cy="7" r="4.5"/><path d="m10.5 10.5 3.5 3.5"/>'), panel: 'find' },
  undo: { icon: svg('<path d="M5.5 3 2.5 6l3 3M2.5 6H10a3.5 3.5 0 0 1 0 7H7"/>'), run: chain => chain.undo() },
  redo: { icon: svg('<path d="m10.5 3 3 3-3 3M13.5 6H6a3.5 3.5 0 0 0 0 7h3"/>'), run: chain => chain.redo() },
};

/** Merge the selected cells. A Carve cell holds one line, so their texts stand side by side, not as paragraphs. */
function mergeOnOneLine(tr, state) {
  const { left, right, top, bottom } = selectedRect(state);
  const cells = [];
  state.selection.forEachCell((cell, pos) => cells.push({ cell, pos }));
  const [first, ...others] = cells;
  const line = cells.map(({ cell }) => cell.firstChild.content.content).filter(content => content.length)
    .flatMap((content, index) => index ? [state.schema.text(' '), ...content] : content);
  for (const { cell, pos } of others.reverse()) tr.delete(pos, pos + cell.nodeSize);
  tr.replaceWith(first.pos + 2, first.pos + 2 + first.cell.firstChild.content.size, line);
  tr.setNodeMarkup(first.pos, null, { ...first.cell.attrs, colspan: right - left, rowspan: bottom - top, colwidth: null });
  return tr.setSelection(CellSelection.create(tr.doc, first.pos));
}

const spans = table => JSON.stringify(table.content.map(row => (row.content ?? []).map(({ attrs }) => `${attrs.colspan ?? 1}x${attrs.rowspan ?? 1}`).filter(span => span !== '1x1')));

/** Merge when the cells are still merged after saving: Carve has no spelling for some, such as head and body (carve#8906). */
const mergeKept = reread => ({ editor, tr, dispatch }) => {
  const { state } = editor;
  // `mergeCells` knows the cells that reach out of the selection.
  if (!(state.selection instanceof CellSelection) || !mergeCells(state)) return false;
  let plain = true;
  state.selection.forEachCell(cell => { plain &&= cell.childCount === 1 && cell.firstChild.isTextblock; });
  // Saving on trial takes too long in a large table for every change of the selection.
  if (!plain || !dispatch) return plain;
  const trial = mergeOnOneLine(state.tr, state);
  const table = trial.doc.resolve(trial.selection.from).node(-2).toJSON();
  const saved = reread(table);
  if (!saved || spans(saved) !== spans(table)) return false;
  mergeOnOneLine(tr, state);
  return true;
};

const TABLE_BUTTONS = {
  mergeCells: { icon: svg('<rect x="2" y="3" width="12" height="10" rx="1"/><path d="M4.5 8h2.5M11.5 8H9M6 6.5 7.5 8 6 9.5M10 6.5 8.5 8l1.5 1.5"/>'), refused: 'mergeRefused', run: (chain, reread) => chain.command(mergeKept(reread)) },
  splitCell: { icon: svg('<rect x="2" y="3" width="12" height="10" rx="1"/><path d="M8 3v10M6.5 8h-2M9.5 8h2"/>'), run: chain => chain.splitCell() },
  addRow: { icon: svg('<rect x="2" y="2.5" width="12" height="5" rx="1"/><path d="M8 10v4M6 12h4"/>'), run: chain => chain.addRowAfter() },
  deleteRow: { icon: svg('<rect x="2" y="2.5" width="12" height="5" rx="1"/><path d="M6 12h4"/>'), run: chain => chain.deleteRow() },
  addColumn: { icon: svg('<rect x="2.5" y="2" width="5" height="12" rx="1"/><path d="M12 6v4M10 8h4"/>'), run: chain => chain.addColumnAfter() },
  deleteColumn: { icon: svg('<rect x="2.5" y="2" width="5" height="12" rx="1"/><path d="M10 8h4"/>'), run: chain => chain.deleteColumn() },
  deleteTable: { icon: svg('<path d="M3 4.5h10M6.5 4.5V3h3v1.5M4.5 4.5 5 13h6l.5-8.5"/>'), run: chain => chain.deleteTable() },
};

/** `|` separates groups. */
export const DEFAULT_TOOLBAR = [
  'blockType', '|', 'bold', 'italic', 'underline', 'strike', 'highlight', 'code', '|', 'link', 'image', '|',
  'bulletList', 'orderedList', 'taskList', 'quote', 'codeBlock', 'note', 'table', 'rule', '|', 'find', 'undo', 'redo',
];

const BLOCKS = ['bulletList', 'orderedList', 'taskList', 'quote', 'codeBlock', 'note', 'table', 'rule', 'image'];

/** The `/` menu: the toolbar's blocks whose label contains the query. */
export function blockCommands({ items, labels, open }, query) {
  const headings = items.includes('blockType') ? [1, 2, 3].map(level => ({
    label: `${labels.heading} ${level}`,
    run: (editor, range) => editor.chain().focus().deleteRange(range).setHeading({ level }).run(),
  })) : [];
  const blocks = BLOCKS.filter(name => items.includes(name)).map(name => ({
    label: labels[name],
    run: (editor, range) => {
      const chain = editor.chain().focus().deleteRange(range);
      if (BUTTONS[name].panel) {
        chain.run();
        open(BUTTONS[name].panel);
      } else {
        BUTTONS[name].run(chain).run();
      }
    },
  }));
  const wanted = query.trim().toLocaleLowerCase();
  return [...headings, ...blocks].filter(({ label }) => label.toLocaleLowerCase().includes(wanted));
}

export function createToolbar(editor, { items = DEFAULT_TOOLBAR, labels, id, on, allowed, say, reread, upload = false }) {
  const element = document.createElement('div');
  element.className = 'carve-editor-toolbar';
  element.setAttribute('role', 'toolbar');
  element.setAttribute('aria-label', labels.toolbar);
  const panel = document.createElement('div');
  panel.className = 'carve-editor-panel';
  panel.id = `${id}-panel`;
  panel.hidden = true;
  let opened = null;

  const refreshers = [];
  const button = (name, definition, parent) => {
    const control = document.createElement('button');
    control.type = 'button';
    control.dataset.action = name;
    control.innerHTML = definition.icon;
    control.title = labels[name];
    control.setAttribute('aria-label', labels[name]);
    if (definition.panel) {
      control.setAttribute('aria-controls', panel.id);
      control.setAttribute('aria-expanded', 'false');
    }
    // Keep the editor's selection when the mouse goes down on a button.
    on(control, 'mousedown', event => event.preventDefault());
    on(control, 'click', () => {
      if (definition.panel) {
        opened === definition.panel ? closePanel(true) : openPanel(definition.panel);
      } else {
        closePanel();
        const done = definition.run(editor.chain().focus(), reread).run();
        if (!done && definition.refused) say(labels[definition.refused]);
      }
    });
    if (definition.active) refreshers.push(() => control.setAttribute('aria-pressed', String(editor.isActive(definition.active))));
    if (definition.run) refreshers.push(() => { control.disabled = !definition.active && !definition.run(editor.can().chain(), reread).run(); });
    parent.append(control);
  };
  const select = (name, entries, read, write, parent) => {
    const control = document.createElement('select');
    control.dataset.action = name;
    control.title = labels[name];
    control.setAttribute('aria-label', labels[name]);
    for (const [value, text] of entries) {
      const option = document.createElement('option');
      option.value = value;
      option.textContent = text;
      control.append(option);
    }
    on(control, 'change', () => write(control.value));
    refreshers.push(() => { control.value = read(); });
    parent.append(control);
  };
  const group = className => {
    const control = document.createElement('div');
    control.className = `carve-editor-group ${className}`.trim();
    element.append(control);
    return control;
  };

  let parent = group('');
  for (const item of items) {
    if (item === '|') {
      parent = group('');
    } else if (item === 'blockType') {
      const levels = [1, 2, 3, 4, 5, 6];
      select(item, [['0', labels.paragraph], ...levels.map(level => [String(level), `${labels.heading} ${level}`])],
        () => String(levels.find(level => editor.isActive('heading', { level })) ?? 0),
        value => {
          const chain = editor.chain().focus();
          (value === '0' ? chain.setParagraph() : chain.setHeading({ level: Number(value) })).run();
        }, parent);
    } else if (Object.hasOwn(BUTTONS, item)) {
      button(item, BUTTONS[item], parent);
    } else {
      console.warn(`Carve editor: unknown toolbar item "${item}"`);
    }
  }
  const noteGroup = group('is-context');
  select('noteKind', CALLOUTS.map(kind => [kind, labels[`callout_${kind}`] ?? kind[0].toUpperCase() + kind.slice(1)]),
    () => editor.getAttributes('carveAdmonition').kind ?? 'note',
    kind => editor.chain().focus().updateAttributes('carveAdmonition', { kind }).run(), noteGroup);
  const tableGroup = group('is-context');
  for (const [name, definition] of Object.entries(TABLE_BUTTONS)) button(name, definition, tableGroup);

  function field(label, value, type = 'text') {
    const wrap = document.createElement('label');
    const input = document.createElement('input');
    input.type = type;
    input.value = value ?? '';
    input.autocomplete = 'off';
    wrap.append(label, input);
    panel.append(wrap);
    return input;
  }

  function action(label, run) {
    const control = document.createElement('button');
    control.type = 'button';
    control.textContent = label;
    control.addEventListener('click', run);
    panel.append(control);
  }

  /** Files for the image panel. The input has no name, so the form does not send it. */
  function uploadButton() {
    const input = document.createElement('input');
    input.type = 'file';
    input.accept = 'image/*';
    input.multiple = true;
    input.hidden = true;
    input.addEventListener('change', () => {
      editor.commands.uploadImages([...input.files]);
      closePanel(true);
    });
    panel.append(input);
    action(labels.upload, () => input.click());
  }

  function openFind() {
    const { from, to } = editor.state.selection;
    const query = field(labels.findText, editor.state.doc.textBetween(from, to, '\n').split('\n')[0]);
    const replacement = field(labels.replaceText, '');
    const wrap = document.createElement('label');
    wrap.className = 'is-check';
    const matchCase = document.createElement('input');
    matchCase.type = 'checkbox';
    wrap.append(matchCase, labels.matchCase);
    const status = document.createElement('output');
    panel.append(wrap, status);
    const count = () => {
      const { matches, index } = findState(editor);
      status.textContent = query.value ? `${matches.length ? index + 1 : 0} / ${matches.length}` : '';
    };
    // ProseMirror scrolls only for a focused editor, and the focus is in this panel.
    const report = () => editor.view.dom.querySelector('.carve-find.is-current')?.scrollIntoView?.({ block: 'nearest' });
    const search = () => {
      editor.commands.setFind(query.value, matchCase.checked);
      report();
    };
    const step = by => {
      editor.commands.findStep(by);
      report();
    };
    query.addEventListener('input', search);
    matchCase.addEventListener('change', search);
    action(labels.previous, () => step(-1));
    action(labels.next, () => step(1));
    action(labels.replace, () => {
      editor.commands.replaceMatch(replacement.value);
      report();
    });
    action(labels.replaceAll, () => {
      editor.commands.replaceAllMatches(replacement.value);
      report();
    });
    action(labels.close, () => closePanel(true));
    applyPanel = event => step(event.shiftKey ? -1 : 1);
    editor.on('transaction', count);
    closing = () => editor.off('transaction', count);
    search();
    return query;
  }

  /** The fields for a link or an image. Not a form: the editor usually stands in one. */
  function openPanel(name) {
    closePanel();
    opened = name;
    if (name === 'find') {
      reveal(openFind());
      return;
    }
    const isLink = name === 'link';
    if (isLink) editor.commands.extendMarkRange('link');
    const attributes = editor.getAttributes(name);
    const active = editor.isActive(name);
    const url = field(labels.url, isLink ? attributes.href : attributes.src);
    url.inputMode = 'url';
    const alt = isLink ? null : field(labels.alt, attributes.alt);
    panel.dataset.apply = name;
    applyPanel = () => {
      const address = url.value.trim();
      if (!address || !allowed(address)) {
        say(address ? labels.denied : '');
        url.focus();
        return;
      }
      say('');
      const chain = editor.chain().focus();
      if (isLink) chain.setLink({ href: address }).run();
      else if (active) chain.updateAttributes('image', { src: address, alt: alt.value }).run();
      else chain.setImage({ src: address, alt: alt.value }).run();
      closePanel();
    };
    action(labels.apply, () => applyPanel());
    if (isLink && active) {
      action(labels.remove, () => {
        editor.chain().focus().unsetLink().run();
        closePanel();
      });
    }
    if (!isLink && upload) uploadButton();
    action(labels.cancel, () => closePanel(true));
    reveal(url);
  }

  function reveal(input) {
    panel.hidden = false;
    element.querySelector(`[aria-controls][data-action="${opened}"]`)?.setAttribute('aria-expanded', 'true');
    input.focus();
    input.select();
  }

  let applyPanel = null;
  let closing = null;
  function closePanel(focus = false) {
    if (opened === null) return;
    element.querySelector(`[aria-controls][data-action="${opened}"]`)?.setAttribute('aria-expanded', 'false');
    if (opened === 'find') editor.commands.setFind('');
    closing?.();
    closing = null;
    opened = null;
    applyPanel = null;
    panel.hidden = true;
    panel.replaceChildren();
    if (focus) editor.commands.focus();
  }

  on(panel, 'keydown', event => {
    if (event.key === 'Enter' && event.target.matches('input')) {
      event.preventDefault();
      applyPanel?.(event);
    } else if (event.key === 'Escape') {
      event.preventDefault();
      closePanel(true);
    }
  });

  const controls = () => [...element.querySelectorAll('button, select')].filter(control => !control.disabled && !control.closest('[hidden]'));
  function setTabStop(target) {
    for (const control of element.querySelectorAll('button, select')) control.tabIndex = control === target ? 0 : -1;
  }
  on(element, 'focusin', event => setTabStop(event.target));
  on(element, 'keydown', event => {
    const step = { ArrowRight: 1, ArrowLeft: -1, Home: -Infinity, End: Infinity }[event.key];
    if (!step) return;
    const list = controls();
    const at = list.indexOf(event.target);
    const next = Number.isFinite(step) ? (at + step + list.length) % list.length : step > 0 ? list.length - 1 : 0;
    event.preventDefault();
    list[next]?.focus();
  });

  function update() {
    noteGroup.hidden = !items.includes('note') || !editor.isActive('carveAdmonition');
    tableGroup.hidden = !items.includes('table') || !editor.isActive('table');
    refreshers.forEach(refresh => refresh());
    const stop = element.querySelector('[tabindex="0"]');
    if (!stop || stop.disabled || stop.closest('[hidden]')) setTabStop(controls()[0]);
  }
  editor.on('transaction', update);
  update();

  return {
    element,
    panel,
    items,
    labels,
    open: openPanel,
    update,
    show(visible) {
      if (!visible) closePanel();
      element.hidden = !visible;
    },
  };
}
