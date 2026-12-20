/**
 * @vitest-environment jsdom
 */
import { cleanup, fireEvent, render, screen, waitFor, within } from '@testing-library/react'
import { afterEach, describe, expect, it, vi } from 'vitest'

import { type Drive } from '../DriveTypes'
import Drives from './Drives'

const deleteDrive = vi.fn(() => Promise.resolve({ code: 'SUCCESS', data: { id: 1 } }))
const signIn = vi.fn(() => Promise.resolve(true))

const drive = (overrides: Partial<Drive>): Drive => ({
  id: 1,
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
  access: { roles: {}, users: {}, guest: { enabled: false, commands: [] } },
  secretsSaved: true,
  createdAt: '',
  updatedAt: '',
  ...overrides
})

vi.mock('@config/serverVariables', () => ({
  getServerVariable: (_key: string, fallback: unknown) => fallback,
  getOptionVariable: (_key: string, fallback: unknown) => fallback
}))
vi.mock('@pages/Drives/data/useFetchDrives', () => ({
  default: () => ({
    isLoading: false,
    refetch: vi.fn(),
    roles: ['administrator', 'editor', 'author'],
    commands: ['download', 'upload'],
    services: [
      {
        id: 's3',
        label: 'S3-compatible',
        kind: 'keys' as const,
        fields: [],
        limits: { maxPartBytes: null, maxFileBytes: null, trash: false },
        guide: []
      },
      {
        id: 'google',
        label: 'Google Drive',
        kind: 'oauth' as const,
        fields: [],
        limits: { maxPartBytes: null, maxFileBytes: null, trash: true },
        guide: []
      }
    ],
    redirectUrl: 'https://example.com/redirect',
    drives: [
      drive({
        id: 1,
        name: 'Backups',
        access: {
          roles: { editor: ['download'], author: ['upload'] },
          users: { '4': ['download'] },
          guest: { enabled: true, commands: ['download'] }
        }
      }),
      drive({ id: 2, name: 'Archive', status: 'disabled' }),
      drive({ id: 3, name: 'Old keys', status: 'needs_reconnect' }),
      drive({
        id: 4,
        name: 'Work Google',
        service: 'google',
        status: 'needs_reconnect',
        settings: { statusReason: 'The access was taken away.' }
      }),
      drive({ id: 5, name: 'New Google', service: 'google', status: 'needs_reconnect', settings: {} })
    ]
  })
}))
vi.mock('@pages/Drives/data/useConnectDrive', () => ({
  default: () => ({ signIn, isConnecting: false })
}))
vi.mock('@pages/Drives/data/useToggleDrive', () => ({
  default: () => ({ toggleDrive: vi.fn(), isToggling: false })
}))
vi.mock('@pages/Drives/data/useDeleteDrive', () => ({
  default: () => ({ deleteDrive, isDeleting: false })
}))
vi.mock('@pages/Drives/data/useTestDrive', () => ({
  default: () => ({ testDrive: vi.fn(), isTesting: false })
}))
vi.mock('@pages/Drives/data/useSearchDriveUsers', () => ({
  default: () => ({ users: [], isFetching: false })
}))
vi.mock('@pages/Drives/data/useSaveDrive', () => ({
  default: () => ({ saveDrive: vi.fn(), isSaving: false })
}))

describe('Drives', () => {
  afterEach(() => {
    cleanup()
    deleteDrive.mockClear()
    signIn.mockClear()
    window.location.hash = ''
  })

  it('shows each drive with its status tag', () => {
    render(<Drives />)

    expect(
      within(screen.getByText('Backups').closest('tr') as HTMLElement).getByText('Connected')
    ).toBeTruthy()
    expect(
      within(screen.getByText('Archive').closest('tr') as HTMLElement).getByText('Off')
    ).toBeTruthy()
    expect(
      within(screen.getByText('Old keys').closest('tr') as HTMLElement).getByText('Needs reconnect')
    ).toBeTruthy()
  })

  it('used by sums up roles, users and guests', () => {
    render(<Drives />)

    expect(screen.getByText('2 roles, 1 user, guests')).toBeTruthy()
    expect(screen.getAllByText('Admins only')).toHaveLength(4)
  })

  it('remove asks before it deletes and names that cloud files stay', async () => {
    render(<Drives />)

    fireEvent.click(
      within(screen.getByText('Archive').closest('tr') as HTMLElement).getByRole('button', {
        name: 'Remove'
      })
    )

    expect(
      await screen.findByText(
        'Remove this drive? Files in the cloud stay. Only the connection is removed.'
      )
    ).toBeTruthy()
    expect(deleteDrive).not.toHaveBeenCalled()

    fireEvent.click(screen.getByRole('button', { name: 'Yes, remove' }))

    await waitFor(() => expect(deleteDrive).toHaveBeenCalledWith(2))
  })

  it('needs-reconnect drive shows its reason and Sign in again', async () => {
    render(<Drives />)

    const row = screen.getByText('Work Google').closest('tr') as HTMLElement
    expect(within(row).getByText('The access was taken away.')).toBeTruthy()
    expect(within(row).getByText('Google Drive')).toBeTruthy()
    expect(
      within(screen.getByText('New Google').closest('tr') as HTMLElement).getByText(
        'Sign in to finish connecting this drive.'
      )
    ).toBeTruthy()
    expect(
      within(screen.getByText('Old keys').closest('tr') as HTMLElement).queryByRole('button', {
        name: 'Sign in again'
      })
    ).toBeNull()

    fireEvent.click(within(row).getByRole('button', { name: 'Sign in again' }))

    await waitFor(() => expect(signIn).toHaveBeenCalledWith(4))
  })

  it('shows the sign-in result from the address', () => {
    window.history.replaceState(null, '', '/wp-admin/admin.php?page=fm#/drives?signin=bad_state&drive=4')
    render(<Drives />)

    expect(
      screen.getByText('The sign-in link is old or was already used. Start the sign-in again.')
    ).toBeTruthy()
    expect(window.location.hash).toBe('#/drives')
    expect(window.location.search).toBe('?page=fm')
  })

  it('shows a success message after a sign-in', () => {
    window.history.replaceState(null, '', '/wp-admin/admin.php?page=fm#/drives?signin=ok&drive=4')
    render(<Drives />)

    expect(screen.getByText('Signed in. The drive is ready.')).toBeTruthy()
  })
})
