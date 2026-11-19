import app from 'flarum/admin/app';
import type Mithril from 'mithril';

/** An admin string under `ernestdefoe-garrison.admin.*`. */
export function t(key: string, params: Record<string, unknown> = {}): Mithril.Children {
  return app.translator.trans('ernestdefoe-garrison.admin.' + key, params);
}

export { extract } from '../common/text';
