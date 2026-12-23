import { useState } from 'react'

import { DeleteFilled } from '@ant-design/icons'
import { __, sprintf } from '@common/helpers/i18nwrap'
import useDebounce from '@common/hooks/useDebounce'
import { resolveNotification } from '@common/notificationInstance'
import CommandSelect from '@components/utilities/CommandSelect/CommandSelect'
import { type Drive, type DriveAccessRules, type DriveUser } from '@pages/Drives/DriveTypes'
import useFetchDrives from '@pages/Drives/data/useFetchDrives'
import useSaveDrive from '@pages/Drives/data/useSaveDrive'
import useSearchDriveUsers from '@pages/Drives/data/useSearchDriveUsers'
import { Alert, Button, Card, Form, Select, Space, Spin, Switch } from 'antd'

interface DriveAccessProps {
  drive: Drive
  roles: string[]
  commands: string[]
  onClose: () => void
}

/** Returns the name shown for a user id: the known display name, or "#id" while it is unknown. */
function userName(id: number, known: DriveUser[]): string {
  return known.find(user => user.ID === id)?.display_name ?? `#${id}`
}

/** Returns the form's starting values: every role (empty when it has no rule), the saved users and guests. */
function initialValues(drive: Drive, roles: string[]): DriveAccessRules {
  return {
    roles: Object.fromEntries(roles.map(role => [role, drive.access.roles?.[role] ?? []])),
    users: { ...drive.access.users },
    guest: {
      enabled: drive.access.guest?.enabled ?? false,
      commands: drive.access.guest?.commands ?? []
    }
  }
}

/** Who may use a drive and with which commands: by role, by user, and (only when turned on) guests. */
export default function DriveAccess({ drive, roles, commands, onClose }: DriveAccessProps) {
  const [form] = Form.useForm<DriveAccessRules>()
  const { users: knownUsers } = useFetchDrives()
  const { saveDrive, isSaving } = useSaveDrive()
  const [search, setSearch] = useState('')
  const { users: foundUsers, isFetching } = useSearchDriveUsers(useDebounce(search))
  const [chosenIds, setChosenIds] = useState<number[]>(() =>
    Object.keys(drive.access.users ?? {}).map(Number)
  )
  const [addedUsers, setAddedUsers] = useState<DriveUser[]>([])
  const guestsAllowed = Form.useWatch(['guest', 'enabled'], form)
  const namedUsers = [...knownUsers, ...addedUsers]

  const addUser = (id: number) => {
    const user = foundUsers.find(found => found.ID === id)
    if (user) {
      setAddedUsers(current => [...current, user])
    }
    form.setFieldValue(['users', String(id)], [])
    setChosenIds(current => [...current, id])
    setSearch('')
  }

  const removeUser = (id: number) => setChosenIds(current => current.filter(chosen => chosen !== id))

  const handleSave = (values: DriveAccessRules) => {
    const access: DriveAccessRules = {
      roles: values.roles ?? {},
      users: Object.fromEntries(chosenIds.map(id => [String(id), values.users?.[String(id)] ?? []])),
      guest: {
        enabled: Boolean(values.guest?.enabled),
        commands: values.guest?.enabled ? (values.guest.commands ?? []) : []
      }
    }

    saveDrive({
      id: drive.id,
      name: drive.name,
      service: drive.service,
      settings: drive.settings,
      secrets: {},
      access
    }).then(response => {
      if (response.code !== 'SUCCESS') {
        resolveNotification().error({
          message: response.message ?? __('The access rules were not saved.')
        })
        return
      }
      resolveNotification().success({ message: __('The access rules were saved.') })
      onClose()
    })
  }

  return (
    <Form
      form={form}
      layout="vertical"
      initialValues={initialValues(drive, roles)}
      onFinish={handleSave}
      disabled={isSaving}
    >
      <Space orientation="vertical" size="middle" style={{ display: 'flex' }}>
        <Alert
          type="info"
          showIcon
          title={__(
            'Administrators can use every drive in the admin File Manager. On your site pages, the rules below apply to everyone, administrators too.'
          )}
        />
        <Card size="small" title={__('Roles')}>
          {roles.map(role => (
            <Form.Item key={role} label={role} name={['roles', role]}>
              <CommandSelect commands={commands} placeholder={__('No access')} />
            </Form.Item>
          ))}
        </Card>
        <Card size="small" title={__('Users')}>
          <Select
            showSearch={{ filterOption: false, searchValue: search, onSearch: setSearch }}
            value={null}
            style={{ width: '100%', marginBottom: 16 }}
            placeholder={__('Search for a user to add')}
            aria-label={__('Search for a user to add')}
            onChange={addUser}
            notFoundContent={isFetching ? <Spin size="small" /> : __('No users found')}
            options={foundUsers
              .filter(user => !chosenIds.includes(user.ID))
              .map(user => ({ value: user.ID, label: `${user.display_name} (${user.user_login})` }))}
          />
          {chosenIds.map(id => {
            const name = userName(id, namedUsers)
            return (
              <Space key={id} align="end" style={{ display: 'flex' }}>
                <Form.Item label={name} name={['users', String(id)]} style={{ minWidth: 320 }}>
                  <CommandSelect commands={commands} placeholder={__('No access')} />
                </Form.Item>
                <Form.Item>
                  <Button
                    aria-label={sprintf(__('Remove %s'), name)}
                    icon={<DeleteFilled />}
                    onClick={() => removeUser(id)}
                  />
                </Form.Item>
              </Space>
            )
          })}
        </Card>
        <Card size="small" title={__('Guests')}>
          <Form.Item
            label={__('Allow guests (people who are not logged in)')}
            name={['guest', 'enabled']}
            valuePropName="checked"
          >
            <Switch />
          </Form.Item>
          {guestsAllowed && (
            <>
              <Alert
                type="warning"
                showIcon
                style={{ marginBottom: 16 }}
                title={__(
                  'Guests can use this drive without logging in. Give them only the commands they need.'
                )}
              />
              <Form.Item label={__('Guest commands')} name={['guest', 'commands']}>
                <CommandSelect commands={commands} placeholder={__('No access')} />
              </Form.Item>
            </>
          )}
        </Card>
        <Button type="primary" htmlType="submit" loading={isSaving}>
          {__('Save')}
        </Button>
      </Space>
    </Form>
  )
}
