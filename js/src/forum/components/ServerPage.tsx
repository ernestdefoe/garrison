import app from 'flarum/forum/app';
import Page from 'flarum/common/components/Page';
import LinkButton from 'flarum/common/components/LinkButton';
import LoadingIndicator from 'flarum/common/components/LoadingIndicator';
import type Mithril from 'mithril';

import Console from './Console';
import ServerControls from './ServerControls';
import { stateLabel, transOrNull } from '../format';
import { serverMark } from '../marks';
import { panelsFor } from '../panels';
import { byId, isLoaded, lastError, subscribe } from '../store';
import type { GarrisonServerRow } from '../types';
import { fact, factRows, healthBanner, staleNote } from './serverParts';

const tr = (key: string, params: Record<string, unknown> = {}) => app.translator.trans('ernestdefoe-garrison.forum.' + key, params);

/**
 * One server, in full, at a URL of its own.
 *
 * 🚨 A URL of its own is the point, not a nicer layout.
 *
 * Everything on this page could be squeezed onto a card, and some of it is.
 * What a card cannot do is be linked to. An alert that says "Shattered Pact
 * stopped accepting players" and links to a list of eleven servers has handed
 * its reader a search task at the moment they are least able to do one; the
 * email that arrives at 3am has to open the thing it is about. The same goes
 * for the link somebody pastes into a staff channel.
 *
 * It also has room for the two things a card genuinely cannot carry: the
 * backups panel — which until now had no reader at all, despite a fully
 * tested engine behind it — and a console with enough height to read.
 */
export default class ServerPage extends Page {
  unsubscribe: (() => void) | null = null;
  id = '';

  oninit(vnode: Mithril.Vnode) {
    super.oninit(vnode);
    this.id = m.route.param('id');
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
      <div className="GarrisonPage GarrisonServerPage IndexPage">
        <div className="container">
          <div className="sideNavContainer">
            <div className="IndexPage-results sideNavOffset">{this.body()}</div>
          </div>
        </div>
      </div>
    );
  }

  /**
   * 🚨 Every block is keyed and nulls are filtered out: Mithril counts a
   * `null` as UNKEYED, and one beside keyed siblings throws inside the
   * renderer, blanking the page (a healthy server has no health block, so
   * this once broke exactly the commonest case).
   *
   * The console is FREE and sits above whatever garrison-pro adds; pro's
   * panels come last, and on a free install there are none, with no locked
   * placeholder or upsell in their place.
   */
  body(): Mithril.Children {
    if (!isLoaded()) return <LoadingIndicator />;

    const s = byId(this.id);

    if (!s) return this.missing();

    app.setTitle(s.name);

    const running = s.state === 'running';

    return [
      this.back(),
      this.head(s),
      healthBanner(s, running, 'health'),
      this.players(s, running),
      this.join(s),
      <dl className="GarrisonServerPage-facts" key="facts">
        {factRows(s, running)}
        {fact('game', s.gameName || s.game)}
      </dl>,
      s.canConsole ? <Console server={s} tall={true} key="console" /> : null,
      ...panelsFor(s),
    ].filter(Boolean);
  }

  /**
   * 🚨 "Not here", the same whether the server was deleted, belongs to an
   * unpaired host, or is not visible to this person: telling those apart
   * would let a member enumerate private servers by id.
   */
  missing() {
    return (
      <div className="GarrisonServerPage-missing">
        <p>{tr(lastError() ? 'unreachable' : 'server_not_here')}</p>
        <LinkButton href={app.route('garrison')} className="Button">
          {tr('back_to_all')}
        </LinkButton>
      </div>
    );
  }

  back() {
    return (
      <nav className="GarrisonServerPage-back" key="back">
        <LinkButton href={app.route('garrison')} className="Button Button--link" icon="fas fa-chevron-left">
          {tr('back_to_all')}
        </LinkButton>
      </nav>
    );
  }

  head(s: GarrisonServerRow) {
    const stale = s.stale || s.agentLate;

    return (
      <header className={'GarrisonServerPage-head' + (stale ? ' GarrisonServerPage-head--stale' : '')} key="head">
        <span className="GarrisonServerPage-mark">{serverMark(s, 48)}</span>
        <div className="GarrisonServerPage-identity">
          <h1 className="GarrisonServerPage-name">{s.name}</h1>
          <div className="GarrisonServerPage-state">
            <span className={`GarrisonServer-state GarrisonServer-state--${s.state}`} aria-hidden="true" />
            {stateLabel(s.state)}
            {stale ? <span className="GarrisonServerPage-staleNote">{staleNote(s)}</span> : null}
          </div>
        </div>
        <ServerControls server={s} />
      </header>
    );
  }

  /**
   * Who is in the game right now, by name: the thing a forum can do that a
   * standalone panel cannot, since the people in it are often the readers.
   * Drawn only where the server reports names; "nobody online" for a busy
   * server whose operator never configured it would be worse than silence.
   */
  players(s: GarrisonServerRow, running: boolean) {
    if (!running || !s.playersNames) return null;

    if (s.playersNames.length === 0) {
      return (
        <p className="GarrisonPlayers GarrisonPlayers--empty" key="players">
          {tr('playing.nobody')}
        </p>
      );
    }

    return (
      <div className="GarrisonPlayers" key="players">
        <h3>{tr('playing.title', { count: s.playersNames.length })}</h3>
        <ul className="GarrisonPlayers-list">
          {s.playersNames.map((name) => (
            <li className="GarrisonPlayers-player" key={name}>
              {name}
            </li>
          ))}
        </ul>
      </div>
    );
  }

  /**
   * How to get in, with the game's own steps FIRST: somebody who knows the
   * game reads past them, and somebody who does not is who this is for. The
   * address hint is a PLACEHOLDER, never a guessed address; the usual port is
   * offered where the operator published none.
   */
  join(s: GarrisonServerRow) {
    const address = s.joinAddress || tr('join_address_placeholder');
    const steps = s.game ? transOrNull(`ernestdefoe-garrison.forum.connect.${s.game}`, { address: <code>{address}</code> }) : null;

    if (!steps && !s.joinAddress && !s.joinCode && !s.joinPassword) return null;

    return (
      <div className="GarrisonServerPage-join" key="join">
        <h3>{tr('join')}</h3>
        {steps ? <p className="GarrisonServerPage-connect">{steps}</p> : null}
        <dl>
          {s.joinAddress ? fact('join_address', <code>{s.joinAddress}</code>, '') : null}
          {s.joinPassword ? fact('join_password', <code>{s.joinPassword}</code>, '') : null}
          {s.joinCode ? fact('join_code_label', <code>{s.joinCode}</code>, '') : null}
        </dl>
        {!s.joinAddress && s.defaultPort ? <p className="GarrisonServerPage-portHint">{tr('join_usual_port', { port: s.defaultPort })}</p> : null}
        {!s.joinAddress && !s.joinCode ? <p className="GarrisonServerPage-joinMissing">{tr('join_no_details')}</p> : null}
      </div>
    );
  }
}
