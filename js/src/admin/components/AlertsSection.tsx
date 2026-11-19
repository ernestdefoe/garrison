import app from 'flarum/admin/app';
import Component, { type ComponentAttrs } from 'flarum/common/Component';
import type ExtensionPage from 'flarum/admin/components/ExtensionPage';
import humanTime from 'flarum/common/helpers/humanTime';

import { t } from '../text';

interface Verdict {
  state: 'ok' | 'stalled' | 'unknown';
  at: string | null;
}

interface Machinery {
  scheduler?: Verdict;
  queue?: Verdict;
}

interface AlertsSectionAttrs extends ComponentAttrs {
  page: ExtensionPage;
}

/**
 * Where alerts go, and whether they can get out at all.
 *
 * 🚨 The webhook first: an outage overnight is noticed by whoever has Discord
 * on their phone. Then the scheduler and the queue worker, MEASURED by
 * Garrison's heartbeat rather than inferred: a forum without either runs
 * nothing (or delivers nothing) while looking entirely normal. Two separate
 * verdicts, because they have two different fixes.
 */
export default class AlertsSection extends Component<AlertsSectionAttrs> {
  view() {
    const page = this.attrs.page;
    const machinery = app.forum.attribute<Machinery | undefined>('garrisonMachinery') || {};

    return (
      <section className="GarrisonAdmin-section">
        <h2>{t('alerts')}</h2>
        {(['scheduler', 'queue'] as const).map((what) => this.verdict(what, machinery[what]))}
        <div className="GarrisonAdmin-field">
          <label for="garrison-webhook">{t('webhook')}</label>
          <input
            id="garrison-webhook"
            className="FormControl"
            placeholder="https://discord.com/api/webhooks/…"
            bidi={page.setting('ernestdefoe-garrison.webhook_url')}
          />
          <span className="GarrisonAdmin-meta">{t('webhook_help')}</span>
        </div>
        {page.submitButton()}
      </section>
    );
  }

  /**
   * 🚨 Keyed and never null: an unkeyed null beside keyed siblings throws
   * inside Mithril's renderer and blanks the block. `unknown` is not a
   * warning (no tick has run yet), so it is drawn muted.
   */
  verdict(what: 'scheduler' | 'queue', status: Verdict | undefined) {
    const state = status?.state ?? 'unknown';
    const tone = { ok: 'ok', stalled: 'bad', unknown: 'muted' }[state];
    const key = `machinery.${what}.${state}`;

    return (
      <div className={'GarrisonAdmin-delivery GarrisonAdmin-delivery--' + tone} key={what}>
        <div className="GarrisonAdmin-delivery-headline">{t(key)}</div>
        {state === 'stalled' ? <div className="GarrisonAdmin-meta">{t(`machinery.${what}.stalled_help`)}</div> : null}
        {status?.at ? <div className="GarrisonAdmin-meta">{t('machinery.last', { when: humanTime(new Date(status.at)) })}</div> : null}
      </div>
    );
  }
}
