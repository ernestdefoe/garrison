import app from 'flarum/forum/app';
import Component, { type ComponentAttrs } from 'flarum/common/Component';
import Button from 'flarum/common/components/Button';
import LoadingIndicator from 'flarum/common/components/LoadingIndicator';
import type Mithril from 'mithril';

import { extract } from '../../common/text';
import { command } from '../store';
import type { GarrisonServerRow } from '../types';

interface ConsoleAttrs extends ComponentAttrs {
  server: GarrisonServerRow;
  /** The per-server page's taller console: a CSS modifier, not an inline height, so phones can still restyle it. */
  tall?: boolean;
}

interface ConsoleLine {
  id: number;
  at: string;
  text: string;
  stderr: boolean;
}

interface ConsoleLineDocument {
  data: Array<{ id: string; attributes: Omit<ConsoleLine, 'id'> }>;
}

/** Lines kept in the browser: a console open for an hour must not grow without bound. */
const KEEP_LINES = 2000;
const POLL_MS = 5000;

const tr = (key: string) => app.translator.trans('ernestdefoe-garrison.forum.' + key, {});

/**
 * A server's console.
 *
 * 🚨 Polls only while it is OPEN, and stops the moment it closes. A console
 * left running behind a collapsed panel is a request every few seconds for as
 * long as the tab exists — on a forum that is per visitor, which is how a
 * panel becomes the busiest thing on the site.
 */
export default class Console extends Component<ConsoleAttrs> {
  lines: ConsoleLine[] = [];
  loading = true;
  sending = false;
  draft = '';
  since = 0;
  timer: ReturnType<typeof setInterval> | null = null;
  pinned = true;
  scroller: HTMLElement | null = null;

  oncreate(vnode: Mithril.VnodeDOM<ConsoleAttrs, this>) {
    super.oncreate(vnode);

    this.scroller = vnode.dom.querySelector<HTMLElement>('.GarrisonConsole-out');
    this.poll();
    // A background tab is not reading, so it does not ask; the next tick after
    // it is shown catches up from `since`.
    this.timer = setInterval(() => {
      if (!document.hidden) this.poll();
    }, POLL_MS);
  }

  onremove(vnode: Mithril.VnodeDOM<ConsoleAttrs, this>) {
    super.onremove(vnode);
    if (this.timer) clearInterval(this.timer);
  }

  /** 🚨 Auto-scroll only when the reader is already at the bottom: somebody scrolled up is reading. */
  onupdate() {
    if (this.pinned && this.scroller) {
      this.scroller.scrollTop = this.scroller.scrollHeight;
    }
  }

  /**
   * The first read takes the most recent lines (newest first, then reversed:
   * the bottom of a console is where the interesting part is); later reads
   * take only what came after the last line already shown.
   */
  poll(): Promise<void> {
    const params = this.since
      ? `filter[server]=${this.attrs.server.id}&filter[since]=${this.since}&sort=id&page[limit]=500`
      : `filter[server]=${this.attrs.server.id}&sort=-id&page[limit]=200`;

    return app
      .request<ConsoleLineDocument>({ method: 'GET', url: app.forum.attribute<string>('apiUrl') + '/garrison-console-lines?' + params })
      .then((res) => {
        const fresh = res.data.map((r) => ({ ...r.attributes, id: Number(r.id) }));

        if (!this.since) fresh.reverse();

        if (fresh.length) {
          this.lines = this.lines.concat(fresh).slice(-KEEP_LINES);
          this.since = fresh[fresh.length - 1].id;
        }
      })
      .catch(() => {
        // app.request already showed the error; the console keeps what it has.
      })
      .finally(() => {
        this.loading = false;
        m.redraw();
      });
  }

  view() {
    return (
      <div className={'GarrisonConsole' + (this.attrs.tall ? ' GarrisonConsole--tall' : '')}>
        <div
          className="GarrisonConsole-out"
          onscroll={(e: Event) => {
            const el = e.target as HTMLElement;
            this.pinned = el.scrollHeight - el.scrollTop - el.clientHeight < 40;
          }}
        >
          {this.output()}
        </div>
        {this.canSend() ? this.form() : null}
      </div>
    );
  }

  /** Sending a console line needs control AND console (see Dispatcher::abilitiesFor). */
  canSend(): boolean {
    return this.attrs.server.canControl && this.attrs.server.canConsole;
  }

  output(): Mithril.Children {
    if (this.loading) return <LoadingIndicator display="inline" size="small" />;
    if (this.lines.length === 0) return <p className="GarrisonConsole-empty">{tr('console_empty')}</p>;

    return this.lines.map((l) => (
      <div className={'GarrisonConsole-line' + (l.stderr ? ' is-stderr' : '')} key={l.id}>
        {l.text}
      </div>
    ));
  }

  form() {
    return (
      <form
        className="GarrisonConsole-send"
        onsubmit={(e: SubmitEvent) => {
          e.preventDefault();
          this.send();
        }}
      >
        <input
          className="FormControl"
          placeholder={extract(tr('console_placeholder'))}
          value={this.draft}
          disabled={this.sending}
          oninput={(e: InputEvent) => {
            this.draft = (e.target as HTMLInputElement).value;
          }}
        />
        <Button className="Button" type="submit" loading={this.sending} disabled={!this.draft}>
          {tr('console_send')}
        </Button>
      </form>
    );
  }

  send(): void {
    const line = this.draft.trim();

    if (!line) return;

    this.sending = true;

    command(this.attrs.server.id, 'console.send', { line })
      .then(() => {
        this.draft = '';
        this.sending = false;
        // 🚨 Do NOT echo the command locally. The server will print it when it
        // actually runs it — and if it never does, an echo would have shown
        // the operator a command that did nothing as though it had worked.
        m.redraw();
      })
      .catch(() => {
        this.sending = false;
        m.redraw();
      });
  }
}
