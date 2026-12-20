import { useState } from 'react'

import { __ } from '@common/helpers/i18nwrap'
import { resolveNotification } from '@common/notificationInstance'
import { type BackupSettingsPayload, type BackupSettingsValue } from '@pages/Backups/BackupTypes'
import useSaveBackupSettings from '@pages/Backups/data/useSaveBackupSettings'
import { Button, Form, Input, InputNumber } from 'antd'

import EncryptionSettings, { type EncryptionFormValues } from './EncryptionSettings'
import PartLimitNotes from './PartLimitNotes'

const MIN_PART_MB = 100

const MAX_PART_MB = 2000

interface SettingsForm extends EncryptionFormValues {
  partSizeMb: number
  skipPatterns: string
}

/** Turns the text area into a list: one pattern per line, blank lines dropped. */
function patternLines(text: string): string[] {
  return text
    .split('\n')
    .map(line => line.trim())
    .filter(line => line !== '')
}

/** The saved part size and skip patterns, to send again with a passphrase removal. */
function savedPayload(settings: BackupSettingsValue): BackupSettingsPayload {
  return {
    partSizeMb: settings.partSizeMb,
    skipPatterns: settings.skipPatterns,
    encrypt: settings.encrypt
  }
}

/** The form values as the server takes them; the passphrase only when one was typed, never trimmed. */
function formPayload(values: SettingsForm): BackupSettingsPayload {
  return {
    partSizeMb: values.partSizeMb,
    skipPatterns: patternLines(values.skipPatterns ?? ''),
    encrypt: values.encrypt === true,
    ...(values.passphrase ? { passphrase: values.passphrase } : {})
  }
}

/** The backup settings: part size, the files to skip, and encryption with its passphrase. */
export default function BackupSettings({ settings }: { settings: BackupSettingsValue }) {
  const { saveSettings, isSaving } = useSaveBackupSettings()
  const [form] = Form.useForm<SettingsForm>()
  const [changing, setChanging] = useState(false)

  const send = (payload: BackupSettingsPayload) =>
    saveSettings(payload).then(response => {
      if (response.code === 'SUCCESS') {
        resolveNotification().success({ message: __('The backup settings were saved.') })
        form.setFieldsValue({
          encrypt: payload.encrypt,
          passphrase: undefined,
          passphraseRepeat: undefined
        })
        setChanging(false)
      } else {
        resolveNotification().error({
          message: response.message ?? __('Something went wrong. Please try again.')
        })
      }
    })

  return (
    <Form<SettingsForm>
      form={form}
      layout="vertical"
      initialValues={{
        partSizeMb: settings.partSizeMb,
        skipPatterns: settings.skipPatterns.join('\n'),
        encrypt: settings.encrypt
      }}
      onFinish={values => send(formPayload(values))}
    >
      <Form.Item
        label={__('Part size (MB)')}
        name="partSizeMb"
        extra={__('Big backups are split into parts of this size.')}
        rules={[
          {
            required: true,
            type: 'number',
            min: MIN_PART_MB,
            max: MAX_PART_MB,
            message: __('Enter a number from 100 to 2000.')
          }
        ]}
      >
        <InputNumber />
      </Form.Item>
      <PartLimitNotes />
      <Form.Item
        label={__('Skip these files')}
        name="skipPatterns"
        extra={__('One pattern per line. Example: wp-content/uploads/videos/*')}
      >
        <Input.TextArea rows={4} />
      </Form.Item>
      <EncryptionSettings
        settings={settings}
        form={form}
        changing={changing}
        onChange={() => setChanging(true)}
        onRemove={() => send({ ...savedPayload(settings), encrypt: false, removePassphrase: true })}
      />
      <Button type="primary" htmlType="submit" loading={isSaving}>
        {__('Save settings')}
      </Button>
    </Form>
  )
}
