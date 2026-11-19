import type Mithril from 'mithril';

import type { GarrisonServerRow } from './types';

/**
 * Panels garrison-pro adds to a server's page (backups, settings, players).
 *
 * 🚨 The free package does not CONTAIN the paid panels; pro registers them
 * through `registerPanel` (see forum/api), and the server page draws whatever is
 * registered.
 */
export interface Panel {
  key: string;
  priority?: number;
  view: (server: GarrisonServerRow) => Mithril.Vnode | null;
}

const panels: Panel[] = [];

/** Registering twice is ignored: a duplicated panel is a confusing bug to trace. */
export function registerPanel(panel: Panel): void {
  if (!panel || typeof panel.view !== 'function' || !panel.key) return;
  if (panels.some((p) => p.key === panel.key)) return;

  panels.push(panel);
}

/**
 * 🚨 Keyed: these render among keyed siblings, and one unkeyed vnode there
 * throws inside Mithril's renderer and blanks the whole block.
 */
export function panelsFor(server: GarrisonServerRow): Mithril.Vnode[] {
  return panels
    .slice()
    .sort((a, b) => (a.priority || 0) - (b.priority || 0))
    .map((p): Mithril.Vnode | null => {
      const node = p.view(server);

      return node ? ({ ...node, key: 'pro-' + p.key } as Mithril.Vnode) : null;
    })
    .filter((node): node is Mithril.Vnode => node !== null);
}
