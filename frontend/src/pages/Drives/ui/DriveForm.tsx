import { useState } from 'react'

import { __ } from '@common/helpers/i18nwrap'
import { type Response } from '@common/helpers/request'
import { resolveNotification } from '@common/notificationInstance'
import {
  type Drive,
  type DriveAccessRules,
  type DriveSavePayload,
  type DriveSecrets,
  type DriveService,
  type DriveSettings,
  type DriveTestPayload
} from '@pages/Drives/DriveTypes'
import useConnectDrive from '@pages/Drives/data/useConnectDrive'
import useSaveDrive from '@pages/Drives/data/useSaveDrive'
import useTestDrive from '@pages/Drives/data/useTestDrive'
import { Alert, Button, Form, type FormInstance, Input, Modal, Select, Space, Typography } from 'antd'

import PresetPicker from './PresetPicker'
import ServiceFields from './ServiceFields'
import SignInGuide from './SignInGuide'
import StartFolderPicker from './StartFolderPicker'

interface DriveFormProps {
  drive?: Drive
  services: DriveService[]
  redirectUrl: string
  onDone: () => void
}

interface DriveFormValues {
  name: string
  service: string
  settings: DriveSettings
  secrets?: DriveSecrets
}

interface TestResult {
  ok: boolean
  message: string
}

const DEFAULT_SERVICE = 's3'

const NO_ACCESS: DriveAccessRules = { roles: {}, users: {}, guest: { enabled: false, commands: [] } }

const NEW_DRIVE: DriveFormValues = { name: '', service: DEFAULT_SERVICE, settings: {} }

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

/** Tells whether the server asks to confirm a start folder change (answer 409 with data.confirm). */
function asksStartFolderConfirm(response: Response<unknown>): boolean {
  return (response.data as { confirm?: string } | null)?.confirm === 'startFolder'
}

/** The add and edit form of a drive: service, its fields, sign-in guide, start folder, test and save. */
export default function DriveForm({ drive, services, redirectUrl, onDone }: DriveFormProps) {
  const [form] = Form.useForm<DriveFormValues>()
  const [modal, modalHolder] = Modal.useModal()
  const { testDrive, isTesting } = useTestDrive()
  const { saveDrive, isSaving } = useSaveDrive()
  const { signIn, isConnecting } = useConnectDrive()
  const [testResult, setTestResult] = useState<TestResult | null>(null)
  const serviceId = Form.useWatch('service', form) ?? drive?.service ?? DEFAULT_SERVICE
  const service = services.find(item => item.id === serviceId)
  const isSignIn = service?.kind === 'oauth'
  const isConnected = drive?.status === 'connected'
  const needsSignIn = isSignIn && !isConnected

  const showFailure = (response: Response<unknown>) => {
    setTestResult({ ok: false, message: response.message ?? __('The connection test failed.') })
    form.setFields(fieldErrors(response.data))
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

  const finishSave = (saved: Drive) => {
    if (!needsSignIn) {
      resolveNotification().success({ message: __('The drive was saved.') })
      onDone()
      return
    }
    signIn(saved.id).then(started => started || onDone())
  }

  const send = (payload: DriveSavePayload): Promise<void> =>
    saveDrive(payload).then(response => {
      if (response.code === 'SUCCESS') {
        finishSave(response.data)
      } else if (asksStartFolderConfirm(response)) {
        modal.confirm({
          title: __('Change the start folder?'),
          content: response.message,
          okText: __('OK'),
          cancelText: __('Cancel'),
          onOk: () => send({ ...payload, confirmStartFolder: true })
        })
      } else {
        showFailure(response)
      }
    })

  const handleSave = (values: DriveFormValues) =>
    send({ ...payloadOf(values), name: values.name, access: drive?.access ?? NO_ACCESS })

  return (
    <Form
      form={form}
      layout="vertical"
      initialValues={
        drive ? { name: drive.name, service: drive.service, settings: drive.settings } : NEW_DRIVE
      }
      onFinish={handleSave}
      onValuesChange={() => setTestResult(null)}
      disabled={isSaving || isConnecting}
    >
      {modalHolder}
      <Form.Item label={__('Name')} name="name" rules={[{ required: true, whitespace: true, max: 100 }]}>
        <Input />
      </Form.Item>
      <Form.Item label={__('Service')} name="service" rules={[{ required: true }]}>
        <Select options={services.map(item => ({ value: item.id, label: item.label }))} />
      </Form.Item>
      {serviceId === DEFAULT_SERVICE && (
        <PresetPicker
          onPick={preset =>
            form.setFieldsValue({
              settings: { endpoint: preset.endpoint, region: preset.region, pathStyle: preset.pathStyle }
            })
          }
        />
      )}
      {isSignIn && <SignInGuide steps={service.guide} redirectUrl={redirectUrl} />}
      {service && <ServiceFields fields={service.fields} secretsSaved={drive?.secretsSaved ?? false} />}
      {isSignIn && drive && (
        <Form.Item label={__('Start folder')} name={['settings', 'startFolder']} hidden={!isConnected}>
          <StartFolderPicker driveId={drive.id} />
        </Form.Item>
      )}
      {serviceId === DEFAULT_SERVICE && (
        <Typography.Paragraph type="secondary">
          {__('Use a key that can only reach this bucket. Do not use your main account key.')}
          <br />
          {__('Anyone who can reach this bucket can read the files in it.')}
        </Typography.Paragraph>
      )}
      {testResult && (
        <Alert
          style={{ marginBottom: 16 }}
          type={testResult.ok ? 'success' : 'error'}
          title={testResult.message}
          showIcon
        />
      )}
      <Space>
        {!isSignIn && (
          <Button onClick={handleTest} loading={isTesting}>
            {__('Test connection')}
          </Button>
        )}
        <Button type="primary" htmlType="submit" loading={isSaving || isConnecting}>
          {needsSignIn ? __('Save and sign in') : __('Save')}
        </Button>
      </Space>
    </Form>
  )
}
