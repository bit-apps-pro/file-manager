import { useState } from 'react'

import { __ } from '@common/helpers/i18nwrap'
import { type BackupSettingsValue } from '@pages/Backups/BackupTypes'
import { Alert, Button, Flex, Form, Input, Popconfirm, Space, Switch, Typography } from 'antd'
import { type FormInstance } from 'antd/es/form'

const MIN_PASSPHRASE_LENGTH = 12

export const ENCRYPTION_TEXT = {
  warning: __('If you lose the passphrase, the backup cannot be restored.'),
  noSodium: __('Encryption needs the PHP sodium extension, which this server does not have.'),
  unreadable: __('The saved passphrase cannot be read. Set it again.'),
  notSet: __('Set a passphrase to turn on encryption.'),
  tooShort: __('The passphrase must have at least 12 characters.'),
  mismatch: __('The two passphrases do not match.'),
  newOnly: __('A new passphrase is used for new backups only.')
}

export interface EncryptionFormValues {
  encrypt: boolean
  passphrase?: string
  passphraseRepeat?: string
}

interface EncryptionSettingsProps {
  settings: BackupSettingsValue
  form: FormInstance
  changing: boolean
  onChange: () => void
  onRemove: () => void
}

/** Checks the typed passphrase: needed to turn encryption on without a saved one, and at least 12 characters (counted like the server). */
function passphraseRule(form: FormInstance, required: boolean) {
  return {
    validator: (_rule: unknown, value: string | undefined) => {
      if (!value) {
        return required && form.getFieldValue('encrypt') === true
          ? Promise.reject(new Error(ENCRYPTION_TEXT.notSet))
          : Promise.resolve()
      }

      return [...value].length < MIN_PASSPHRASE_LENGTH
        ? Promise.reject(new Error(ENCRYPTION_TEXT.tooShort))
        : Promise.resolve()
    }
  }
}

/** Checks that the repeat matches the passphrase exactly. */
function repeatRule(form: FormInstance) {
  return {
    validator: (_rule: unknown, value: string | undefined) =>
      (value ?? '') === (form.getFieldValue('passphrase') ?? '')
        ? Promise.resolve()
        : Promise.reject(new Error(ENCRYPTION_TEXT.mismatch))
  }
}

/** The passphrase and its repeat; the values are sent exactly as typed. */
function PassphraseFields({ form, required }: { form: FormInstance; required: boolean }) {
  return (
    <>
      <Form.Item
        label={__('Passphrase')}
        name="passphrase"
        rules={[passphraseRule(form, required)]}
        extra={ENCRYPTION_TEXT.newOnly}
      >
        <Input.Password autoComplete="new-password" />
      </Form.Item>
      <Form.Item
        label={__('Repeat the passphrase')}
        name="passphraseRepeat"
        dependencies={['passphrase']}
        rules={[repeatRule(form)]}
      >
        <Input.Password autoComplete="new-password" />
      </Form.Item>
    </>
  )
}

/** A set passphrase, with Change and Remove (Remove asks first and turns encryption off). */
function PassphraseSet({ onChange, onRemove }: { onChange: () => void; onRemove: () => void }) {
  const [asking, setAsking] = useState(false)

  return (
    <Flex align="center" gap={8} style={{ marginBottom: 24 }}>
      <Typography.Text>{__('A passphrase is set.')}</Typography.Text>
      <Space>
        <Button size="small" onClick={onChange}>
          {__('Change')}
        </Button>
        <Popconfirm
          open={asking}
          onOpenChange={setAsking}
          title={__('Remove the passphrase? Encryption is turned off.')}
          okText={__('Yes, remove')}
          cancelText={__('Cancel')}
          okButtonProps={{ danger: true }}
          onConfirm={onRemove}
        >
          <Button size="small" danger>
            {__('Remove')}
          </Button>
        </Popconfirm>
      </Space>
    </Flex>
  )
}

/** The encryption switch with its warning, and the passphrase controls for the saved passphrase's status. */
export default function EncryptionSettings({
  settings,
  form,
  changing,
  onChange,
  onRemove
}: EncryptionSettingsProps) {
  const isSet = settings.passphraseStatus === 'set'

  return (
    <>
      {!settings.encryptionAvailable && (
        <Alert type="warning" showIcon title={ENCRYPTION_TEXT.noSodium} style={{ marginBottom: 16 }} />
      )}
      <Form.Item
        label={__('Encrypt new backups')}
        name="encrypt"
        valuePropName="checked"
        extra={ENCRYPTION_TEXT.warning}
      >
        <Switch disabled={!settings.encryptionAvailable} />
      </Form.Item>
      {settings.passphraseStatus === 'unreadable' && (
        <Alert type="error" showIcon title={ENCRYPTION_TEXT.unreadable} style={{ marginBottom: 16 }} />
      )}
      {isSet && !changing ? (
        <PassphraseSet onChange={onChange} onRemove={onRemove} />
      ) : (
        <PassphraseFields form={form} required={!isSet} />
      )}
    </>
  )
}
