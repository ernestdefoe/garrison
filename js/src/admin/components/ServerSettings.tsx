import Component, { type ComponentAttrs } from 'flarum/common/Component';
import Button from 'flarum/common/components/Button';
import Switch from 'flarum/common/components/Switch';

import { slotFor } from '../slots';
import { t } from '../text';
import { saveServer, type AdminData, type ServerChanges, type ServerRow } from '../data/adminData';
import ServerIcon from './ServerIcon';

interface ServerSettingsAttrs extends ComponentAttrs {
  server: ServerRow;
  data: AdminData;
  onchange: () => void;
}

type TextKey = 'name' | 'joinAddress' | 'joinPassword' | 'joinCode';

/** One server's settings: only what an operator owns. */
export default class ServerSettings extends Component<ServerSettingsAttrs> {
  view() {
    const { server, data, onchange } = this.attrs;

    return (
      <div className="GarrisonAdmin-server">
        <div className="GarrisonAdmin-serverHead">
          <strong>{server.name}</strong>
          <span className="GarrisonAdmin-meta">
            {server.ref} · {server.driver}
            {server.game ? ` · ${server.game}` : ''}
          </span>
        </div>
        {this.attention()}
        <div className="GarrisonAdmin-fields">
          {this.text('name', 'field_name')}
          {this.text('joinAddress', 'field_join_address')}
          {this.text('joinPassword', 'field_join_password')}
          {this.text('joinCode', 'field_join_code')}
        </div>
        {this.backupInterval()}
        {/* Pro's schedules sit below the interval: two answers to one question. */}
        {slotFor('server', { server, schedules: data.schedules, identities: data.identities, onchange })}
        {this.toggles()}
        <ServerIcon server={server} />
      </div>
    );
  }

  /**
   * 🚨 The only way needs_attention is ever cleared. The ladder does not
   * re-arm itself: it stopped because restarting did not help.
   */
  attention() {
    if (!this.attrs.server.needsAttention) return null;

    return (
      <div className="GarrisonAdmin-attention">
        <span>{t('attention')}</span>
        <Button className="Button" onclick={() => this.save({ clearAttention: true }).then(this.attrs.onchange)}>
          {t('clear_attention')}
        </Button>
      </div>
    );
  }

  text(key: TextKey, label: string) {
    const server = this.attrs.server;
    const id = `garrison-${server.id}-${key}`;

    return (
      <div className="GarrisonAdmin-field">
        <label for={id}>{t(label)}</label>
        <input
          id={id}
          className="FormControl"
          value={server[key] || ''}
          oninput={(e: InputEvent) => {
            server[key] = (e.target as HTMLInputElement).value;
          }}
          onblur={() => this.save({ [key]: server[key] })}
        />
      </div>
    );
  }

  backupInterval() {
    const server = this.attrs.server;

    return (
      <div className="GarrisonAdmin-field">
        <label for={`garrison-${server.id}-backup`}>{t('backup_every')}</label>
        <input
          id={`garrison-${server.id}-backup`}
          className="FormControl"
          type="number"
          min="0"
          max="720"
          value={server.backupEveryHours}
          oninput={(e: InputEvent) => {
            server.backupEveryHours = Number((e.target as HTMLInputElement).value) || 0;
          }}
          onblur={() => this.save({ backupEveryHours: server.backupEveryHours })}
        />
        <span className="GarrisonAdmin-meta">{t('backup_every_help')}</span>
      </div>
    );
  }

  toggles() {
    const server = this.attrs.server;
    const toggle = (key: 'isPublic' | 'autoRemediate', label: string) => (
      <Switch
        state={server[key]}
        onchange={(value: boolean) => {
          server[key] = value;
          this.save({ [key]: value });
        }}
      >
        {t(label)}
      </Switch>
    );

    return (
      <div className="GarrisonAdmin-toggles">
        {toggle('isPublic', 'public')}
        {toggle('autoRemediate', 'auto_remediate')}
      </div>
    );
  }

  save(changes: ServerChanges): Promise<unknown> {
    return saveServer(this.attrs.server, changes).catch(() => {
      // app.request already showed why the change was refused.
    });
  }
}
