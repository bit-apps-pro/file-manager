import { __ } from '@common/helpers/i18nwrap'
import { resolveNotification } from '@common/notificationInstance'
import { type BackupSettingsValue } from '@pages/Backups/BackupTypes'
import useSaveBackupSettings from '@pages/Backups/data/useSaveBackupSettings'
import { Button, Form, Input, InputNumber } from 'antd'

const MIN_PART_MB = 100

const MAX_PART_MB = 2000

interface SettingsForm {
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

/** The backup settings: part size and the files to skip. */
export default function BackupSettings({ settings }: { settings: BackupSettingsValue }) {
  const { saveSettings, isSaving } = useSaveBackupSettings()

  const handleSave = (values: SettingsForm) =>
    saveSettings({
      partSizeMb: values.partSizeMb,
      skipPatterns: patternLines(values.skipPatterns ?? '')
    }).then(response => {
      if (response.code === 'SUCCESS') {
        resolveNotification().success({ message: __('The backup settings were saved.') })
      } else {
        resolveNotification().error({
          message: response.message ?? __('Something went wrong. Please try again.')
        })
      }
    })

  return (
    <Form<SettingsForm>
      layout="vertical"
      initialValues={{ partSizeMb: settings.partSizeMb, skipPatterns: settings.skipPatterns.join('\n') }}
      onFinish={handleSave}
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
      <Form.Item
        label={__('Skip these files')}
        name="skipPatterns"
        extra={__('One pattern per line. Example: wp-content/uploads/videos/*')}
      >
        <Input.TextArea rows={4} />
      </Form.Item>
      <Button type="primary" htmlType="submit" loading={isSaving}>
        {__('Save settings')}
      </Button>
    </Form>
  )
}
