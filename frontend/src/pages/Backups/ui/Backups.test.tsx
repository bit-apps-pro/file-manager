/**
 * @vitest-environment jsdom
 */
import { cleanup, fireEvent, render, screen } from '@testing-library/react'
import { afterEach, describe, expect, it, vi } from 'vitest'

import { type BackupDrive, type BackupJob } from '../BackupTypes'
import Backups from './Backups'

let drives: BackupDrive[] = []
let loginLost = false
let encrypt = false
let job: Partial<BackupJob> | null = null
const listedDrive = vi.fn()

vi.mock('@config/serverVariables', () => ({
  getServerVariable: (key: string, fallback: unknown) =>
    key === 'loginURL' ? 'https://example.com/wp-login.php' : fallback,
  getOptionVariable: (_key: string, fallback: unknown) => fallback
}))
vi.mock('@pages/Backups/data/useBackupState', () => ({
  default: () => ({
    isLoading: false,
    drives,
    settings: {
      partSizeMb: 500,
      skipPatterns: [],
      encrypt,
      passphraseStatus: 'none',
      encryptionAvailable: true
    },
    job,
    loginLost
  })
}))
vi.mock('@pages/Backups/data/useBackupList', () => ({
  default: (driveId: number) => {
    listedDrive(driveId)
    return { backups: [], isLoading: false }
  }
}))
vi.mock('@pages/Backups/data/useStartBackup', () => ({
  default: () => ({ startBackup: vi.fn(), isStarting: false })
}))
vi.mock('@pages/Backups/data/useDeleteBackup', () => ({
  default: () => ({ deleteBackup: vi.fn(), isDeleting: false })
}))
vi.mock('@pages/Backups/data/useCancelBackup', () => ({
  default: () => ({ cancelBackup: vi.fn(), isCancelling: false })
}))
vi.mock('@pages/Backups/data/useBackupStep', () => ({ default: vi.fn() }))
vi.mock('@pages/Backups/data/useRestoreState', () => ({
  default: () => ({
    isLoading: false,
    visible: true,
    job: null,
    active: false,
    request: null,
    warnings: [],
    loginLost: false
  })
}))
vi.mock('@pages/Backups/data/useRestoreStep', () => ({ default: vi.fn() }))
vi.mock('@pages/Backups/data/useRestoreAction', () => ({
  default: () => ({ runAction: vi.fn(), pendingAction: undefined })
}))
vi.mock('@pages/Backups/data/useSaveBackupSettings', () => ({
  default: () => ({ saveSettings: vi.fn(), isSaving: false })
}))

describe('Backups', () => {
  afterEach(() => {
    cleanup()
    drives = []
    loginLost = false
    encrypt = false
    job = null
    listedDrive.mockClear()
  })

  it('warns that backups hold the whole database', () => {
    render(<Backups />)

    expect(
      screen.getByText(
        'Backups hold your whole database, including password hashes and keys. Anyone who can open the drive can read them.'
      )
    ).toBeTruthy()
  })

  it('says new backups are encrypted when encryption is on', () => {
    encrypt = true
    render(<Backups />)

    expect(
      screen.getByText(
        'Backups hold your whole database, including password hashes and keys. New backups are encrypted with your passphrase; backups without the Encrypted tag can be read by anyone who can open the drive.'
      )
    ).toBeTruthy()
  })

  it('asks to log in again instead of saying no drive is connected when the login is lost', () => {
    loginLost = true

    render(<Backups />)

    expect(screen.getByText('Log in again to see the restore.')).toBeTruthy()
    expect(screen.getByRole('link', { name: 'Log in' }).getAttribute('href')).toBe(
      'https://example.com/wp-login.php'
    )
    expect(screen.queryByRole('link', { name: 'Add a drive' })).toBeNull()
  })

  it('without a connected drive it links to the Drives page', () => {
    drives = [{ id: 2, name: 'Archive', status: 'disabled' }]

    render(<Backups />)

    expect(screen.getByRole('link', { name: 'Add a drive' }).getAttribute('href')).toBe('#/drives')
    expect(screen.queryByRole('button', { name: 'Back up now' })).toBeNull()
  })

  it('with a connected drive it offers a backup', () => {
    drives = [{ id: 1, name: 'Backups', status: 'connected' }]

    render(<Backups />)

    expect(screen.getByRole('button', { name: 'Back up now' })).toBeTruthy()
  })

  const TWO_DRIVES = [
    { id: 1, name: 'First', status: 'connected' },
    { id: 2, name: 'Second', status: 'connected' }
  ]

  it('starts on the drive of the last backup', () => {
    drives = TWO_DRIVES
    job = { driveId: 2, status: 'complete' }

    render(<Backups />)

    expect(listedDrive).toHaveBeenLastCalledWith(2)
  })

  it('starts on the first connected drive when the last backup drive is not connected', () => {
    drives = [...TWO_DRIVES, { id: 3, name: 'Old', status: 'disabled' }]
    job = { driveId: 3, status: 'complete' }

    render(<Backups />)

    expect(listedDrive).toHaveBeenLastCalledWith(1)
  })

  it('keeps the drive the admin chose', () => {
    drives = TWO_DRIVES
    job = { driveId: 2, status: 'complete' }
    render(<Backups />)

    fireEvent.mouseDown(screen.getByRole('combobox'))
    fireEvent.click(screen.getByTitle('First'))

    expect(listedDrive).toHaveBeenLastCalledWith(1)
  })
})
