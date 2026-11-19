import Component, { type ComponentAttrs } from 'flarum/common/Component';
import Button from 'flarum/common/components/Button';

import { t } from '../text';

interface TokenNoticeAttrs extends ComponentAttrs {
  token: { name: string; token: string };
  ondismiss: () => void;
}

/**
 * 🚨 Shown once, and it says so. Nothing stores the plaintext token (only its
 * hash), so an operator who closes this without copying it has to pair again.
 */
export default class TokenNotice extends Component<TokenNoticeAttrs> {
  view() {
    const { token, ondismiss } = this.attrs;

    return (
      <div className="GarrisonAdmin-token Alert Alert--success">
        <h3>{t('token_heading', { name: token.name })}</h3>
        <p>{t('token_once')}</p>
        <code className="GarrisonAdmin-tokenValue">{token.token}</code>
        <p className="GarrisonAdmin-tokenHelp">{t('token_next')}</p>
        <Button className="Button" onclick={ondismiss}>
          {t('token_copied')}
        </Button>
      </div>
    );
  }
}
