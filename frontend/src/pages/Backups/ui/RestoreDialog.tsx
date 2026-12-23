import { useState } from 'react'

import { __, sprintf } from '@common/helpers/i18nwrap'
import { type Response } from '@common/helpers/request'
import { type RestorePreview, type RestoreTarget } from '@pages/Backups/BackupTypes'
import useRestoreAction from '@pages/Backups/data/useRestoreAction'
import useRestorePreview from '@pages/Backups/data/useRestorePreview'
import { Alert, Checkbox, Descriptions, Flex, Input, Modal, Spin, Typography } from 'antd'

import { formatSize } from './backupFormat'
import notifyFailure from './notifyFailure'

const UNSIGNED = __(
  'This backup was changed or was made with other site keys. Type the backup ID to restore it anyway.'
)

const WRONG_PASSPHRASE = __('The passphrase is wrong.')

const PASSPHRASE_NEEDED = __('This backup is encrypted. Enter its passphrase.')

const REQUEST_NEEDS_SCREEN = __(
  'This backup needs its passphrase. Start the restore from the Backups screen.'
)

interface Choices {
  database: boolean
  files: boolean
  safetyBackup: boolean
}

const CHOICES: { name: keyof Choices; label: string; content?: string }[] = [
  { name: 'database', label: __('Database'), content: 'database' },
  { name: 'files', label: __('Files (wp-content)'), content: 'files' },
  { name: 'safetyBackup', label: __('Make a safety backup first') }
]

interface RestoreDialogProps {
  target: RestoreTarget
  onClose: () => void
}

/** Tells whether the backup is encrypted and the saved passphrase does not open it. */
function needsPassphrase(preview: RestorePreview): boolean {
  return preview.encrypted && preview.passphraseFits === false
}

/** Tells whether the Restore button may be used with these choices, typed ID and passphrase; a request cannot carry a passphrase. */
function canRestore(
  preview: RestorePreview,
  choices: Choices,
  typed: { id: string; passphrase: string },
  fromRequest: boolean
): boolean {
  const confirmed = preview.signed || (!fromRequest && typed.id === preview.backup.id)
  const unlocked = !needsPassphrase(preview) || (!fromRequest && typed.passphrase !== '')

  return preview.refusal === null && (choices.database || choices.files) && confirmed && unlocked
}

interface PassphraseFieldProps {
  value: string
  error: string | undefined
  onChange: (value: string) => void
}

/** The passphrase of an encrypted backup whose saved passphrase does not fit, with the server's answer under it. */
function PassphraseField({ value, error, onChange }: PassphraseFieldProps) {
  return (
    <Flex vertical gap={4}>
      <Typography.Text>{PASSPHRASE_NEEDED}</Typography.Text>
      <Input.Password
        aria-label={__('Passphrase')}
        placeholder={__('Passphrase')}
        autoComplete="off"
        status={error === undefined ? '' : 'error'}
        value={value}
        onChange={e => onChange(e.target.value)}
      />
      {error !== undefined && <Typography.Text type="danger">{error}</Typography.Text>}
    </Flex>
  )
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
  const [passphrase, setPassphrase] = useState('')
  const [passphraseError, setPassphraseError] = useState<string>()
  const { fromRequest } = target
  const holds = (content: string) => preview?.contents[content] === true
  const chosen: Choices = {
    database: choices.database && holds('database'),
    files: choices.files && holds('files'),
    safetyBackup: fromRequest || choices.safetyBackup
  }
  const choose = (name: keyof Choices, checked: boolean) =>
    setChoices(old => ({ ...old, [name]: checked }))
  const unsigned = preview?.signed === false
  const askPassphrase = preview !== undefined && needsPassphrase(preview)
  const typePassphrase = (value: string) => {
    setPassphrase(value)
    setPassphraseError(undefined)
  }

  const handleAnswer = (response: Response<unknown>) => {
    if (askPassphrase && response.code !== 'SUCCESS' && response.message === WRONG_PASSPHRASE) {
      setPassphraseError(response.message)
      return
    }

    if (notifyFailure(response)) {
      onClose()
    }
  }

  const restore = () =>
    runAction(
      fromRequest
        ? {
            action: 'restore/request/approve',
            data: { driveId: target.driveId, backupId: target.backupId }
          }
        : {
            action: 'restore/start',
            data: {
              driveId: target.driveId,
              backupId: target.backupId,
              options: { ...chosen, trustUnsigned: unsigned },
              typedId: unsigned ? typedId : '',
              ...(askPassphrase ? { passphrase } : {})
            }
          }
    ).then(handleAnswer)

  return (
    <Modal
      open
      title={__('Restore backup')}
      okText={__('Restore')}
      cancelText={__('Cancel')}
      okButtonProps={{
        danger: true,
        disabled:
          preview === undefined ||
          !canRestore(preview, chosen, { id: typedId, passphrase }, fromRequest),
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
          {CHOICES.filter(({ content }) => content === undefined || holds(content)).map(
            ({ name, label }) => (
              <Checkbox
                key={name}
                checked={chosen[name]}
                disabled={fromRequest}
                onChange={e => choose(name, e.target.checked)}
              >
                {label}
              </Checkbox>
            )
          )}
          <Typography.Text type="secondary">
            {sprintf(
              __('Needs about %1$s of free disk space; %2$s is free.'),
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
          {askPassphrase && fromRequest && <Alert type="error" showIcon title={REQUEST_NEEDS_SCREEN} />}
          {askPassphrase && !fromRequest && (
            <PassphraseField value={passphrase} error={passphraseError} onChange={typePassphrase} />
          )}
          {preview.refusal !== null && <Alert type="error" showIcon title={preview.refusal} />}
        </Flex>
      )}
    </Modal>
  )
}
