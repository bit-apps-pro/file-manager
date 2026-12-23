import { __ } from '@common/helpers/i18nwrap'
import { resolveNotification } from '@common/notificationInstance'
import { type BackupSummary } from '@pages/Backups/BackupTypes'
import useBackupList from '@pages/Backups/data/useBackupList'
import useDeleteBackup from '@pages/Backups/data/useDeleteBackup'
import { Alert, Button, Dropdown, Popconfirm, Space, Table, Tag, Typography } from 'antd'
import { type ColumnsType } from 'antd/es/table'

import {
  backupFileUrl,
  contentsLabel,
  decryptToolUrl,
  formatSize,
  inDownloadOrder
} from './backupFormat'
import { openDownload, pause } from './browserDownload'

/** Opens every file of a backup one after the other, with a pause between them, the manifest last. */
function downloadAll(driveId: number, backup: BackupSummary): Promise<void> {
  return inDownloadOrder(backup.files).reduce<Promise<void>>(
    (previous, file, index) =>
      previous
        .then(() => (index > 0 ? pause() : undefined))
        .then(() => openDownload(backupFileUrl(driveId, backup.id, file.name))),
    Promise.resolve()
  )
}

/** Offers the command-line tool that opens encrypted backups without this plugin. */
function DecryptToolNote() {
  return (
    <Typography.Paragraph type="secondary">
      {__(
        'Encrypted backups can be opened without this plugin with the decrypt tool (needs PHP with sodium).'
      )}{' '}
      <Typography.Link href={decryptToolUrl()}>{__('Decrypt tool')}</Typography.Link>
    </Typography.Paragraph>
  )
}

interface BackupListProps {
  driveId: number
  busy: boolean
  onRestore: (backup: BackupSummary) => void
}

/** This site's backups on one drive, with restore (complete backups only, while no job is active), download and delete. */
export default function BackupList({ driveId, busy, onRestore }: BackupListProps) {
  const { backups, isLoading, error } = useBackupList(driveId)
  const { deleteBackup, isDeleting } = useDeleteBackup()

  const handleDelete = (backup: BackupSummary) =>
    deleteBackup({ driveId, backupId: backup.id }).then(response => {
      if (response.code === 'SUCCESS') {
        resolveNotification().success({ message: __('The backup was deleted.') })
      } else {
        resolveNotification().error({
          message: response.message ?? __('Something went wrong. Please try again.')
        })
      }
    })

  const columns: ColumnsType<BackupSummary> = [
    {
      title: __('Date'),
      dataIndex: 'createdAt',
      key: 'createdAt',
      render: (createdAt: string) => new Date(createdAt).toLocaleString()
    },
    { title: __('Size'), dataIndex: 'size', key: 'size', render: (size: number) => formatSize(size) },
    {
      title: __('Contents'),
      dataIndex: 'contents',
      key: 'contents',
      render: (contents: BackupSummary['contents']) => contentsLabel(contents)
    },
    {
      title: __('Status'),
      dataIndex: 'status',
      key: 'status',
      render: (status: BackupSummary['status'], backup) => (
        <>
          {status === 'complete' ? (
            <Tag color="green">{__('Complete')}</Tag>
          ) : (
            <Tag color="orange">{__('Incomplete')}</Tag>
          )}
          {backup.encrypted && <Tag color="blue">{__('Encrypted')}</Tag>}
        </>
      )
    },
    {
      title: __('Actions'),
      key: 'actions',
      render: (_value, backup) => (
        <Space>
          {backup.status === 'complete' && (
            <Button size="small" type="primary" disabled={busy} onClick={() => onRestore(backup)}>
              {__('Restore')}
            </Button>
          )}
          <Dropdown
            trigger={['click']}
            menu={{
              items: inDownloadOrder(backup.files).map(file => ({
                key: file.name,
                label: `${file.name} (${formatSize(file.size)})`
              })),
              onClick: ({ key }) => openDownload(backupFileUrl(driveId, backup.id, key))
            }}
          >
            <Button size="small">{__('Download')}</Button>
          </Dropdown>
          <Button size="small" onClick={() => downloadAll(driveId, backup)}>
            {__('Download all')}
          </Button>
          <Popconfirm
            title={__('This deletes the backup from the drive for good.')}
            okText={__('Yes, delete')}
            cancelText={__('Cancel')}
            okButtonProps={{ danger: true, loading: isDeleting }}
            onConfirm={() => handleDelete(backup)}
          >
            <Button size="small" danger>
              {__('Delete')}
            </Button>
          </Popconfirm>
        </Space>
      )
    }
  ]

  return (
    <>
      {error !== undefined && <Alert type="error" showIcon title={error} style={{ marginBottom: 16 }} />}
      {backups.some(backup => backup.encrypted) && <DecryptToolNote />}
      <Table rowKey="id" loading={isLoading} dataSource={backups} columns={columns} pagination={false} />
    </>
  )
}
