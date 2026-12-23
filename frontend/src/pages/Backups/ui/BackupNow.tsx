import { useState } from 'react'

import { __ } from '@common/helpers/i18nwrap'
import { resolveNotification } from '@common/notificationInstance'
import { type BackupDrive } from '@pages/Backups/BackupTypes'
import useStartBackup from '@pages/Backups/data/useStartBackup'
import { Button, Checkbox, Flex, Form, Select, Typography } from 'antd'

const PAUSE_EXPLANATION = __(
  'Visitors see a maintenance message only while the database is read. On a small site this is often a second or less. The site is open again while files are saved.'
)

interface BackupNowProps {
  drives: BackupDrive[]
  driveId: number | undefined
  onDriveChange: (driveId: number) => void
  running: boolean
}

/** The "Back up now" form: the drive and what goes into the backup. */
export default function BackupNow({ drives, driveId, onDriveChange, running }: BackupNowProps) {
  const { startBackup, isStarting } = useStartBackup()
  const [database, setDatabase] = useState(true)
  const [files, setFiles] = useState(true)
  const [pauseSite, setPauseSite] = useState(false)

  const canStart = driveId !== undefined && (database || files) && !running

  const handleStart = () => {
    if (driveId === undefined) {
      return
    }
    startBackup({
      driveId,
      database,
      files,
      pauseSite
    }).then(response => {
      if (response.code !== 'SUCCESS') {
        resolveNotification().error({
          message: response.message ?? __('The backup could not start. Please try again.')
        })
      }
    })
  }

  return (
    <Form layout="vertical">
      <Form.Item label={__('Drive')} htmlFor="backup-drive">
        <Select
          id="backup-drive"
          value={driveId}
          onChange={onDriveChange}
          options={drives.map(drive => ({ value: drive.id, label: drive.name }))}
          style={{ maxWidth: 320 }}
        />
      </Form.Item>
      <Form.Item label={__('What to back up')}>
        <Flex vertical gap={4}>
          <Checkbox checked={database} onChange={event => setDatabase(event.target.checked)}>
            {__('Database')}
          </Checkbox>
          <Checkbox checked={files} onChange={event => setFiles(event.target.checked)}>
            {__('Files in wp-content')}
          </Checkbox>
          <Checkbox checked={pauseSite} onChange={event => setPauseSite(event.target.checked)}>
            {__('Pause the site during the database export')}
          </Checkbox>
          {pauseSite && <Typography.Text type="secondary">{PAUSE_EXPLANATION}</Typography.Text>}
        </Flex>
      </Form.Item>
      <Button type="primary" disabled={!canStart} loading={isStarting} onClick={handleStart}>
        {__('Back up now')}
      </Button>
    </Form>
  )
}
