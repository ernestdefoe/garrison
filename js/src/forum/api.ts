/**
 * The surface garrison-pro builds against, imported as
 * `ext:ernestdefoe/garrison/forum/api` (Flarum's module registry; Garrison
 * always loads first, because pro depends on it).
 *
 * 🚨 One shared store, not a copy per bundle: pro running its own poll loop
 * would double the request rate on every forum with the paid tier.
 *
 * 🚨 A PUBLISHED INTERFACE. Garrison and pro can be on different versions on a
 * real forum, so add rather than rename; `version` is what pro checks when
 * that stops being enough. Composer's `conflict` keeps pro builds older than
 * this interface off a forum running it.
 */
export const version = 2;

export { awaitCommand, byId, command, refresh, subscribe } from './store';
export { bytes, duration } from './format';
export { registerPanel } from './panels';
export type { Panel } from './panels';
export type { GarrisonServerRow } from './types';
