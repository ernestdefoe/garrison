import type Mithril from 'mithril';

/**
 * Where garrison-pro adds to the admin panel, through `registerAdminSlot`
 * (imported as `ext:ernestdefoe/garrison/admin/slots`). The free package does
 * not contain the paid components.
 *
 *   page   — a whole section, level with Garrison's own.
 *   host   — per paired host (provisioning: an install lands on ONE machine).
 *   server — per server (scheduled work).
 */
export type SlotName = 'page' | 'host' | 'server';

export interface AdminSlot {
  key: string;
  slot: SlotName;
  priority?: number;
  view: (attrs: Record<string, unknown>) => Mithril.Vnode | null;
}

const slots: Record<SlotName, AdminSlot[]> = { page: [], host: [], server: [] };

export function registerAdminSlot(entry: AdminSlot): void {
  if (!entry || !entry.key || typeof entry.view !== 'function') return;

  const list = slots[entry.slot];

  if (!list || list.some((e) => e.key === entry.key)) return;

  list.push(entry);
}

/**
 * Render one slot. 🚨 Keyed, because these render inside keyed lists, and an
 * unkeyed vnode beside keyed ones throws inside Mithril's renderer.
 */
export function slotFor(name: SlotName, attrs: Record<string, unknown>): Mithril.Vnode[] {
  return slots[name]
    .slice()
    .sort((a, b) => (a.priority || 0) - (b.priority || 0))
    .map((e): Mithril.Vnode | null => {
      const node = e.view(attrs);

      return node ? ({ ...node, key: 'pro-' + e.key } as Mithril.Vnode) : null;
    })
    .filter((node): node is Mithril.Vnode => node !== null);
}
