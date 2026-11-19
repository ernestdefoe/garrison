import { waitForCommand } from '../../common/commands';
import { registerAdminSlot } from '../slots';

export type { AdminSlot, SlotName } from '../slots';

/**
 * What garrison-pro's admin bundle builds against, imported as
 * `ext:ernestdefoe/garrison/admin/api`. A default-exported object, because
 * that is what Flarum's registry records for a folder's index module.
 */
const api = Object.freeze({
  version: 2,
  registerAdminSlot,
  awaitCommand: waitForCommand,
});

export default api;
