import { useState } from 'react'

import { __, sprintf } from '@common/helpers/i18nwrap'
import { type RestorePreview, type RestoreTarget } from '@pages/Backups/BackupTypes'
import useRestoreAction from '@pages/Backups/data/useRestoreAction'
import useRestorePreview from '@pages/Backups/data/useRestorePreview'
import { Alert, Checkbox, Descriptions, Flex, Input, Modal, Spin, Typography } from 'antd'

import { formatSize } from './backupFormat'
import notifyFailure from './notifyFailure'

const UNSIGNED = __(
  'This backup was changed or was made with other site keys. Type the backup ID to restore it anyway.'
)

interface Choices {
  database: boolean
  files: boolean
  safetyBackup: boolean
}

interface RestoreDialogProps {
  target: RestoreTarget
  onClose: () => void
}

/** Tells whether the Restore button may be used with these choices and this typed ID. */
function canRestore(
  preview: RestorePreview,
  choices: Choices,
  typedId: string,
  fromRequest: boolean
): boolean {
  const confirmed = preview.signed || (!fromRequest && typedId === preview.backup.id)

  return preview.refusal === null && (choices.database || choices.files) && confirmed
}

/** The backup's date, size and site. */
function BackupFacts({ preview }: { preview: RestorePreview }) {
  return (
    <Descriptions
      size="small"
      column={1}
      items={[
        {
          key: 'date',
          label: __('Date'),
          children: new Date(preview.backup.createdAt).toLocaleString()
        },
        { key: 'size', label: __('Size'), children: formatSize(preview.backup.size) },
        { key: 'site', label: __('Site'), children: preview.backup.siteUrl }
      ]}
    />
  )
}

/** Asks what to restore from one backup and starts the restore, or approves a restore request with the default choices. */
export default function RestoreDialog({ target, onClose }: RestoreDialogProps) {
  const { preview, error, isLoading } = useRestorePreview(target)
  const { runAction, pendingAction } = useRestoreAction()
  const [choices, setChoices] = useState<Choices>({ database: true, files: true, safetyBackup: true })
  const [typedId, setTypedId] = useState('')
  const { fromRequest } = target
  const holds = (content: string) => preview?.contents[content] === true
  const chosen: Choices = {
    database: choices.database && holds('database'),
    files: choices.files && holds('files'),
    safetyBackup: fromRequest || choices.safetyBackup
  }
  const choose = (name: keyof Choices) => (checked: boolean) =>
    setChoices(old => ({ ...old, [name]: checked }))

  const restore = () =>
    runAction(
      fromRequest
        ? { action: 'restore/request/approve' }
        : {
            action: 'restore/start',
            data: {
              driveId: target.driveId,
              backupId: target.backupId,
              options: { ...chosen, trustUnsigned: preview?.signed === false },
              typedId: preview?.signed === false ? typedId : ''
            }
          }
    ).then(response => notifyFailure(response) && onClose())

  return (
    <Modal
      open
      title={__('Restore backup')}
      okText={__('Restore')}
      cancelText={__('Cancel')}
      okButtonProps={{
        danger: true,
        disabled: preview === undefined || !canRestore(preview, chosen, typedId, fromRequest),
        loading: pendingAction !== undefined
      }}
      onOk={restore}
      onCancel={onClose}
    >
      {isLoading && <Spin />}
      {error !== undefined && <Alert type="error" showIcon title={error} />}
      {preview !== undefined && (
        <Flex vertical gap={12}>
          <BackupFacts preview={preview} />
          {holds('database') && (
            <Checkbox
              checked={chosen.database}
              disabled={fromRequest}
              onChange={e => choose('database')(e.target.checked)}
            >
              {__('Database')}
            </Checkbox>
          )}
          {holds('files') && (
            <Checkbox
              checked={chosen.files}
              disabled={fromRequest}
              onChange={e => choose('files')(e.target.checked)}
            >
              {__('Files (wp-content)')}
            </Checkbox>
          )}
          <Checkbox
            checked={chosen.safetyBackup}
            disabled={fromRequest}
            onChange={e => choose('safetyBackup')(e.target.checked)}
          >
            {__('Make a safety backup first')}
          </Checkbox>
          <Typography.Text type="secondary">
            {sprintf(
              __('Needs about %s of free disk space; %s is free.'),
              formatSize(preview.needsBytes),
              formatSize(preview.freeBytes)
            )}
          </Typography.Text>
          <Alert
            type="warning"
            showIcon
            title={__(
              "Restore replaces this site's database and files with the backup. The site is paused while files and tables are swapped. You will likely need to log in again."
            )}
          />
          {!preview.signed && <Alert type="error" showIcon title={UNSIGNED} />}
          {!preview.signed && !fromRequest && (
            <Input
              aria-label={__('Backup ID')}
              placeholder={preview.backup.id}
              value={typedId}
              onChange={e => setTypedId(e.target.value.trim())}
            />
          )}
          {preview.refusal !== null && <Alert type="error" showIcon title={preview.refusal} />}
        </Flex>
      )}
    </Modal>
  )
}
