import app from 'flarum/forum/app';
import Component, { type ComponentAttrs } from 'flarum/common/Component';
import Button from 'flarum/common/components/Button';

import { extract } from '../../common/text';
import { command } from '../store';
import type { GarrisonServerRow } from '../types';

interface ServerControlsAttrs extends ComponentAttrs {
  server: GarrisonServerRow;
}

type Verb = 'server.start' | 'server.restart' | 'server.stop';

/**
 * Start / stop / restart for one server.
 *
 * 🚨 Two rules govern everything in this file, and both are about not lying to
 * the person pressing the button.
 *
 * 1. A control that cannot do anything is not shown. No Stop on a stopped
 *    server, no Start on a running one. A greyed-out or no-op button is the
 *    commonest bug in this whole family of software: it looks built, it is
 *    worded, it is styled, and it does nothing.
 *
 * 2. The button reports QUEUED, not done. The forum hands the command to a
 *    long-polling agent which has up to a poll window to pick it up, so
 *    flipping the row to "Running" on click would be a guess — and would look
 *    exactly like success on a host that is asleep.
 */
export default class ServerControls extends Component<ServerControlsAttrs> {
  pending: Verb | null = null;
  failed: string | null = null;

  view() {
    const server = this.attrs.server;

    if (!server.canControl) return null;

    const running = server.state === 'running';
    const busy = server.state === 'starting' || server.state === 'stopping';

    return (
      <div className="GarrisonControls">
        {this.failed ? <span className="GarrisonControls-error">{this.failed}</span> : null}

        {/* No Start on something already up, and nothing at all mid-transition. */}
        {!running && !busy ? this.button('server.start', 'fas fa-play', 'start') : null}

        {running && !busy ? this.button('server.restart', 'fas fa-rotate', 'restart') : null}
        {running && !busy ? this.button('server.stop', 'fas fa-stop', 'stop', true) : null}
      </div>
    );
  }

  button(verb: Verb, icon: string, key: string, confirm = false) {
    const label = extract(app.translator.trans(`ernestdefoe-garrison.forum.action.${key}`, {}));

    return Button.component(
      {
        className: 'Button Button--icon GarrisonControls-button',
        icon,
        title: label,
        'aria-label': label,
        loading: this.pending === verb,
        disabled: this.pending !== null,
        onclick: () => this.run(verb, confirm),
      },
      ''
    );
  }

  run(verb: Verb, confirm: boolean) {
    const server = this.attrs.server;

    // 🚨 Stopping a server throws people out of a game. Worth one question —
    // and worth naming the server, because a panel with several rows is
    // exactly where somebody clicks the wrong one.
    if (confirm) {
      const question = app.translator.trans('ernestdefoe-garrison.forum.confirm_stop', {
        name: server.name,
      });

      if (!window.confirm(extract(question))) return;
    }

    this.pending = verb;
    this.failed = null;

    command(server.id, verb)
      .then(() => {
        // Left pending on purpose. The row clears it when the agent's next
        // report actually changes the state, so the spinner means "waiting for
        // the host", which is the truth.
        setTimeout(() => {
          this.pending = null;
          m.redraw();
        }, 8000);
      })
      .catch((e: unknown) => {
        this.pending = null;
        this.failed = readError(e);
        m.redraw();
      });
  }
}

/** Flatten a translator result to a plain string for window.confirm. */
/** The server's own reason when it gave one, else a generic line. */
function readError(e: unknown): string {
  const detail = (e as { response?: { errors?: Array<{ detail?: string; code?: string }> } })?.response?.errors?.[0];

  return detail?.detail || detail?.code || extract(app.translator.trans('ernestdefoe-garrison.forum.action_failed', {}));
}
