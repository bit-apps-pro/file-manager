import { useState } from 'react'

import { __ } from '@common/helpers/i18nwrap'
import { type RestoreTarget } from '@pages/Backups/BackupTypes'
import useBackupState from '@pages/Backups/data/useBackupState'
import useRestoreState from '@pages/Backups/data/useRestoreState'
import { Alert, Card, Collapse, Divider, Empty, Flex, Spin } from 'antd'

import BackupList from './BackupList'
import BackupNow from './BackupNow'
import BackupProgress from './BackupProgress'
import BackupSettings from './BackupSettings'
import LoginLostAlert from './LoginLostAlert'
import RestoreDecision from './RestoreDecision'
import RestoreDialog from './RestoreDialog'
import RestoreProgress from './RestoreProgress'
import RestoreRequestBanner from './RestoreRequestBanner'

const CONNECTED = 'connected'

const PLAIN_NOTICE = __(
  'Backups hold your whole database, including password hashes and keys. Anyone who can open the drive can read them.'
)

const ENCRYPTED_NOTICE = __(
  'Backups hold your whole database, including password hashes and keys. New backups are encrypted with your passphrase; backups without the Encrypted tag can be read by anyone who can open the drive.'
)

/** The backups screen: the database warning (which says whether new backups are encrypted), then the backups panel, or a log-in prompt when the login is gone. */
export default function Backups() {
  const { loginLost: backupLoginLost, settings } = useBackupState()
  const { loginLost: restoreLoginLost } = useRestoreState()

  return (
    <Card title={__('Backups')} style={{ marginInline: '0.625rem' }}>
      <Flex vertical gap={16}>
        <Alert type="warning" showIcon title={settings.encrypt ? ENCRYPTED_NOTICE : PLAIN_NOTICE} />
        {backupLoginLost || restoreLoginLost ? <LoginLostAlert /> : <BackupsPanel />}
      </Flex>
    </Card>
  )
}

/** Restore requests and the restore, back up now, the running job, the backups on a drive, and the settings. */
function BackupsPanel() {
  const { drives, settings, job, isLoading } = useBackupState()
  const { active: restoreActive } = useRestoreState()
  const [restoreTarget, setRestoreTarget] = useState<RestoreTarget | null>(null)
  const busy = job?.status === 'running' || restoreActive
  const connected = drives.filter(drive => drive.status === CONNECTED)
  const [chosenDrive, setChosenDrive] = useState<number>()
  const driveId =
    [chosenDrive, job?.driveId].find(id => connected.some(drive => drive.id === id)) ?? connected[0]?.id

  return (
    <>
      <RestoreRequestBanner onReview={setRestoreTarget} />
      <RestoreDecision />
      <RestoreProgress />
      {isLoading && <Spin />}
      {!isLoading && driveId === undefined && (
        <Empty description={__('Backups are saved to a drive. Connect one first.')}>
          <a href="#/drives">{__('Add a drive')}</a>
        </Empty>
      )}
      {driveId !== undefined && (
        <>
          <BackupNow
            drives={connected}
            driveId={driveId}
            onDriveChange={setChosenDrive}
            running={busy}
          />
          {!restoreActive && <BackupProgress />}
          <Divider titlePlacement="start">{__('Backups on this drive')}</Divider>
          <BackupList
            driveId={driveId}
            busy={busy}
            onRestore={backup => setRestoreTarget({ driveId, backupId: backup.id, fromRequest: false })}
          />
        </>
      )}
      {restoreTarget !== null && (
        <RestoreDialog
          key={`${restoreTarget.driveId}-${restoreTarget.backupId}-${restoreTarget.fromRequest}`}
          target={restoreTarget}
          onClose={() => setRestoreTarget(null)}
        />
      )}
      <Collapse
        items={[
          { key: 'settings', label: __('Settings'), children: <BackupSettings settings={settings} /> }
        ]}
      />
    </>
  )
}
