/** Find and replace inside the editor. */
import { Extension } from '@tiptap/core';
import { Plugin, PluginKey, TextSelection } from '@tiptap/pm/state';
import { Decoration, DecorationSet } from '@tiptap/pm/view';

const key = new PluginKey('carveFind');
const NOTHING = { query: '', matchCase: false, matches: [], index: -1 };

/** Matches within one block; text in bold, a link and so on is searched as the reader sees it. */
export function findMatches(doc, query, matchCase = false) {
  if (!query) return [];
  const pattern = new RegExp(query.replace(/[.*+?^${}()|[\]\\]/g, character => `\\${character}`), matchCase ? 'gu' : 'giu');
  const matches = [];
  doc.descendants((node, pos) => {
    if (!node.isTextblock) return true;
    // One placeholder per inline object keeps offsets and positions equal.
    const text = node.textBetween(0, node.content.size, '', '\uFFFC');
    for (const match of text.matchAll(pattern)) {
      matches.push({ from: pos + 1 + match.index, to: pos + 1 + match.index + match[0].length });
    }
    return false;
  });
  return matches;
}

function refresh(state, doc, near) {
  const matches = findMatches(doc, state.query, state.matchCase);
  const index = matches.findIndex(match => match.from >= near);
  return { ...state, matches, index: index === -1 && matches.length ? 0 : index };
}

/** The replacement keeps the marks of the text it replaces. */
function replace(tr, { from, to }, text) {
  if (!text) return tr.delete(from, to);
  return tr.replaceWith(from, to, tr.doc.type.schema.text(text, tr.doc.nodeAt(from)?.marks));
}

export const findState = editor => key.getState(editor.state);

export const CarveFind = Extension.create({
  name: 'carveFind',
  addOptions: () => ({ open: () => {} }),
  addKeyboardShortcuts() {
    return {
      'Mod-f': () => {
        this.options.open();
        return true;
      },
    };
  },
  addCommands() {
    return {
      setFind: (query, matchCase = false) => ({ tr, state, dispatch }) => {
        if (dispatch) tr.setMeta(key, refresh({ ...NOTHING, query, matchCase }, tr.doc, state.selection.from));
        return true;
      },
      findStep: step => ({ tr, state, dispatch }) => {
        const find = key.getState(state);
        if (!find.matches.length) return false;
        const index = (find.index + step + find.matches.length) % find.matches.length;
        const match = find.matches[index];
        if (dispatch) tr.setMeta(key, { ...find, index }).setSelection(TextSelection.create(tr.doc, match.from, match.to)).scrollIntoView();
        return true;
      },
      replaceMatch: text => ({ tr, state, dispatch }) => {
        const find = key.getState(state);
        const match = find.matches[find.index];
        if (!match) return false;
        if (dispatch) {
          replace(tr, match, text);
          tr.setMeta(key, refresh(find, tr.doc, match.from + text.length));
        }
        return true;
      },
      replaceAllMatches: text => ({ tr, state, dispatch }) => {
        const find = key.getState(state);
        if (!find.matches.length) return false;
        if (dispatch) {
          for (const match of [...find.matches].reverse()) replace(tr, match, text);
          tr.setMeta(key, refresh(find, tr.doc, 0));
        }
        return true;
      },
    };
  },
  addProseMirrorPlugins() {
    return [new Plugin({
      key,
      state: {
        init: () => NOTHING,
        apply(tr, state) {
          const meta = tr.getMeta(key);
          if (meta) return meta;
          return tr.docChanged && state.query ? refresh(state, tr.doc, state.matches[state.index]?.from ?? 0) : state;
        },
      },
      props: {
        decorations: editorState => {
          const { matches, index } = key.getState(editorState);
          return DecorationSet.create(editorState.doc, matches.map((match, at) => Decoration.inline(match.from, match.to, { class: at === index ? 'carve-find is-current' : 'carve-find' })));
        },
      },
    })];
  },
});
