/** One menu at the cursor for block commands (`/`), mentions (`@`) and tags (`#`). */
import { Extension } from '@tiptap/core';
import { Plugin } from '@tiptap/pm/state';

const LOOKUP_DELAY = 150;

/** What the cursor stands behind: `{ trigger, query, from }`, or null. */
export function suggestionAt(state, triggers) {
  const { $from, empty } = state.selection;
  if (!empty || !$from.parent.isTextblock || $from.parent.type.spec.code || $from.marks().some(mark => mark.type.name === 'code')) return null;
  const before = $from.parent.textBetween(0, $from.parentOffset, '', '\uFFFC');
  // `/x/` is italic text, so the block menu opens only where the slash is all a paragraph holds.
  if (triggers.includes('/') && $from.parent.type.name === 'paragraph' && $from.parentOffset === $from.parent.content.size) {
    const command = before.match(/^\/([\p{L}\p{N} ]{0,30})$/u);
    if (command) return { trigger: '/', query: command[1], from: $from.start() };
  }
  const match = before.match(/(?:^|[\s(])([@#])([\p{L}\p{N}_.-]{0,50})$/u);
  return match && triggers.includes(match[1]) ? { trigger: match[1], query: match[2], from: $from.pos - match[2].length - 1 } : null;
}

/**
 * `sources` maps a trigger to `query => items` (or a promise of them); an item is `{ label, detail?, run(editor, range) }`.
 */
export const CarveSuggest = Extension.create({
  name: 'carveSuggest',
  priority: 1000,
  addOptions: () => ({ sources: {}, root: null, id: 'carve-suggest', label: '' }),
  addProseMirrorPlugins() {
    const { editor } = this;
    const { sources, root, id, label } = this.options;
    const triggers = Object.keys(sources);
    if (!triggers.length) return [];

    const list = document.createElement('ul');
    list.className = 'carve-editor-suggest';
    list.id = id;
    list.hidden = true;
    list.setAttribute('role', 'listbox');
    list.setAttribute('aria-label', label);
    let found = null;
    let items = [];
    let index = 0;
    let dismissed = null;
    let request = 0;
    let waiting = false;
    let timer = null;

    const hide = () => {
      items = [];
      list.hidden = true;
      list.replaceChildren();
      editor.view.dom.removeAttribute('aria-activedescendant');
      editor.view.dom.removeAttribute('aria-controls');
    };
    const close = () => {
      request++;
      waiting = false;
      clearTimeout(timer);
      found = null;
      hide();
    };
    const highlight = () => {
      [...list.children].forEach((option, at) => option.setAttribute('aria-selected', String(at === index)));
      editor.view.dom.setAttribute('aria-activedescendant', `${id}-${index}`);
      list.children[index]?.scrollIntoView?.({ block: 'nearest' });
    };
    const choose = at => {
      const item = items[at];
      if (!item) return;
      const range = { from: found.from, to: editor.state.selection.from };
      close();
      item.run(editor, range);
    };
    const show = (view, next) => {
      if (!next.length) return hide();
      items = next;
      index = 0;
      list.replaceChildren(...items.map((item, at) => {
        const option = document.createElement('li');
        option.id = `${id}-${at}`;
        option.setAttribute('role', 'option');
        option.textContent = item.label;
        if (item.detail) {
          const detail = document.createElement('small');
          detail.textContent = item.detail;
          option.append(' ', detail);
        }
        option.addEventListener('mousedown', event => {
          event.preventDefault();
          choose(at);
        });
        return option;
      }));
      if (!list.isConnected) root.append(list);
      list.hidden = false;
      const cursor = view.coordsAtPos(found.from);
      const box = root.getBoundingClientRect();
      list.style.left = `${Math.max(0, Math.min(cursor.left - box.left, box.width - list.offsetWidth))}px`;
      list.style.top = `${cursor.bottom - box.top + 4}px`;
      editor.view.dom.setAttribute('aria-controls', id);
      highlight();
    };
    const look = (view, next) => {
      found = next;
      const current = ++request;
      const answer = result => {
        if (current !== request) return;
        waiting = false;
        show(view, result);
      };
      clearTimeout(timer);
      // The old answers stay in view until the new ones are here, but cannot be chosen.
      items = [];
      if (next.trigger === '/') {
        answer(sources['/'](next.query));
        return;
      }
      waiting = true;
      timer = setTimeout(async () => {
        try {
          answer((await sources[next.trigger](next.query)).slice(0, 10));
        } catch (error) {
          console.error(error);
          answer([]);
        }
      }, LOOKUP_DELAY);
    };

    return [new Plugin({
      view: () => ({
        update(view) {
          const next = view.hasFocus() && view.editable ? suggestionAt(view.state, triggers) : null;
          if (!next) {
            dismissed = null;
            if (found) close();
          } else if (dismissed !== next.from && !(found?.from === next.from && found.trigger === next.trigger && found.query === next.query)) {
            look(view, next);
          }
        },
        destroy() {
          clearTimeout(timer);
          request++;
          list.remove();
        },
      }),
      props: {
        handleDOMEvents: {
          blur: () => {
            if (found) close();
            return false;
          },
        },
        handleKeyDown(view, event) {
          if (event.key === 'Escape' && (waiting || !list.hidden) && !event.isComposing) {
            dismissed = found.from;
            close();
            event.preventDefault();
            return true;
          }
          if (!items.length || event.isComposing) return false;
          if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
            index = (index + (event.key === 'ArrowDown' ? 1 : -1) + items.length) % items.length;
            highlight();
          } else if (event.key === 'Enter' || event.key === 'Tab') {
            choose(index);
          } else {
            return false;
          }
          event.preventDefault();
          return true;
        },
      },
    })];
  },
});
