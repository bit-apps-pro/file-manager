import { __, sprintf } from '@common/helpers/i18nwrap'
import { type RestoreTarget } from '@pages/Backups/BackupTypes'
import useRestoreAction from '@pages/Backups/data/useRestoreAction'
import useRestoreState from '@pages/Backups/data/useRestoreState'
import { Alert, Button, Space } from 'antd'

import { formatSize } from './backupFormat'
import notifyFailure from './notifyFailure'

/** Shows a restore that an AI tool asked for, while no restore is active, with Review and Reject. */
export default function RestoreRequestBanner({
  onReview
}: {
  onReview: (target: RestoreTarget) => void
}) {
  const { request, active } = useRestoreState()
  const { runAction, pendingAction } = useRestoreAction()

  if (request === null || active) {
    return null
  }

  return (
    <Alert
      type="warning"
      showIcon
      title={sprintf(
        __('An AI tool asked to restore the backup from %1$s (%2$s).'),
        new Date(request.createdAt).toLocaleString(),
        formatSize(request.size)
      )}
      action={
        <Space>
          <Button
            size="small"
            type="primary"
            onClick={() =>
              onReview({ driveId: request.driveId, backupId: request.backupId, fromRequest: true })
            }
          >
            {__('Review and restore')}
          </Button>
          <Button
            size="small"
            danger
            loading={pendingAction === 'restore/request/reject'}
            onClick={() => runAction({ action: 'restore/request/reject' }).then(notifyFailure)}
          >
            {__('Reject')}
          </Button>
        </Space>
      }
    />
  )
}
