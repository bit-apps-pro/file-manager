/**
 * @vitest-environment jsdom
 */
import { cleanup, fireEvent, render, screen } from '@testing-library/react'
import { Form } from 'antd'
import { afterEach, describe, expect, it, vi } from 'vitest'

import { type ServiceField } from '../DriveTypes'
import ServiceFields from './ServiceFields'

vi.mock('@config/serverVariables', () => ({
  getServerVariable: (_key: string, fallback: unknown) => fallback
}))

const FIELDS: ServiceField[] = [
  {
    name: 'clientId',
    label: 'Client ID',
    type: 'text',
    required: true,
    secret: false,
    options: {},
    help: 'Ends with .example.com.'
  },
  {
    name: 'clientSecret',
    label: 'Client secret',
    type: 'secret',
    required: true,
    secret: true,
    options: {},
    help: ''
  },
  {
    name: 'dataCenter',
    label: 'Data center',
    type: 'select',
    required: true,
    secret: false,
    options: { eu: 'Europe', us: 'United States' },
    help: ''
  },
  {
    name: 'pathStyle',
    label: 'Use path-style addresses',
    type: 'switch',
    required: false,
    secret: false,
    options: {},
    help: ''
  }
]

const renderFields = (secretsSaved = false) =>
  render(
    <Form>
      <ServiceFields fields={FIELDS} secretsSaved={secretsSaved} />
    </Form>
  )

describe('ServiceFields', () => {
  afterEach(cleanup)

  it('renders the fields of the chosen service', () => {
    renderFields()

    expect((screen.getByLabelText('Client ID') as HTMLInputElement).type).toBe('text')
    expect((screen.getByLabelText('Client secret') as HTMLInputElement).type).toBe('password')
    expect(screen.getByRole('combobox', { name: 'Data center' })).toBeTruthy()
    expect(screen.getByRole('switch', { name: 'Use path-style addresses' })).toBeTruthy()
    expect(screen.getByText('Ends with .example.com.')).toBeTruthy()
  })

  it('never shows a saved secret', () => {
    renderFields(true)

    expect(screen.queryByLabelText('Client secret')).toBeNull()
    expect(screen.getAllByText('Saved').length).toBeGreaterThan(0)

    fireEvent.click(screen.getByRole('button', { name: 'Replace' }))

    expect((screen.getByLabelText('Client secret') as HTMLInputElement).value).toBe('')
  })
})
