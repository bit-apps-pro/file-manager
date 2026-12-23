/**
 * @vitest-environment jsdom
 */
import { cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react'
import { afterEach, describe, expect, it, vi } from 'vitest'

import { type Drive } from '../DriveTypes'
import DriveAccess from './DriveAccess'

const saveDrive = vi.fn(() => Promise.resolve({ code: 'SUCCESS', data: {} }))

vi.mock('@config/serverVariables', () => ({
  getServerVariable: (_key: string, fallback: unknown) => fallback
}))
vi.mock('@pages/Drives/data/useSaveDrive', () => ({
  default: () => ({ saveDrive, isSaving: false })
}))
vi.mock('@pages/Drives/data/useFetchDrives', () => ({
  default: () => ({ users: [{ ID: 4, display_name: 'Ann', user_login: 'ann' }] })
}))
vi.mock('@pages/Drives/data/useSearchDriveUsers', () => ({
  default: () => ({ users: [], isFetching: false })
}))

const DRIVE: Drive = {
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
  access: {
    roles: { editor: ['download'] },
    users: { '4': ['upload'] },
    guest: { enabled: false, commands: [] }
  },
  secretsSaved: true,
  createdAt: '',
  updatedAt: ''
}

const renderAccess = () =>
  render(
    <DriveAccess
      drive={DRIVE}
      roles={['editor', 'author']}
      commands={['download', 'upload']}
      onClose={vi.fn()}
    />
  )

const savedPayload = async () => {
  fireEvent.click(screen.getByRole('button', { name: 'Save' }))
  await waitFor(() => expect(saveDrive).toHaveBeenCalledTimes(1))

  return (saveDrive.mock.calls[0] as unknown[])[0] as Record<string, unknown>
}

describe('DriveAccess', () => {
  afterEach(() => {
    cleanup()
    saveDrive.mockClear()
  })

  it('guest commands are hidden until guests are allowed', async () => {
    renderAccess()

    expect(screen.queryByRole('combobox', { name: 'Guest commands' })).toBeNull()

    fireEvent.click(screen.getByRole('switch', { name: 'Allow guests (people who are not logged in)' }))

    expect(await screen.findByRole('combobox', { name: 'Guest commands' })).toBeTruthy()
    expect(
      screen.getByText(
        'Guests can use this drive without logging in. Give them only the commands they need.'
      )
    ).toBeTruthy()
  })

  it('save sends access and no secrets', async () => {
    renderAccess()

    const payload = await savedPayload()

    expect(payload).toMatchObject({ id: 7, name: 'Backups', service: 's3', settings: DRIVE.settings })
    expect(payload.secrets).toEqual({})
    expect(payload.access).toEqual({
      roles: { editor: ['download'], author: [] },
      users: { '4': ['upload'] },
      guest: { enabled: false, commands: [] }
    })
  })

  it('a removed user is not sent', async () => {
    renderAccess()

    fireEvent.click(screen.getByRole('button', { name: 'Remove Ann' }))
    const payload = await savedPayload()

    expect((payload.access as { users: unknown }).users).toEqual({})
  })
})
