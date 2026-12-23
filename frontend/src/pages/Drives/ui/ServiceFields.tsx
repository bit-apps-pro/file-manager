import { useState } from 'react'

import { __ } from '@common/helpers/i18nwrap'
import { type ServiceField } from '@pages/Drives/DriveTypes'
import { Button, Form, Input, Select, Space, Switch, Typography } from 'antd'

import { MAX_SECRET_LENGTH, addressRule } from './fieldRules'

interface ServiceFieldsProps {
  fields: ServiceField[]
  secretsSaved: boolean
}

/** The editor of one field, by its type; it must be the Form.Item's direct child to get value and onChange. */
function fieldInput(field: ServiceField) {
  switch (field.type) {
    case 'select':
      return (
        <Select options={Object.entries(field.options).map(([value, label]) => ({ value, label }))} />
      )
    case 'switch':
      return <Switch />
    case 'secret':
      return <Input.Password autoComplete="new-password" />
    default:
      return <Input />
  }
}

/** A secret field of a saved drive: shows "Saved" and opens an empty input only after "Replace". */
function SecretField({ field, secretsSaved }: { field: ServiceField; secretsSaved: boolean }) {
  const [replacing, setReplacing] = useState(false)

  if (secretsSaved && !replacing) {
    return (
      <Form.Item label={field.label} extra={field.help}>
        <Space>
          <Typography.Text type="secondary">{__('Saved')}</Typography.Text>
          <Button size="small" onClick={() => setReplacing(true)}>
            {__('Replace')}
          </Button>
        </Space>
      </Form.Item>
    )
  }

  return (
    <Form.Item
      label={field.label}
      name={['secrets', field.name]}
      extra={field.help}
      rules={[{ required: field.required && !secretsSaved, max: MAX_SECRET_LENGTH }]}
    >
      {fieldInput(field)}
    </Form.Item>
  )
}

/** The rules of a plain field: required, and a full address for a url field. */
function rulesOf(field: ServiceField) {
  return [{ required: field.required }, ...(field.type === 'url' ? [addressRule] : [])]
}

/** The form inputs of a service, built from the field list the server sends. */
export default function ServiceFields({ fields, secretsSaved }: ServiceFieldsProps) {
  return (
    <>
      {fields.map(field =>
        field.type === 'secret' ? (
          <SecretField key={field.name} field={field} secretsSaved={secretsSaved} />
        ) : (
          <Form.Item
            key={field.name}
            label={field.label}
            name={['settings', field.name]}
            extra={field.help}
            valuePropName={field.type === 'switch' ? 'checked' : 'value'}
            rules={rulesOf(field)}
          >
            {fieldInput(field)}
          </Form.Item>
        )
      )}
    </>
  )
}
