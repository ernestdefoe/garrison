import app from 'flarum/admin/app';
import Component, { type ComponentAttrs } from 'flarum/common/Component';
import Button from 'flarum/common/components/Button';

import { t } from '../text';
import { iconOf, type ServerRow } from '../data/adminData';

interface ServerIconAttrs extends ComponentAttrs {
  server: ServerRow;
}

/** How often, and how many times, a queued logo fetch is looked for. */
const LOOK_EVERY_MS = 2000;
const LOOKS = 10;

/**
 * A server's image: the game's real logo fetched and KEPT here (never a
 * hotlink, which is somebody else's server deciding when your forum breaks),
 * an address to fetch from for games the catalogue lacks (Minecraft
 * included), or an upload.
 */
export default class ServerIcon extends Component<ServerIconAttrs> {
  fetching = false;
  urlDraft = '';

  view() {
    const server = this.attrs.server;

    return (
      <div className="GarrisonAdmin-icon">
        <div className="GarrisonAdmin-iconRow">
          {server.iconUrl ? <img className="GarrisonAdmin-iconPreview" src={server.iconUrl} alt="" /> : null}
          <div className="GarrisonAdmin-iconActions">
            {server.canFetchLogo ? (
              <Button className="Button" icon="fas fa-download" loading={this.fetching} onclick={() => this.fetchLogo()}>
                {t('fetch_logo')}
              </Button>
            ) : null}
            <label className="GarrisonAdmin-iconLabel">
              <span>{t('icon')}</span>
              <input
                type="file"
                accept="image/png,image/jpeg,image/gif,image/webp"
                onchange={(e: Event) => this.upload((e.target as HTMLInputElement).files?.[0])}
              />
            </label>
          </div>
        </div>
        {this.fromAddress()}
        <span className="GarrisonAdmin-meta">{server.canFetchLogo ? t('fetch_logo_help') : t('logo_url_help')}</span>
      </div>
    );
  }

  fromAddress() {
    const id = `garrison-${this.attrs.server.id}-logo-url`;

    return (
      <div className="GarrisonAdmin-iconUrl">
        <label for={id}>{t('logo_url')}</label>
        <div className="GarrisonAdmin-iconUrlRow">
          <input
            id={id}
            className="FormControl"
            placeholder="https://…"
            value={this.urlDraft}
            oninput={(e: InputEvent) => {
              this.urlDraft = (e.target as HTMLInputElement).value;
            }}
          />
          <Button className="Button" loading={this.fetching} disabled={!this.urlDraft} onclick={() => this.fetchLogo(this.urlDraft)}>
            {t('fetch')}
          </Button>
        </div>
      </div>
    );
  }

  /**
   * 🚨 The forum QUEUES the download and answers 202, so the new image is
   * looked for a few times before it is called a failure.
   */
  fetchLogo(url?: string) {
    const server = this.attrs.server;
    const before = server.iconUrl;
    this.fetching = true;

    const look = (left: number): Promise<void> =>
      iconOf(server).then((iconUrl) => {
        if (iconUrl && iconUrl !== before) return this.finish(iconUrl);
        if (left <= 0) return this.finish(null);

        return new Promise<void>((resolve) => setTimeout(resolve, LOOK_EVERY_MS)).then(() => look(left - 1));
      });

    app
      .request({
        method: 'POST',
        url: app.forum.attribute<string>('apiUrl') + `/garrison/admin/servers/${server.id}/fetch-icon`,
        body: url ? { url } : {},
      })
      .then(() => look(LOOKS))
      .catch(() => {
        // app.request already showed why; just stop the spinner.
        this.finish(undefined);
      });
  }

  /** null: looked and nothing came; undefined: the request itself failed. */
  finish(iconUrl: string | null | undefined) {
    this.fetching = false;

    if (iconUrl) {
      this.attrs.server.iconUrl = iconUrl;
      this.urlDraft = '';
    } else if (iconUrl === null) {
      app.alerts.show({ type: 'error' }, t('fetch_logo_failed'));
    }

    m.redraw();
  }

  upload(file: File | undefined) {
    if (!file) return;

    const body = new FormData();
    body.append('icon', file);

    app
      .request<{ iconUrl: string }>({
        method: 'POST',
        url: app.forum.attribute<string>('apiUrl') + `/garrison/admin/servers/${this.attrs.server.id}/icon`,
        serialize: (raw: FormData) => raw,
        body,
      })
      .then((res) => {
        this.attrs.server.iconUrl = res.iconUrl;
        m.redraw();
      })
      .catch(() => {
        // app.request already showed why the image was refused.
      });
  }
}
