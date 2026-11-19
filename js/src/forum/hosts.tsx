import type ForumApplication from 'flarum/forum/ForumApplication';
import type Mithril from 'mithril';

import { fof, hasFofWidgets, placed, type WidgetsApp } from '../common/fofWidgets';

/**
 * The widget-host adapters.
 *
 * 🚨 One widget core, four host adapters — deliberately the same shape as the
 * supervisor driver on the agent side. Each function below does registration
 * and placement chrome and NOTHING else; the thing being placed is always the
 * same ServerList component.
 *
 * 🚨 Not one of these may be a build-time dependency. Every host is resolved
 * at RUNTIME through its own registry, so the bundle is identical whether the
 * operator has all four installed or none, and importing a package that is not
 * there can never break the forum's whole JS bundle.
 */

type MakeContent = (host: string) => Mithril.Children;

/**
 * The other extensions' own registration queues: their contract, read at
 * runtime because neither is a build-time dependency of Garrison.
 */
const queues = globalThis as unknown as {
  BespokeWidgetQueue?: unknown[];
  PageBuilderBlockQueue?: unknown[];
};

const installed = (id: string) => !!flarum?.extensions && id in flarum.extensions;

export default function registerWidgetHosts(app: ForumApplication, makeContent: MakeContent): void {
  registerFofWidget(app as ForumApplication & WidgetsApp, makeContent);
  registerBespoke(makeContent);
  registerPageBuilder(makeContent);
}

function registerFofWidget(app: ForumApplication & WidgetsApp, makeContent: MakeContent): boolean {
  if (!hasFofWidgets()) return false;

  const Widgets = fof('common/extend/Widgets');
  const WidgetBase = fof('common/components/Widget');

  // Present but not resolvable means a version whose internals moved. Decline
  // quietly and let the stock sidebar carry it, rather than throwing out of an
  // initializer and taking every extension after this one down with it.
  if (!Widgets || !WidgetBase || !app.widgets) return false;

  class GarrisonServersWidget extends WidgetBase {
    className() {
      return 'GarrisonFofWidget';
    }

    icon() {
      return 'fas fa-tower-observation';
    }

    title() {
      return app.translator.trans('ernestdefoe-garrison.forum.title', {});
    }

    content() {
      return makeContent('fof');
    }
  }

  new Widgets()
    .add({
      key: 'garrisonServers',
      component: GarrisonServersWidget,
      isDisabled: () => !placed(app, 'ernestdefoe-garrison', 'garrisonServers'),
      isUnique: true,
      placement: 'end',
      position: 1,
    })
    .extend(app, 'ernestdefoe-garrison');

  return true;
}

function registerPageBuilder(makeContent: MakeContent): boolean {
  if (!installed('ernestdefoe-page-builder')) return false;

  (queues.PageBuilderBlockQueue ??= []).push({
    type: 'garrison-server-status',
    component: {
      view(vnode: Mithril.Vnode<{ block?: { settings?: { compact?: boolean } } }>) {
        const compact = !!vnode.attrs?.block?.settings?.compact;

        return <div className={'GarrisonPageBuilderBlock' + (compact ? ' is-compact' : '')}>{makeContent('page-builder')}</div>;
      },
    },
  });

  return true;
}

/**
 * Bespoke's widget definition: its own registry, so Garrison shows up in
 * Bespoke's layout editor like any of its built-in widgets.
 */
function registerBespoke(makeContent: MakeContent): boolean {
  if (!installed('ernestdefoe-bespoke')) return false;

  (queues.BespokeWidgetQueue ??= []).push({
    type: 'garrison-servers',
    label: 'ernestdefoe-garrison.forum.title',
    icon: 'fas fa-tower-observation',
    zones: ['sidebar', 'above-list', 'below-list', 'footer'],
    schema: [{ key: 'heading', type: 'text', label: 'ernestdefoe-garrison.forum.widget_heading', default: '' }],
    component: {
      view(vnode: Mithril.Vnode<{ settings?: { heading?: string } }>) {
        const heading = vnode.attrs?.settings?.heading;

        return (
          <div className="GarrisonBespokeWidget">
            {heading ? <h4 className="GarrisonSidebar-title">{heading}</h4> : null}
            {makeContent('bespoke')}
          </div>
        );
      },
    },
  });

  return true;
}
