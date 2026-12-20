import { useState } from 'react'

import { __, sprintf } from '@common/helpers/i18nwrap'
import { type Response } from '@common/helpers/request'
import { resolveNotification } from '@common/notificationInstance'
import { type Drive, type DriveAccessRules, type DriveStatus } from '@pages/Drives/DriveTypes'
import useDeleteDrive from '@pages/Drives/data/useDeleteDrive'
import useFetchDrives from '@pages/Drives/data/useFetchDrives'
import useToggleDrive from '@pages/Drives/data/useToggleDrive'
import { Button, Card, Drawer, Popconfirm, Space, Switch, Table, Tag, Typography } from 'antd'
import { type ColumnsType } from 'antd/es/table'

import DriveAccess from './DriveAccess'
import DriveForm from './DriveForm'

const STATUS_TAGS: Record<DriveStatus, { color: string; label: string }> = {
  connected: { color: 'green', label: __('Connected') },
  needs_reconnect: { color: 'orange', label: __('Needs reconnect') },
  disabled: { color: 'default', label: __('Off') },
  error: { color: 'red', label: __('Error') }
}

const NOT_CONNECTED: DriveStatus[] = ['error', 'needs_reconnect']

/** What the side panel shows: the add/edit form (no drive = a new one) or a drive's access rules. */
type Panel = { kind: 'form'; drive?: Drive } | { kind: 'access'; drive: Drive }

/** Counts the rules in a group that grant at least one command. */
function grantingRules(rules: Record<string, string[]> | undefined): number {
  return Object.values(rules ?? {}).filter(commands => commands.length > 0).length
}

/** Sums up who may use a drive, like "2 roles, 1 user, guests"; with no rule only admins can. */
function usedBy(access: DriveAccessRules): string {
  const roles = grantingRules(access.roles)
  const users = grantingRules(access.users)
  const parts = [
    roles > 0 && (roles === 1 ? __('1 role') : sprintf(__('%s roles'), String(roles))),
    users > 0 && (users === 1 ? __('1 user') : sprintf(__('%s users'), String(users))),
    access.guest?.enabled && access.guest.commands.length > 0 && __('guests')
  ].filter((part): part is string => typeof part === 'string')

  return parts.length > 0 ? parts.join(', ') : __('Admins only')
}

/** Returns the title of the side panel. */
function panelTitle(panel: Panel | null): string {
  if (panel?.kind === 'access') {
    return sprintf(__('Who can use %s'), panel.drive.name)
  }

  return panel?.drive ? __('Edit drive') : __('Add drive')
}

/** Shows a success notice, or the server's error message. */
function notify(response: Response<unknown>, success: string) {
  if (response.code === 'SUCCESS') {
    resolveNotification().success({ message: success })
  } else {
    resolveNotification().error({
      message: response.message ?? __('Something went wrong. Please try again.')
    })
  }
}

/** The drives screen: every connected cloud storage, with add, edit, on/off and remove. */
export default function Drives() {
  const { drives, services, roles, commands, isLoading } = useFetchDrives()
  const { toggleDrive, isToggling } = useToggleDrive()
  const { deleteDrive, isDeleting } = useDeleteDrive()
  const [panel, setPanel] = useState<Panel | null>(null)
  const closePanel = () => setPanel(null)

  const handleToggle = (drive: Drive, enabled: boolean) =>
    toggleDrive({ id: drive.id, enabled }).then(response => {
      if (response.code === 'SUCCESS' && NOT_CONNECTED.includes(response.data.status)) {
        resolveNotification().error({
          message: __('The drive could not connect. Open Edit and test the connection.')
        })
        return
      }
      notify(response, enabled ? __('The drive is on.') : __('The drive is off.'))
    })

  const handleRemove = (drive: Drive) =>
    deleteDrive(drive.id).then(response => notify(response, __('The drive was removed.')))

  const columns: ColumnsType<Drive> = [
    { title: __('Name'), dataIndex: 'name', key: 'name' },
    {
      title: __('Service'),
      dataIndex: 'service',
      key: 'service',
      render: (service: string) => services.find(item => item.id === service)?.label ?? service
    },
    {
      title: __('Status'),
      dataIndex: 'status',
      key: 'status',
      render: (status: DriveStatus) => (
        <Tag color={STATUS_TAGS[status].color}>{STATUS_TAGS[status].label}</Tag>
      )
    },
    {
      title: __('Used by'),
      dataIndex: 'access',
      key: 'access',
      render: (access: DriveAccessRules) => usedBy(access)
    },
    {
      title: __('Actions'),
      key: 'actions',
      render: (_value, drive) => (
        <Space>
          <Button size="small" onClick={() => setPanel({ kind: 'form', drive })}>
            {__('Edit')}
          </Button>
          <Button size="small" onClick={() => setPanel({ kind: 'access', drive })}>
            {__('Access')}
          </Button>
          <Switch
            size="small"
            aria-label={__('Turn on or off')}
            checked={drive.status !== 'disabled'}
            loading={isToggling}
            onChange={enabled => handleToggle(drive, enabled)}
          />
          <Popconfirm
            title={__('Remove this drive? Files in the cloud stay. Only the connection is removed.')}
            okText={__('Yes, remove')}
            cancelText={__('Cancel')}
            okButtonProps={{ danger: true, loading: isDeleting }}
            onConfirm={() => handleRemove(drive)}
          >
            <Button size="small" danger>
              {__('Remove')}
            </Button>
          </Popconfirm>
        </Space>
      )
    }
  ]

  return (
    <Card
      title={__('Drives')}
      extra={
        <Button type="primary" onClick={() => setPanel({ kind: 'form' })}>
          {__('Add drive')}
        </Button>
      }
      style={{ marginInline: '0.625rem' }}
    >
      <Typography.Paragraph type="secondary">
        {__('Connect cloud storage and use it like a folder in the file manager.')}
      </Typography.Paragraph>
      <Table rowKey="id" loading={isLoading} dataSource={drives} columns={columns} pagination={false} />
      <Drawer open={panel !== null} onClose={closePanel} title={panelTitle(panel)} size="large">
        {panel?.kind === 'form' && (
          <DriveForm
            key={panel.drive?.id ?? 'new'}
            drive={panel.drive}
            services={services}
            onDone={closePanel}
          />
        )}
        {panel?.kind === 'access' && (
          <DriveAccess
            key={panel.drive.id}
            drive={panel.drive}
            roles={roles}
            commands={commands}
            onClose={closePanel}
          />
        )}
      </Drawer>
    </Card>
  )
}
