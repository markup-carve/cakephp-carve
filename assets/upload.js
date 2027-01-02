/** Uploads pasted, dropped and chosen images, and puts them where they were dropped. */
import { Extension } from '@tiptap/core';
import { Plugin, PluginKey } from '@tiptap/pm/state';
import { Decoration, DecorationSet } from '@tiptap/pm/view';

const key = new PluginKey('carveUpload');
const images = transfer => [...transfer?.files ?? []].filter(file => file.type.startsWith('image/'));

/** POST one file. The endpoint answers `{ "url": "...", "alt": "..." }`, or an error status with `{ "message": "..." }`. */
export async function sendFile(url, file, form) {
  const data = new FormData();
  data.append('file', file);
  const token = form?.querySelector('input[name="_csrfToken"]')?.value ?? document.querySelector('meta[name="csrfToken"]')?.content;
  const response = await fetch(url, {
    method: 'POST',
    body: data,
    credentials: 'same-origin',
    headers: { Accept: 'application/json', ...(token && { 'X-CSRF-Token': token }) },
  });
  const answer = await response.json().catch(() => ({}));
  if (!response.ok || typeof answer.url !== 'string' || !answer.url) throw new Error(typeof answer.message === 'string' ? answer.message : '');
  return answer;
}

export const CarveUpload = Extension.create({
  name: 'carveUpload',
  addOptions: () => ({ send: null, pendingLabel: '', onError: () => {} }),
  // `text` stands for the document the running uploads belong to.
  addStorage: () => ({ pending: 0, text: {} }),
  addCommands() {
    return {
      uploadImages: (list, at = null) => ({ editor, state, dispatch }) => {
        const files = [...list];
        if (!this.options.send || !files.length || !editor.isEditable) return false;
        const place = at ?? state.selection.to;
        if (!dispatch) return true;
        const { text } = this.storage;
        this.storage.pending += files.length;
        // After this command's own transaction.
        queueMicrotask(() => {
          // Images of one batch go in by the order of the files, not of the answers.
          let previous = null;
          for (const file of files) previous = this.storage.start(file, place, previous, text);
        });
        return true;
      },
      /** The images of running uploads belong to a text that is replaced. */
      dropUploads: () => ({ tr, dispatch }) => {
        if (!dispatch) return true;
        Object.assign(this.storage, { pending: 0, text: {} });
        tr.setMeta(key, { clear: true });
        return true;
      },
    };
  },
  onBeforeCreate() {
    const { editor, options, storage } = this;
    storage.start = async (file, at, previous, text) => {
      const dropped = () => editor.isDestroyed || storage.text !== text;
      const id = {};
      if (dropped()) return;
      editor.view.dispatch(editor.state.tr.setMeta(key, { add: { id, at, name: file.name } }));
      let answer = null;
      try {
        answer = await options.send(file);
      } catch (error) {
        if (!dropped()) options.onError(file, error);
      }
      await previous;
      if (dropped()) return;
      storage.pending--;
      const [place] = key.getState(editor.state).find(undefined, undefined, spec => spec.id === id);
      editor.view.dispatch(editor.state.tr.setMeta(key, { remove: id }));
      // Without the marker, the text around it was deleted meanwhile.
      if (answer && place) {
        const alt = typeof answer.alt === 'string' ? answer.alt : file.name.replace(/\.[^.]+$/, '');
        editor.commands.insertContentAt(place.from, { type: 'image', attrs: { src: answer.url, alt } }, { updateSelection: false });
      }
    };
  },
  addProseMirrorPlugins() {
    const { options, editor } = this;
    if (!options.send) return [];

    const marker = name => () => {
      const element = document.createElement('span');
      element.className = 'carve-editor-pending';
      element.textContent = `${options.pendingLabel} ${name}`;
      return element;
    };
    return [new Plugin({
      key,
      state: {
        init: () => DecorationSet.empty,
        apply(tr, set) {
          const { add, remove, clear } = tr.getMeta(key) ?? {};
          if (clear) return DecorationSet.empty;
          const mapped = set.map(tr.mapping, tr.doc);
          if (add) return mapped.add(tr.doc, [Decoration.widget(Math.min(add.at, tr.doc.content.size), marker(add.name), { id: add.id })]);
          return remove ? mapped.remove(mapped.find(undefined, undefined, spec => spec.id === remove)) : mapped;
        },
      },
      props: {
        decorations: state => key.getState(state),
        handlePaste(view, event) {
          const files = images(event.clipboardData);
          // A spreadsheet or a word processor puts a picture of the text beside the text.
          if (!files.length || event.clipboardData.getData('text/plain')) return false;
          return editor.commands.uploadImages(files);
        },
        handleDrop(view, event, slice, moved) {
          const files = moved ? [] : images(event.dataTransfer);
          if (!files.length) return false;
          event.preventDefault();
          return editor.commands.uploadImages(files, view.posAtCoords({ left: event.clientX, top: event.clientY })?.pos ?? null);
        },
      },
    })];
  },
});
