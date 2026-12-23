import { useState } from 'react'

import { __ } from '@common/helpers/i18nwrap'
import { type DriveFolder } from '@pages/Drives/DriveTypes'
import useDriveFolders from '@pages/Drives/data/useDriveFolders'
import { Alert, Breadcrumb, Button, Flex, List, Modal, Space, Spin, Typography } from 'antd'

interface StartFolderPickerProps {
  driveId: number
  value?: DriveFolder
  onChange?: (folder: DriveFolder) => void
}

interface FolderBrowserProps {
  driveId: number
  onPick: (folder: DriveFolder) => void
}

/** Browses the start folder choices and the folders inside them; "Use this folder" picks the open one. */
function FolderBrowser({ driveId, onPick }: FolderBrowserProps) {
  const [path, setPath] = useState<DriveFolder[]>([])
  const current = path.at(-1)
  const sharedDriveId = path[0]?.driveId
  const { folders, isLoading, errorMessage } = useDriveFolders({
    id: driveId,
    parent: current?.id,
    driveId: sharedDriveId
  })

  const open = (folder: DriveFolder) => setPath([...path, folder])

  const goTo = (depth: number) => setPath(path.slice(0, depth))

  const use = (folder: DriveFolder) => onPick({ ...folder, driveId: folder.driveId ?? sharedDriveId })

  return (
    <Flex vertical gap={12}>
      <Breadcrumb
        items={[
          { title: __('Start folders'), onClick: () => goTo(0) },
          ...path.map((folder, index) => ({ title: folder.name, onClick: () => goTo(index + 1) }))
        ]}
      />
      {errorMessage && <Alert type="error" showIcon title={errorMessage} />}
      {isLoading ? (
        <Space>
          <Spin size="small" />
          <Typography.Text>{__('Loading folders...')}</Typography.Text>
        </Space>
      ) : (
        <List
          bordered
          size="small"
          locale={{ emptyText: __('No folders here.') }}
          dataSource={folders}
          renderItem={folder => (
            <List.Item>
              <Button type="link" onClick={() => open(folder)}>
                {folder.name}
              </Button>
            </List.Item>
          )}
        />
      )}
      <Button type="primary" disabled={!current} onClick={() => current && use(current)}>
        {__('Use this folder')}
      </Button>
    </Flex>
  )
}

/** Shows the start folder of a drive ("Main folder" by default) and opens a folder browser to change it. */
export default function StartFolderPicker({ driveId, value, onChange }: StartFolderPickerProps) {
  const [open, setOpen] = useState(false)

  const handlePick = (folder: DriveFolder) => {
    onChange?.(folder)
    setOpen(false)
  }

  return (
    <>
      <Space>
        <Typography.Text>{value?.name ?? __('Main folder')}</Typography.Text>
        <Button size="small" onClick={() => setOpen(true)}>
          {__('Change')}
        </Button>
      </Space>
      <Modal
        open={open}
        title={__('Start folder')}
        footer={null}
        destroyOnHidden
        onCancel={() => setOpen(false)}
      >
        <FolderBrowser driveId={driveId} onPick={handlePick} />
      </Modal>
    </>
  )
}
