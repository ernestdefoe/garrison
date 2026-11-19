import app from 'flarum/forum/app';
import Link from 'flarum/common/components/Link';
import { extend } from 'flarum/common/extend';

import IndexPage from 'flarum/forum/components/IndexPage';

import ServerList from './components/ServerList';
import registerWidgetHosts from './hosts';
import { hostedElsewhere } from './placement';

export { default as extend } from './extend';

// garrison-pro builds against this (`ext:ernestdefoe/garrison/forum/api`).
export { default as api } from './api';

/**
 * 🚨 Every host is optional. Garrison must render with none of the four widget
 * frameworks installed, and must not double up when several are.
 */
app.initializers.add('ernestdefoe-garrison', () => {
  /*
   * 🚨 And the row in the user's own notification preferences.
   *
   * Registering the component (extend.ts) makes the alert RENDER; this makes it
   * CONTROLLABLE. Without it the preference still exists — the extender
   * registered its default — but there is no checkbox anywhere that reads or
   * writes it, so somebody being paged about a server they don't run has no
   * way to stop it except asking an admin to remove their permission. A
   * setting with no control is the same failure as a control with no setting.
   */
  extend('flarum/forum/components/NotificationGrid', 'notificationTypes', function (items) {
    items.add('garrisonServerIncident', {
      name: 'garrisonServerIncident',
      icon: 'fas fa-triangle-exclamation',
      label: app.translator.trans('ernestdefoe-garrison.forum.settings.notify_garrisonServerIncident_label'),
    });
  });

  registerWidgetHosts(app, (host: string) => <ServerList host={host} />);

  /*
   * The stock Flarum sidebar — the floor, and the only one that needs nothing
   * else installed.
   *
   * 🚨 IndexSidebar, NOT IndexPage. The nav moved in Flarum 2 and extending
   * IndexPage.navItems silently adds nothing at all — no error, no warning,
   * just an absent link. That one cost a long "I can't find it" chase on
   * another extension.
   */
  extend('flarum/forum/components/IndexSidebar', 'items', function (items) {
    /*
     * 🚨 Asked of PLACEMENT, not of what is installed.
     *
     * The stock sidebar steps aside only when another host is actually showing
     * the list on this page — never merely because a widget framework is
     * installed. Getting that backwards is how a forum ends up with the widget
     * nowhere: Bespoke present, no Garrison block placed, sidebar suppressed
     * for a copy that does not exist. Two copies is a bug you can see; zero
     * copies is one you cannot.
     */
    // 🚨 The discussion list only. Flarum 2 reuses IndexSidebar for other
    // pages (Messages subclasses it), which lay the list out as a row, and a
    // box dropped in there pushes the whole page out of shape.
    if (!app.current || !app.current.matches(IndexPage)) return;
    if (hostedElsewhere()) return;

    items.add(
      'garrison',
      <div className="GarrisonSidebar">
        <h4 className="GarrisonSidebar-title">
          {app.translator.trans('ernestdefoe-garrison.forum.title')}

          {/*
            The heading links to the full page, matching how Calendar's own
            sidebar item behaves on this forum. A widget that shows three
            servers and offers no way to the rest is a dead end.
          */}
          <Link className="GarrisonSidebar-more" href={app.route('garrison')}>
            {app.translator.trans('ernestdefoe-garrison.forum.see_all')}
          </Link>
        </h4>
        <ServerList />
      </div>,
      -10
    );
  });
});
