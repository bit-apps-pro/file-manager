import { useState } from 'react'

import { __ } from '@common/helpers/i18nwrap'
import useBackupState from '@pages/Backups/data/useBackupState'
import { Alert, Card, Collapse, Divider, Empty, Flex, Spin } from 'antd'

import BackupList from './BackupList'
import BackupNow from './BackupNow'
import BackupProgress from './BackupProgress'
import BackupSettings from './BackupSettings'

const CONNECTED = 'connected'

/** The backups screen: back up now, the running job, the backups on a drive, and the settings. */
export default function Backups() {
  const { drives, settings, job, isLoading } = useBackupState()
  const connected = drives.filter(drive => drive.status === CONNECTED)
  const [chosenDrive, setChosenDrive] = useState<number>()
  const driveId = connected.some(drive => drive.id === chosenDrive) ? chosenDrive : connected[0]?.id

  return (
    <Card title={__('Backups')} style={{ marginInline: '0.625rem' }}>
      <Flex vertical gap={16}>
        <Alert
          type="warning"
          showIcon
          title={__(
            'Backups hold your whole database, including password hashes and keys. Anyone who can open the drive can read them.'
          )}
        />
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
              running={job?.status === 'running'}
            />
            <BackupProgress />
            <Divider titlePlacement="start">{__('Backups on this drive')}</Divider>
            <BackupList driveId={driveId} />
          </>
        )}
        <Collapse
          items={[
            { key: 'settings', label: __('Settings'), children: <BackupSettings settings={settings} /> }
          ]}
        />
      </Flex>
    </Card>
  )
}
