import app from 'flarum/forum/app';
import Link from 'flarum/common/components/Link';
import Page from 'flarum/common/components/Page';
import Button from 'flarum/common/components/Button';
import LoadingIndicator from 'flarum/common/components/LoadingIndicator';
import type Mithril from 'mithril';

import { extract } from '../../common/text';
import Console from './Console';
import ServerControls from './ServerControls';
import { stateLabel } from '../format';
import { factRows, healthBanner, staleNote } from './serverParts';
import { serverMark } from '../marks';
import { all, isLoaded, lastError, subscribe } from '../store';
import type { GarrisonServerRow } from '../types';

const tr = (key: string, params: Record<string, unknown> = {}) => app.translator.trans('ernestdefoe-garrison.forum.' + key, params);

/**
 * The status page: every server, in full.
 *
 * 🚨 Reads the SAME store as the sidebar widget and every other host adapter.
 * If this page fetched its own copy, a forum with the widget in the sidebar
 * and this page open would make two requests where one will do — and the
 * pattern, repeated per widget, is what once exhausted a database connection
 * cap and took a whole forum down.
 */
export default class ServersPage extends Page {
  unsubscribe: (() => void) | null = null;
  openConsole: number | null = null;

  oninit(vnode: Mithril.Vnode) {
    super.oninit(vnode);
    app.history.push('garrison', extract(tr('title')));
  }

  oncreate(vnode: Mithril.VnodeDOM) {
    super.oncreate(vnode);
    this.unsubscribe = subscribe(() => {});
  }

  onremove(vnode: Mithril.VnodeDOM) {
    super.onremove(vnode);
    if (this.unsubscribe) this.unsubscribe();
  }

  view() {
    return (
      <div className="GarrisonPage IndexPage">
        <div className="container">
          <div className="sideNavContainer">
            <div className="IndexPage-results sideNavOffset">
              <h2 className="GarrisonPage-title">{tr('title')}</h2>
              {this.body()}
            </div>
          </div>
        </div>
      </div>
    );
  }

  body() {
    if (!isLoaded()) return <LoadingIndicator />;

    const servers = all();

    if (!servers.length) {
      return <p className="GarrisonPage-empty">{tr(lastError() ? 'unreachable' : 'no_servers')}</p>;
    }

    return <ul className="GarrisonCards">{servers.map((s) => this.card(s))}</ul>;
  }

  /**
   * 🚨 Staleness is said out loud, above everything else on the card:
   * "running, last heard from 40 minutes ago" is a different fact from
   * "running", and showing the second when it means the first is how a
   * twenty-hour outage goes unnoticed.
   */
  card(s: GarrisonServerRow) {
    const stale = s.stale || s.agentLate;
    const running = s.state === 'running';

    return (
      <li className={'GarrisonCard' + (stale ? ' GarrisonCard--stale' : '')} key={s.id}>
        {this.cardHead(s)}
        {stale ? <p className="GarrisonCard-stale">{staleNote(s)}</p> : null}
        {healthBanner(s, running)}
        <dl className="GarrisonCard-facts">{factRows(s, running)}</dl>
        {s.canConsole ? this.console(s) : null}
        {this.join(s)}
      </li>
    );
  }

  /** The name is the link: it is what the eye is already on. */
  cardHead(s: GarrisonServerRow) {
    return (
      <div className="GarrisonCard-head">
        <span className={`GarrisonServer-state GarrisonServer-state--${s.state}`} aria-hidden="true" />
        <span className="GarrisonCard-mark">{serverMark(s, 26)}</span>
        <h3 className="GarrisonCard-name">
          <Link href={app.route('garrison.server', { id: String(s.id) })}>{s.name}</Link>
        </h3>
        <span className="GarrisonCard-state">{stateLabel(s.state)}</span>
        <ServerControls server={s} />
      </div>
    );
  }

  /** One console open at a time; closing it unmounts it, which stops its polling. */
  console(s: GarrisonServerRow) {
    const open = this.openConsole === s.id;

    return (
      <div className="GarrisonCard-console">
        <Button
          className="Button Button--link GarrisonCard-consoleToggle"
          icon={open ? 'fas fa-caret-down' : 'fas fa-caret-right'}
          onclick={() => (this.openConsole = open ? null : s.id)}
        >
          {tr('console')}
        </Button>
        {open ? <Console server={s} /> : null}
      </div>
    );
  }

  join(s: GarrisonServerRow) {
    if (!s.joinAddress && !s.joinCode) return null;

    return (
      <div className="GarrisonCard-join">
        <span className="GarrisonCard-joinLabel">{tr('join')}</span>
        {s.joinAddress ? <code className="GarrisonCard-joinValue">{s.joinAddress}</code> : null}
        {s.joinCode ? <code className="GarrisonCard-joinValue">{tr('join_code', { code: s.joinCode })}</code> : null}
      </div>
    );
  }
}
