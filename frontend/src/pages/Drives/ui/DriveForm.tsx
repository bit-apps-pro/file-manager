import { useState } from 'react'

import { __ } from '@common/helpers/i18nwrap'
import { type Response } from '@common/helpers/request'
import { resolveNotification } from '@common/notificationInstance'
import {
  type Drive,
  type DriveAccessRules,
  type DriveSecrets,
  type DriveService,
  type DriveTestPayload,
  type S3Settings
} from '@pages/Drives/DriveTypes'
import useSaveDrive from '@pages/Drives/data/useSaveDrive'
import useTestDrive from '@pages/Drives/data/useTestDrive'
import { Alert, Button, Form, type FormInstance, Input, Select, Space, Switch, Typography } from 'antd'

import { S3_PRESETS } from './s3Presets'

interface DriveFormProps {
  drive?: Drive
  services: DriveService[]
  onDone: () => void
}

interface DriveFormValues {
  name: string
  service: string
  settings: S3Settings
  secrets?: DriveSecrets
}

interface TestResult {
  ok: boolean
  message: string
}

const PRESET_FIELD_ID = 'drive-preset'

/** Same limit as StorageFactory::MAX_SECRET_LENGTH on the server. */
const MAX_SECRET_LENGTH = 256

const NO_ACCESS: DriveAccessRules = { roles: {}, users: {}, guest: { enabled: false, commands: [] } }

const NEW_DRIVE: DriveFormValues = {
  name: '',
  service: 's3',
  settings: { endpoint: '', region: '', bucket: '', pathStyle: false, prefix: '', allowInsecure: false }
}

/** Keeps only the secret fields the user typed; an empty field means "keep the saved value". */
function typedSecrets(secrets: DriveSecrets | undefined): DriveSecrets {
  return Object.fromEntries(Object.entries(secrets ?? {}).filter(([, value]) => Boolean(value)))
}

type FormFields = Parameters<FormInstance<DriveFormValues>['setFields']>[0]

/** Returns the server's field errors ({"settings.bucket": [...]}) in the shape antd's form.setFields() takes. */
function fieldErrors(data: unknown): FormFields {
  if (data === null || typeof data !== 'object' || Array.isArray(data)) {
    return []
  }

  return Object.entries(data as Record<string, string[]>).map(([field, messages]) => ({
    name: field.split('.'),
    errors: messages
  })) as FormFields
}

const ENDPOINT_SCHEMES = ['http:', 'https:']

/** Tells whether the value is an http or https address with a host; one-word hosts such as "minio" are fine. */
function isEndpoint(value: string): boolean {
  try {
    const { protocol, hostname } = new URL(value)
    return ENDPOINT_SCHEMES.includes(protocol) && hostname !== ''
  } catch {
    return false
  }
}

/** Form rule for the endpoint, matching the server check: a full http or https address. */
const endpointRule = {
  validator: (_rule: unknown, value: string | undefined) =>
    !value || isEndpoint(value)
      ? Promise.resolve()
      : Promise.reject(new Error(__('Type a full address, like https://s3.example.com.')))
}

