import { __, sprintf } from '@common/helpers/i18nwrap'
import useRestoreAction from '@pages/Backups/data/useRestoreAction'
import useRestoreState from '@pages/Backups/data/useRestoreState'
import { Alert, Button, Flex, Popconfirm, Space } from 'antd'

import notifyFailure from './notifyFailure'

/** The warnings of the restore, and how many more there are than the server kept. */
function WarningList({ warnings, total }: { warnings: string[]; total: number }) {
  if (warnings.length === 0) {
    return null
  }

  return (
    <>
      <ul style={{ margin: 0, paddingInlineStart: 20 }}>
        {warnings.map(warning => (
          <li key={warning}>{warning}</li>
        ))}
      </ul>
      {total > warnings.length && sprintf(__('And %s more.'), String(total - warnings.length))}
    </>
  )
}

/** Asks the admin to check the restored site, then keep it or undo the restore. */
export default function RestoreDecision() {
  const { job, warnings } = useRestoreState()
  const { runAction, pendingAction } = useRestoreAction()

  if (job?.status !== 'waiting') {
    return null
  }

  return (
    <Flex vertical gap={8}>
      <Alert
        type="info"
        showIcon
        title={__(
          'The restore is done. Check your site, then keep the restored site or undo the restore.'
        )}
        description={<WarningList warnings={warnings} total={job.warningCount} />}
      />
      <Space>
        <Button
          type="primary"
          loading={pendingAction === 'restore/keep'}
          onClick={() => runAction({ action: 'restore/keep' }).then(notifyFailure)}
        >
          {__('Keep restored site')}
        </Button>
        <Popconfirm
          title={__(
            'Undo the restore? The site is paused while the old database and files are put back.'
          )}
          okText={__('Yes, undo')}
          cancelText={__('No')}
          okButtonProps={{ danger: true, loading: pendingAction === 'restore/undo' }}
          onConfirm={() => runAction({ action: 'restore/undo' }).then(notifyFailure)}
        >
          <Button danger>{__('Undo restore')}</Button>
        </Popconfirm>
      </Space>
    </Flex>
  )
}
