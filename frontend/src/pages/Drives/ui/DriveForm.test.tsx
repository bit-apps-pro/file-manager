/**
 * @vitest-environment jsdom
 */
import { cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react'
import { afterEach, describe, expect, it, vi } from 'vitest'

import { type Drive, type DriveService, type ServiceField } from '../DriveTypes'
import DriveForm from './DriveForm'

const testDrive = vi.fn()
const saveDrive = vi.fn()
const signIn = vi.fn()

vi.mock('@config/serverVariables', () => ({
  getServerVariable: (_key: string, fallback: unknown) => fallback,
  getOptionVariable: (_key: string, fallback: unknown) => fallback
}))
vi.mock('@pages/Drives/data/useConnectDrive', () => ({
  default: () => ({ signIn, isConnecting: false })
}))
vi.mock('@pages/Drives/data/useTestDrive', () => ({
  default: () => ({ testDrive, isTesting: false })
}))
vi.mock('@pages/Drives/data/useSaveDrive', () => ({
  default: () => ({ saveDrive, isSaving: false })
}))

const field = (
  name: string,
  label: string,
  type: ServiceField['type'],
  required = false
): ServiceField => ({
  name,
  label,
  type,
  required,
  secret: type === 'secret',
  options: {},
  help: ''
})

const LIMITS = { maxPartBytes: null, maxFileBytes: null, trash: false }

const S3_SERVICE: DriveService = {
  id: 's3',
  label: 'S3-compatible',
  kind: 'keys',
  fields: [
    field('endpoint', 'Endpoint', 'url', true),
    field('region', 'Region', 'text', true),
    field('bucket', 'Bucket', 'text', true),
    field('pathStyle', 'Use path-style addresses', 'switch'),
    field('prefix', 'Folder in the bucket', 'text'),
    field('allowInsecure', 'Allow http (not secure)', 'switch'),
    field('accessKey', 'Access key', 'secret', true),
    field('secretKey', 'Secret key', 'secret', true)
  ],
  limits: LIMITS,
  guide: []
}

const GOOGLE_SERVICE: DriveService = {
  id: 'google',
  label: 'Google Drive',
  kind: 'oauth',
  fields: [
    field('clientId', 'Client ID', 'text', true),
    field('clientSecret', 'Client secret', 'secret', true)
  ],
  limits: LIMITS,
  guide: ['Open the console.']
}

const SERVICES: DriveService[] = [S3_SERVICE, GOOGLE_SERVICE]

const SAVED: Drive = {
  id: 7,
  name: 'Backups',
  service: 's3',
  status: 'connected',
  settings: {
    endpoint: 'https://s3.example.com',
    region: 'us-east-1',
    bucket: 'b1',
    pathStyle: false,
    prefix: '',
    allowInsecure: false
  },
  access: { roles: { editor: ['download'] }, users: {}, guest: { enabled: false, commands: [] } },
  secretsSaved: true,
  createdAt: '',
  updatedAt: ''
}

const GOOGLE_DRIVE: Drive = {
  ...SAVED,
  id: 8,
  name: 'Google backups',
  service: 'google',
  status: 'connected',
  settings: { clientId: 'cid', startFolder: { id: 'old', name: 'Old folder' } }
}

const renderForm = (drive?: Drive) =>
  render(
    <DriveForm
      drive={drive}
      services={SERVICES}
      redirectUrl="https://example.com/redirect"
      onDone={vi.fn()}
    />
  )

const inputOf = (label: string) => screen.getByLabelText(label) as HTMLInputElement

describe('DriveForm', () => {
  afterEach(() => {
    cleanup()
    testDrive.mockReset()
    saveDrive.mockReset()
    signIn.mockReset()
  })

  it('a preset fills endpoint and region', async () => {
    renderForm()

    fireEvent.mouseDown(screen.getByRole('combobox', { name: 'Preset' }))
    fireEvent.click(await screen.findByText('AWS S3'))

    await waitFor(() => expect(inputOf('Endpoint').value).toBe('https://s3.us-east-1.amazonaws.com'))
    expect(inputOf('Region').value).toBe('us-east-1')
  })

  it('saved secrets show Saved with Replace and may stay empty', async () => {
    saveDrive.mockResolvedValue({ code: 'SUCCESS', data: SAVED })
    renderForm(SAVED)

    expect(screen.getAllByText('Saved')).toHaveLength(2)
    expect(screen.queryByLabelText('Access key')).toBeNull()

    fireEvent.click(screen.getByRole('button', { name: 'Save' }))

    await waitFor(() => expect(saveDrive).toHaveBeenCalledTimes(1))
    expect(saveDrive.mock.calls[0][0]).toMatchObject({
      id: 7,
      name: 'Backups',
      secrets: {},
      access: SAVED.access
    })
  })

  it('test connection shows the server error', async () => {
    testDrive.mockResolvedValue({ code: 'ERROR', status: 'error', message: 'Access Denied', data: [] })
    renderForm(SAVED)

    fireEvent.click(screen.getByRole('button', { name: 'Test connection' }))

    expect(await screen.findByText('Access Denied')).toBeTruthy()
    expect(testDrive.mock.calls[0][0]).toMatchObject({ id: 7, service: 's3', settings: SAVED.settings })
  })

  it('accepts a private-network endpoint with a one-word host', async () => {
    testDrive.mockResolvedValue({ code: 'SUCCESS', data: [] })
    renderForm(SAVED)

    fireEvent.change(inputOf('Endpoint'), { target: { value: 'http://minio:9000' } })
    fireEvent.click(screen.getByRole('button', { name: 'Test connection' }))

    await waitFor(() => expect(testDrive).toHaveBeenCalledTimes(1))
    expect(testDrive.mock.calls[0][0].settings.endpoint).toBe('http://minio:9000')
  })

  it('rejects an endpoint that is not an http or https address', async () => {
    renderForm(SAVED)

    fireEvent.change(inputOf('Endpoint'), { target: { value: 'ftp://files.example.com' } })
    fireEvent.click(screen.getByRole('button', { name: 'Test connection' }))

    expect(await screen.findByText('Type a full address, like https://example.com.')).toBeTruthy()
    expect(testDrive).not.toHaveBeenCalled()
  })

  it('save and sign in goes to the sign-in URL', async () => {
    saveDrive.mockResolvedValue({
      code: 'SUCCESS',
      data: { ...GOOGLE_DRIVE, id: 9, status: 'needs_reconnect' }
    })
    signIn.mockResolvedValue(true)
    renderForm()

    fireEvent.change(inputOf('Name'), { target: { value: 'Google backups' } })
    fireEvent.mouseDown(screen.getByRole('combobox', { name: 'Service' }))
    fireEvent.click(await screen.findByText('Google Drive'))
    expect(await screen.findByText('Open the console.')).toBeTruthy()
    expect(screen.queryByRole('button', { name: 'Test connection' })).toBeNull()
    fireEvent.change(inputOf('Client ID'), { target: { value: 'cid' } })
    fireEvent.change(inputOf('Client secret'), { target: { value: 'csecret' } })
    fireEvent.click(screen.getByRole('button', { name: 'Save and sign in' }))

    await waitFor(() => expect(signIn).toHaveBeenCalledWith(9))
    expect(saveDrive.mock.calls[0][0]).toMatchObject({
      service: 'google',
      settings: { clientId: 'cid' },
      secrets: { clientSecret: 'csecret' }
    })
  })

  it('a connected sign-in drive only has Save and shows its start folder', () => {
    renderForm(GOOGLE_DRIVE)

    expect(screen.getByRole('button', { name: 'Save' })).toBeTruthy()
    expect(screen.queryByRole('button', { name: 'Save and sign in' })).toBeNull()
    expect(screen.getByText('Old folder')).toBeTruthy()
  })

  it('asks before changing the start folder of a drive with backups', async () => {
    saveDrive
      .mockResolvedValueOnce({
        code: 'ERROR',
        message: 'Backups saved under the old folder will not show in the list. They stay in the cloud.',
        data: { confirm: 'startFolder' }
      })
      .mockResolvedValueOnce({ code: 'SUCCESS', data: GOOGLE_DRIVE })
    renderForm(GOOGLE_DRIVE)

    fireEvent.click(screen.getByRole('button', { name: 'Save' }))

    expect(
      await screen.findByText(
        'Backups saved under the old folder will not show in the list. They stay in the cloud.'
      )
    ).toBeTruthy()
    expect(saveDrive).toHaveBeenCalledTimes(1)
    expect(saveDrive.mock.calls[0][0].confirmStartFolder).toBeUndefined()

    fireEvent.click(screen.getByRole('button', { name: 'OK' }))

    await waitFor(() => expect(saveDrive).toHaveBeenCalledTimes(2))
    expect(saveDrive.mock.calls[1][0]).toMatchObject({
      confirmStartFolder: true,
      settings: { startFolder: { id: 'old', name: 'Old folder' } }
    })
  })
})