/** The add and edit form of a drive: service, preset, bucket settings, keys, test and save. */
export default function DriveForm({ drive, services, onDone }: DriveFormProps) {
  const [form] = Form.useForm<DriveFormValues>()
  const { testDrive, isTesting } = useTestDrive()
  const { saveDrive, isSaving } = useSaveDrive()
  const [testResult, setTestResult] = useState<TestResult | null>(null)
  const [presetHint, setPresetHint] = useState('')
  const secretsSaved = drive?.secretsSaved ?? false
  const secretPlaceholder = secretsSaved ? __('Saved. Type a new value to replace it.') : undefined

  const showFailure = (response: Response<unknown>) => {
    setTestResult({ ok: false, message: response.message ?? __('The connection test failed.') })
    form.setFields(fieldErrors(response.data))
  }

  const applyPreset = (presetId: string) => {
    const preset = S3_PRESETS.find(item => item.id === presetId)
    if (!preset) {
      return
    }
    form.setFieldsValue({
      settings: { endpoint: preset.endpoint, region: preset.region, pathStyle: preset.pathStyle }
    })
    setPresetHint(preset.hint)
  }

  const payloadOf = (values: DriveFormValues): DriveTestPayload => ({
    id: drive?.id,
    service: values.service,
    settings: values.settings,
    secrets: typedSecrets(values.secrets)
  })

  const runTest = (values: DriveFormValues) =>
    testDrive(payloadOf(values)).then(response => {
      if (response.code === 'SUCCESS') {
        setTestResult({ ok: true, message: __('Connected. The drive works.') })
      } else {
        showFailure(response)
      }
    })

  const handleTest = () => form.validateFields().then(runTest, () => setTestResult(null))

  const handleSave = (values: DriveFormValues) =>
    saveDrive({ ...payloadOf(values), name: values.name, access: drive?.access ?? NO_ACCESS }).then(
      response => {
        if (response.code !== 'SUCCESS') {
          showFailure(response)
          return
        }
        resolveNotification().success({ message: __('The drive was saved.') })
        onDone()
      }
    )

  return (
    <Form
      form={form}
      layout="vertical"
      initialValues={
        drive ? { name: drive.name, service: drive.service, settings: drive.settings } : NEW_DRIVE
      }
      onFinish={handleSave}
      onValuesChange={() => setTestResult(null)}
      disabled={isSaving}
    >
      <Form.Item label={__('Name')} name="name" rules={[{ required: true, whitespace: true, max: 100 }]}>
        <Input />
      </Form.Item>
      <Form.Item label={__('Service')} name="service" rules={[{ required: true }]}>
        <Select options={services.map(service => ({ value: service.id, label: service.label }))} />
      </Form.Item>
      <Form.Item label={__('Preset')} htmlFor={PRESET_FIELD_ID} extra={presetHint}>
        <Select
          id={PRESET_FIELD_ID}
          placeholder={__('Pick your provider to fill the fields below')}
          options={S3_PRESETS.map(preset => ({ value: preset.id, label: preset.label }))}
          onChange={applyPreset}
        />
      </Form.Item>
      <Form.Item
        label={__('Endpoint')}
        name={['settings', 'endpoint']}
        rules={[{ required: true }, endpointRule]}
      >
        <Input placeholder="https://s3.example.com" />
      </Form.Item>
      <Form.Item label={__('Region')} name={['settings', 'region']} rules={[{ required: true }]}>
        <Input placeholder="us-east-1" />
      </Form.Item>
      <Form.Item label={__('Bucket')} name={['settings', 'bucket']} rules={[{ required: true }]}>
        <Input />
      </Form.Item>
      <Form.Item
        label={__('Folder in the bucket')}
        name={['settings', 'prefix']}
        extra={__('Optional. The drive shows only this folder.')}
      >
        <Input placeholder="my-site/" />
      </Form.Item>
      <Form.Item
        label={__('Use path-style addresses')}
        name={['settings', 'pathStyle']}
        valuePropName="checked"
      >
        <Switch />
      </Form.Item>
      <Form.Item
        label={__('Allow http (not secure)')}
        name={['settings', 'allowInsecure']}
        valuePropName="checked"
        extra={__('Only for a server in your own private network. Files travel without encryption.')}
      >
        <Switch />
      </Form.Item>
      <Form.Item
        label={__('Access key')}
        name={['secrets', 'accessKey']}
        rules={[{ required: !secretsSaved, max: MAX_SECRET_LENGTH }]}
      >
        <Input.Password autoComplete="off" placeholder={secretPlaceholder} />
      </Form.Item>
      <Form.Item
        label={__('Secret key')}
        name={['secrets', 'secretKey']}
        rules={[{ required: !secretsSaved, max: MAX_SECRET_LENGTH }]}
      >
        <Input.Password autoComplete="new-password" placeholder={secretPlaceholder} />
      </Form.Item>
      <Typography.Paragraph type="secondary">
        {__('Use a key that can only reach this bucket. Do not use your main account key.')}
        <br />
        {__('Anyone who can reach this bucket can read the files in it.')}
      </Typography.Paragraph>
      {testResult && (
        <Alert
          style={{ marginBottom: 16 }}
          type={testResult.ok ? 'success' : 'error'}
          title={testResult.message}
          showIcon
        />
      )}
      <Space>
        <Button onClick={handleTest} loading={isTesting}>
          {__('Test connection')}
        </Button>
        <Button type="primary" htmlType="submit" loading={isSaving}>
          {__('Save')}
        </Button>
      </Space>
    </Form>
  )
}
