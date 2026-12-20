/**
 * @vitest-environment jsdom
 */
import { cleanup, fireEvent, render, screen, waitFor, within } from '@testing-library/react'
import { afterEach, describe, expect, it, vi } from 'vitest'

import { type Drive } from '../DriveTypes'
import Drives from './Drives'

const deleteDrive = vi.fn(() => Promise.resolve({ code: 'SUCCESS', data: { id: 1 } }))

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
  getServerVariable: (_key: string, fallback: unknown) => fallback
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
      }
    ],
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
      drive({ id: 3, name: 'Old keys', status: 'needs_reconnect' })
    ]
  })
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
    expect(screen.getAllByText('Admins only')).toHaveLength(2)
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
})
