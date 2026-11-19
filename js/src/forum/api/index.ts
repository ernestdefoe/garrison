import { awaitCommand, byId, command, refresh, subscribe } from '../store';
import { bytes, duration } from '../format';
import { registerPanel } from '../panels';

export type { Panel } from '../panels';
export type { GarrisonServerRow, CommandOutcome } from '../types';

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
 *
 * A default-exported object, because that is what Flarum's registry records
 * for a folder's index module.
 */
const api = Object.freeze({
  version: 2,
  command,
  awaitCommand,
  refresh,
  subscribe,
  byId,
  bytes,
  duration,
  registerPanel,
});

export default api;
