/**
 * Flatten a translator result into a plain string.
 *
 * 🚨 `app.translator.trans()` returns vnodes, and `confirm()` would show an
 * object as "[object Object]" in the dialog asking to confirm something
 * irreversible. One copy, for the admin and the forum.
 */
export function extract(value: unknown): string {
  if (typeof value === 'string') return value;
  if (Array.isArray(value)) return value.map(extract).join('');

  if (value && typeof value === 'object') {
    const node = value as { children?: unknown; text?: unknown };

    if (node.children) return extract(node.children);
    if (typeof node.text === 'string') return node.text;
  }

  return '';
}
