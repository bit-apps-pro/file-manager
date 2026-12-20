import { __, sprintf } from '@common/helpers/i18nwrap'
import config from '@config/config'
import { type RestoreJob, type RestorePhase, type RestoreStatus } from '@pages/Backups/BackupTypes'
import useRestoreAction from '@pages/Backups/data/useRestoreAction'
import useRestoreState from '@pages/Backups/data/useRestoreState'
import useRestoreStep from '@pages/Backups/data/useRestoreStep'
import { Alert, Button, Flex, Popconfirm, Progress, Typography } from 'antd'

import { RESTORE_PHASE_LABELS } from './backupFormat'
import notifyFailure from './notifyFailure'

type EndStatus = Exclude<RestoreStatus, 'running' | 'waiting'>

const CANCELLABLE_PHASES: RestorePhase[] = ['safety', 'fetch', 'import']

const END_STATES: Record<EndStatus, { type: 'success' | 'info' | 'error' | 'warning'; text: string }> = {
  complete: { type: 'success', text: __('The restore is complete. The restored site was kept.') },
  cancelled: { type: 'info', text: __('The restore was cancelled. Nothing was changed.') },
  undone: { type: 'info', text: __('The restore was undone. The site is back as it was before.') },
  failed: { type: 'error', text: __('The restore failed.') },
  stalled: {
    type: 'warning',
    text: __('The restore stopped moving. It is finished or rolled back now.')
  }
}

/** Joins the end text, the server message and the warning count into one line. */
function endText(job: RestoreJob): string {
  const parts = [END_STATES[job.status as EndStatus].text, job.message]
  if (job.warningCount > 0) {
    parts.push(sprintf(__('Warnings: %s'), String(job.warningCount)))
  }

  return parts.filter(part => part !== '').join(' ')
}

/** The running restore with its phase, percent and (until files move) Cancel; or how the last restore ended. */
export default function RestoreProgress() {
  const { job, visible } = useRestoreState()
  const stepping = job?.status === 'running' || job?.status === 'stalled'
  const { loginLost } = useRestoreStep(job?.id, stepping && visible)
  const { runAction, pendingAction } = useRestoreAction()

  if (loginLost) {
    return (
      <Alert
        type="warning"
        showIcon
        title={__('Log in again to see the restore.')}
        action={<a href={config.LOGIN_URL}>{__('Log in')}</a>}
      />
    )
  }

  if (job === null || job.status === 'waiting') {
    return null
  }

  if (job.status !== 'running') {
    return <Alert type={END_STATES[job.status].type} showIcon title={endText(job)} />
  }

  return (
    <Flex vertical gap={8}>
      <Typography.Text strong>{RESTORE_PHASE_LABELS[job.phase]}</Typography.Text>
      <Progress percent={job.percent} status="active" />
      {CANCELLABLE_PHASES.includes(job.phase) && (
        <Popconfirm
          title={__('Cancel this restore? Nothing on the site was changed yet.')}
          okText={__('Yes, cancel')}
          cancelText={__('No')}
          okButtonProps={{ danger: true, loading: pendingAction === 'restore/cancel' }}
          onConfirm={() => runAction({ action: 'restore/cancel' }).then(notifyFailure)}
        >
          <Button danger style={{ alignSelf: 'flex-start' }}>
            {__('Cancel restore')}
          </Button>
        </Popconfirm>
      )}
    </Flex>
  )
}
