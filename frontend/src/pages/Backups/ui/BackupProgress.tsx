import { __, sprintf } from '@common/helpers/i18nwrap'
import { type BackupJob, type BackupJobStatus } from '@pages/Backups/BackupTypes'
import useBackupState from '@pages/Backups/data/useBackupState'
import useBackupStep from '@pages/Backups/data/useBackupStep'
import useCancelBackup from '@pages/Backups/data/useCancelBackup'
import { Alert, Button, Flex, Popconfirm, Progress, Typography } from 'antd'

import { PHASE_LABELS } from './backupFormat'

type EndStatus = Exclude<BackupJobStatus, 'running'>

const END_STATES: Record<EndStatus, { type: 'success' | 'info' | 'error' | 'warning'; text: string }> = {
  complete: { type: 'success', text: __('The backup is complete.') },
  cancelled: { type: 'info', text: __('The backup was cancelled.') },
  failed: { type: 'error', text: __('The backup failed.') },
  stalled: { type: 'warning', text: __('The backup stopped moving. Start a new one.') }
}

/** Joins the end text, the server message and the warning count into one line. */
function endText(job: BackupJob): string {
  const parts = [END_STATES[job.status as EndStatus].text, job.message]
  if (job.warningCount > 0) {
    parts.push(sprintf(__('Warnings: %s'), String(job.warningCount)))
  }

  return parts.filter(part => part !== '').join(' ')
}

/** The running backup with its phase, percent and Cancel; or how the last backup ended. */
export default function BackupProgress() {
  const { job, visible } = useBackupState()
  const running = job?.status === 'running'
  const { cancelBackup, isCancelling } = useCancelBackup()
  useBackupStep(job?.id, running && visible)

  if (job === null) {
    return null
  }

  if (!running) {
    return <Alert type={END_STATES[job.status as EndStatus].type} showIcon title={endText(job)} />
  }

  return (
    <Flex vertical gap={8}>
      <Typography.Text strong>{PHASE_LABELS[job.phase]}</Typography.Text>
      <Progress percent={job.percent} status="active" />
      <Popconfirm
        title={__('Cancel this backup? The parts already sent are deleted.')}
        okText={__('Yes, cancel')}
        cancelText={__('No')}
        okButtonProps={{ danger: true, loading: isCancelling }}
        onConfirm={() => cancelBackup()}
      >
        <Button danger style={{ alignSelf: 'flex-start' }}>
          {__('Cancel backup')}
        </Button>
      </Popconfirm>
    </Flex>
  )
}
