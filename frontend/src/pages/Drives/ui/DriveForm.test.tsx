/**
 * @vitest-environment jsdom
 */
import { cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react'
import { afterEach, describe, expect, it, vi } from 'vitest'

import { type Drive, type DriveService } from '../DriveTypes'
import DriveForm from './DriveForm'

const testDrive = vi.fn()
const saveDrive = vi.fn()

vi.mock('@config/serverVariables', () => ({
  getServerVariable: (_key: string, fallback: unknown) => fallback
}))
vi.mock('@pages/Drives/data/useTestDrive', () => ({
  default: () => ({ testDrive, isTesting: false })
}))
vi.mock('@pages/Drives/data/useSaveDrive', () => ({
  default: () => ({ saveDrive, isSaving: false })
}))

const SERVICES: DriveService[] = [
  {
    id: 's3',
    label: 'S3-compatible',
    kind: 'keys',
    fields: [],
    limits: { maxPartBytes: null, maxFileBytes: null, trash: false },
    guide: []
  }
]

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

const inputOf = (label: string) => screen.getByLabelText(label) as HTMLInputElement

describe('DriveForm', () => {
  afterEach(() => {
    cleanup()
    testDrive.mockReset()
    saveDrive.mockReset()
  })

  it('a preset fills endpoint and region', async () => {
    render(<DriveForm services={SERVICES} onDone={vi.fn()} />)

    fireEvent.mouseDown(screen.getByRole('combobox', { name: 'Preset' }))
    fireEvent.click(await screen.findByText('AWS S3'))

    await waitFor(() => expect(inputOf('Endpoint').value).toBe('https://s3.us-east-1.amazonaws.com'))
    expect(inputOf('Region').value).toBe('us-east-1')
  })

  it('saved secrets show the replace placeholder and may stay empty', async () => {
    saveDrive.mockResolvedValue({ code: 'SUCCESS', data: SAVED })
    render(<DriveForm drive={SAVED} services={SERVICES} onDone={vi.fn()} />)

    expect(inputOf('Access key').placeholder).toBe('Saved. Type a new value to replace it.')
    expect(inputOf('Secret key').placeholder).toBe('Saved. Type a new value to replace it.')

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
    render(<DriveForm drive={SAVED} services={SERVICES} onDone={vi.fn()} />)

    fireEvent.click(screen.getByRole('button', { name: 'Test connection' }))

    expect(await screen.findByText('Access Denied')).toBeTruthy()
    expect(testDrive.mock.calls[0][0]).toMatchObject({ id: 7, service: 's3', settings: SAVED.settings })
  })

  it('accepts a private-network endpoint with a one-word host', async () => {
    testDrive.mockResolvedValue({ code: 'SUCCESS', data: [] })
    render(<DriveForm drive={SAVED} services={SERVICES} onDone={vi.fn()} />)

    fireEvent.change(inputOf('Endpoint'), { target: { value: 'http://minio:9000' } })
    fireEvent.click(screen.getByRole('button', { name: 'Test connection' }))

    await waitFor(() => expect(testDrive).toHaveBeenCalledTimes(1))
    expect(testDrive.mock.calls[0][0].settings.endpoint).toBe('http://minio:9000')
  })

  it('rejects an endpoint that is not an http or https address', async () => {
    render(<DriveForm drive={SAVED} services={SERVICES} onDone={vi.fn()} />)

    fireEvent.change(inputOf('Endpoint'), { target: { value: 'ftp://files.example.com' } })
    fireEvent.click(screen.getByRole('button', { name: 'Test connection' }))

    expect(await screen.findByText('Type a full address, like https://s3.example.com.')).toBeTruthy()
    expect(testDrive).not.toHaveBeenCalled()
  })
})
