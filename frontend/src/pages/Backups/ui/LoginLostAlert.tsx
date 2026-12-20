import { __ } from '@common/helpers/i18nwrap'
import config from '@config/config'
import { Alert } from 'antd'

/** Asks to log in again, as after a restore or its undo puts back another users table. */
export default function LoginLostAlert() {
  return (
    <Alert
      type="warning"
      showIcon
      title={__('Log in again to see the restore.')}
      action={<a href={config.LOGIN_URL}>{__('Log in')}</a>}
    />
  )
}
