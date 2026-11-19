import app from 'flarum/admin/app';

import { registerEditorWidgets, type WidgetsApp } from '../common/fofWidgets';

/*
 * 🚨 `export { default as extend }`, NOT `export * from './extend'`: `export *`
 * does not re-export a default, and Flarum would never see the extenders (the
 * page would say "This extension has no settings").
 */
export { default as extend } from './extend';

// garrison-pro registers its admin components through this
// (`ext:ernestdefoe/garrison/admin/api`).
export { default as api } from './api';

app.initializers.add('ernestdefoe-garrison', () => {
  // FoF's layout editor lists only widgets the admin registers too.
  registerEditorWidgets(app as typeof app & WidgetsApp, 'ernestdefoe-garrison', [
    { key: 'garrisonServers', icon: 'fas fa-tower-observation', title: () => app.translator.trans('ernestdefoe-garrison.admin.widgets.servers') },
  ]);
});
