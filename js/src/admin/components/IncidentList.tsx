import Component, { type ComponentAttrs } from 'flarum/common/Component';
import humanTime from 'flarum/common/helpers/humanTime';

import { t } from '../text';
import type { AdminData, IncidentRow } from '../data/adminData';

interface IncidentListAttrs extends ComponentAttrs {
  data: AdminData;
}

/**
 * What was tried and what happened, not just "it broke": "unready at 05:11,
 * restarted at 05:14, healthy at 05:16" is what lets an operator trust
 * automatic remediation.
 */
export default class IncidentList extends Component<IncidentListAttrs> {
  view() {
    const incidents = this.attrs.data.incidents;

    return (
      <section className="GarrisonAdmin-section">
        <h2>{t('incidents')}</h2>
        {incidents.length === 0 ? (
          <p className="GarrisonAdmin-empty">{t('no_incidents')}</p>
        ) : (
          <ul className="GarrisonAdmin-incidents">{incidents.map((incident) => this.incident(incident))}</ul>
        )}
      </section>
    );
  }

  incident(incident: IncidentRow) {
    const server = this.attrs.data.servers.find((s) => s.id === incident.serverId);

    return (
      <li className={'GarrisonAdmin-incident is-' + incident.status} key={incident.id}>
        <div className="GarrisonAdmin-incidentHead">
          <strong>{server ? server.name : '#' + incident.serverId}</strong>
          <span className="GarrisonAdmin-meta">
            {incident.status} · {incident.startedAt ? humanTime(new Date(incident.startedAt)) : ''}
            {incident.restarts ? [' · ', t('incident_restarts', { count: incident.restarts })] : null}
          </span>
        </div>
        <div className="GarrisonAdmin-incidentCause">{incident.cause}</div>
        {incident.actions.length ? (
          <ol className="GarrisonAdmin-incidentActions">
            {incident.actions.map((action, n) => (
              <li key={n}>{action.what}</li>
            ))}
          </ol>
        ) : null}
      </li>
    );
  }
}
