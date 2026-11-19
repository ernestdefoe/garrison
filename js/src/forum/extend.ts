import Extend from 'flarum/common/extenders';

import { GarrisonServer } from './models';
import ServerIncidentNotification from './components/ServerIncidentNotification';

// The two pages load on demand, together (see garrison-pages.ts).
const page = (name: 'ServersPage' | 'ServerPage') => () => import('./garrison-pages').then((pages) => ({ default: pages[name] }));

export default [
  new Extend.Routes()
    .add('garrison', '/garrison', page('ServersPage'))

    /*
     * 🚨 `:id`, and deliberately not `:server`.
     *
     * Mithril reserves a handful of route parameter names, and a collision does
     * not error — the page simply renders nothing, which reads as a component
     * that was never finished. `id` is the safe, conventional choice and matches
     * what every core Flarum route uses.
     *
     * 🚨 This ALSO needs registering server-side, in extend.php. Without that,
     * clicking through from the list works — Mithril handles it — and loading
     * the URL directly, refreshing on it, or following the link out of an alert
     * email returns a bare 404.
     */
    .add('garrison.server', '/garrison/s/:id', page('ServerPage')),

  /*
   * 🚨 Without this, the notification list throws `this.models[...] is not a
   * constructor` and dies — taking every other extension's notifications with
   * it. See models.ts.
   */
  new Extend.Store().add('garrison-servers', GarrisonServer),

  /*
   * 🚨 Keyed by the blueprint's getType(). A typo here is silent: the row
   * renders empty, the unread badge still counts it, and nothing logs.
   */
  new Extend.Notification().add('garrisonServerIncident', ServerIncidentNotification),
];
