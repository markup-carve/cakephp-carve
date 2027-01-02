/** Keeps unsaved text in this browser until the page shows it as saved. */
const PREFIX = 'carve-editor:';
const MAX_AGE = 7 * 24 * 60 * 60 * 1000;

/** @param {string} name A name of this field, for example with the id of its record. */
export function draftStore(name) {
  const key = PREFIX + name;
  // Storage can be blocked or full. The editor then works without drafts.
  const attempt = task => {
    try {
      return task(window.localStorage);
    } catch {
      return null;
    }
  };
  const drop = () => attempt(storage => storage.removeItem(key));

  return {
    drop,
    /** The draft when it differs from what the page shows. One that was saved, is too old or is damaged is dropped. */
    read(shown) {
      const draft = attempt(storage => JSON.parse(storage.getItem(key)));
      if (typeof draft?.source === 'string' && draft.source !== shown && Date.now() - draft.time < MAX_AGE) return draft;
      drop();
      return null;
    },
    write: source => attempt(storage => storage.setItem(key, JSON.stringify({ source, time: Date.now() }))),
  };
}
