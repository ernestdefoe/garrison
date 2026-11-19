import Component, { type ComponentAttrs } from 'flarum/common/Component';
import Button from 'flarum/common/components/Button';
import humanTime from 'flarum/common/helpers/humanTime';

import { slotFor } from '../slots';
import { extract, t } from '../text';
import { pairHost, unpairHost, type AdminData, type AgentRow } from '../data/adminData';

interface HostsSectionAttrs extends ComponentAttrs {
  data: AdminData;
  onpaired: (token: { name: string; token: string }) => void;
  onchange: () => void;
}

/** Paired hosts, and pairing another. */
export default class HostsSection extends Component<HostsSectionAttrs> {
  hostName = '';
  pairing = false;

  view() {
    const { data } = this.attrs;

    return (
      <section className="GarrisonAdmin-section">
        <h2>{t('hosts')}</h2>
        <div className="GarrisonAdmin-pair">
          <input
            className="FormControl"
            id="garrison-new-host"
            placeholder={extract(t('host_name_placeholder'))}
            value={this.hostName}
            oninput={(e: InputEvent) => {
              this.hostName = (e.target as HTMLInputElement).value;
            }}
          />
          <Button className="Button Button--primary" loading={this.pairing} disabled={!this.hostName} onclick={() => this.pair()}>
            {t('pair')}
          </Button>
        </div>
        {data.agents.length === 0 ? (
          <p className="GarrisonAdmin-empty">{t('no_hosts')}</p>
        ) : (
          <ul className="GarrisonAdmin-list">{data.agents.map((agent) => this.host(agent))}</ul>
        )}
      </section>
    );
  }

  /**
   * An agent that has gone quiet is itself an incident: it is how you find
   * out a host died rather than a game. Pro's per-host slot (provisioning)
   * goes here because an install lands on one machine.
   */
  host(agent: AgentRow) {
    const seen = agent.lastSeenAt ? t(agent.late ? 'host_late' : 'host_seen', { when: humanTime(new Date(agent.lastSeenAt)) }) : t('host_never');

    return (
      <li className="GarrisonAdmin-host" key={agent.id}>
        <div>
          <strong>{agent.name}</strong>
          <span className="GarrisonAdmin-meta">
            {seen}
            {agent.version ? ` · ${agent.version} · ${agent.os}/${agent.arch}` : ''}
            {agent.drivers.length ? ` · ${agent.drivers.join(', ')}` : ''}
          </span>
        </div>
        <Button className="Button Button--danger" onclick={() => this.unpair(agent)}>
          {t('unpair')}
        </Button>
        {slotFor('host', { agent, servers: this.attrs.data.servers, onchange: this.attrs.onchange })}
      </li>
    );
  }

  pair() {
    this.pairing = true;

    pairHost(this.hostName)
      .then((token) => {
        this.hostName = '';
        this.attrs.onpaired(token);
        this.attrs.onchange();
      })
      .catch(() => {
        // app.request already showed why (a name is required, or the host cap).
      })
      .finally(() => {
        this.pairing = false;
        m.redraw();
      });
  }

  /** Names what else goes: servers vanishing unexpectedly read as breakage. */
  unpair(agent: AgentRow) {
    if (!confirm(extract(t('unpair_confirm', { name: agent.name, count: agent.serverCount })))) return;

    unpairHost(agent).then(this.attrs.onchange, () => {
      // app.request already showed the error.
    });
  }
}
