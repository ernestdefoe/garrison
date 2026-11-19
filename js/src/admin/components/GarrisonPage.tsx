import app from 'flarum/admin/app';
import ExtensionPage from 'flarum/admin/components/ExtensionPage';
import LoadingIndicator from 'flarum/common/components/LoadingIndicator';
import type Mithril from 'mithril';

import { slotFor } from '../slots';
import { t } from '../text';
import { loadAdminData, type AdminData } from '../data/adminData';
import TokenNotice from './TokenNotice';
import AlertsSection from './AlertsSection';
import HostsSection from './HostsSection';
import ServerSettings from './ServerSettings';
import IncidentList from './IncidentList';
import FreeEditionSection from './FreeEditionSection';

/**
 * The admin screen: pair hosts, and set the things an operator owns.
 *
 * 🚨 It never edits what the AGENT reports (state, health, driver, ref): those
 * are facts from the host, and the server resource does not accept them.
 */
export default class GarrisonPage extends ExtensionPage {
  data: AdminData | null = null;
  loading = true;
  newToken: { name: string; token: string } | null = null;

  oninit(vnode: Mithril.Vnode) {
    super.oninit(vnode);
    this.load();
  }

  load(): Promise<void> {
    return loadAdminData()
      .then((data) => {
        this.data = data;
      })
      .catch(() => {
        // app.request already showed the error; the page says it could not load.
      })
      .finally(() => {
        this.loading = false;
        m.redraw();
      });
  }

  content() {
    if (this.loading) return <LoadingIndicator />;
    if (!this.data) return <p className="GarrisonAdmin-error">{t('load_failed')}</p>;

    const data = this.data;
    const reload = () => this.load();

    return (
      <div className="GarrisonAdmin ExtensionPage-settings">
        <div className="container">
          {this.newToken ? <TokenNotice token={this.newToken} ondismiss={() => (this.newToken = null)} /> : null}
          <AlertsSection page={this} />
          <HostsSection data={data} onpaired={(token: { name: string; token: string }) => (this.newToken = token)} onchange={reload} />
          {data.servers.length ? (
            <section className="GarrisonAdmin-section">
              <h2>{t('servers')}</h2>
              {data.servers.map((server) => (
                <ServerSettings key={server.id} server={server} data={data} onchange={reload} />
              ))}
            </section>
          ) : null}
          {slotFor('page', { identities: data.identities, servers: data.servers, onchange: reload })}
          {'ernestdefoe-garrison-pro' in flarum.extensions ? null : <FreeEditionSection page={this} servers={data.servers} />}
          <IncidentList data={data} />
        </div>
      </div>
    );
  }
}
