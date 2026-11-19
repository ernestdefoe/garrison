import Component, { type ComponentAttrs } from 'flarum/common/Component';
import Select from 'flarum/common/components/Select';
import type ExtensionPage from 'flarum/admin/components/ExtensionPage';

import { extract, t } from '../text';
import type { ServerRow } from '../data/adminData';

interface FreeEditionSectionAttrs extends ComponentAttrs {
  page: ExtensionPage;
  servers: ServerRow[];
}

/**
 * Which server the free edition covers (src/Entitled.php). Shown only while
 * garrison-pro is not enabled; it matters most the day pro is removed, when an
 * operator with several servers must say which one stays live.
 */
export default class FreeEditionSection extends Component<FreeEditionSectionAttrs> {
  view() {
    const { page, servers } = this.attrs;
    const setting = page.setting('ernestdefoe-garrison.entitled_server_id');
    const options: Record<string, string> = { '': extract(t('free_edition_oldest')) };

    // String keys ("s12"), mapped back on change: integer-like keys would be
    // re-sorted by JavaScript and the default would end up last.
    servers.forEach((s) => (options['s' + s.id] = s.name));

    return (
      <section className="GarrisonAdmin-section">
        <h2>{t('free_edition')}</h2>
        <p className="GarrisonAdmin-meta">{t('free_edition_help')}</p>
        <div className="GarrisonAdmin-field">
          <Select options={options} value={setting() ? 's' + setting() : ''} onchange={(value: string) => setting(value.replace(/^s/, ''))} />
        </div>
        {page.submitButton()}
      </section>
    );
  }
}
