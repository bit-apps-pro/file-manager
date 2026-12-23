/**
 * @vitest-environment jsdom
 */
import { cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react'
import { afterEach, describe, expect, it, vi } from 'vitest'

import { type BackupSettingsValue } from '../BackupTypes'
import BackupSettings from './BackupSettings'

const saveSettings = vi.fn(() => Promise.resolve({ code: 'SUCCESS', data: {} }))

vi.mock('@config/serverVariables', () => ({
  getServerVariable: (_key: string, fallback: unknown) => fallback,
  getOptionVariable: (_key: string, fallback: unknown) => fallback
}))
vi.mock('@pages/Drives/data/useFetchDrives', () => ({
  default: () => ({
    drives: [
      { id: 1, status: 'connected', service: 'zoho' },
      { id: 2, status: 'connected', service: 'zoho' },
      { id: 3, status: 'connected', service: 's3' },
      { id: 4, status: 'needs_reconnect', service: 'google' }
    ],
    services: [
      { id: 'zoho', label: 'Zoho WorkDrive', limits: { maxPartBytes: 20 * 1048576 } },
      { id: 's3', label: 'S3-compatible', limits: { maxPartBytes: null } },
      { id: 'google', label: 'Google Drive', limits: { maxPartBytes: 50 * 1048576 } }
    ]
  })
}))
vi.mock('@pages/Backups/data/useSaveBackupSettings', () => ({
  default: () => ({ saveSettings, isSaving: false })
}))

const SETTINGS: BackupSettingsValue = {
  partSizeMb: 500,
  skipPatterns: ['*.log'],
  encrypt: false,
  passphraseStatus: 'none',
  encryptionAvailable: true
}

const WARNING = 'If you lose the passphrase, the backup cannot be restored.'

const renderSettings = (changes: Partial<BackupSettingsValue> = {}) =>
  render(<BackupSettings settings={{ ...SETTINGS, ...changes }} />)

const type = (label: string, value: string) =>
  fireEvent.change(screen.getByLabelText(label), { target: { value } })

const save = () => fireEvent.click(screen.getByRole('button', { name: 'Save settings' }))

const encryptSwitch = () =>
  screen.getByRole('switch', { name: 'Encrypt new backups' }) as HTMLButtonElement

describe('BackupSettings', () => {
  afterEach(() => {
    cleanup()
    saveSettings.mockClear()
  })

  it('refuses a part size below 100 MB', async () => {
    renderSettings()

    fireEvent.change(screen.getByLabelText('Part size (MB)'), { target: { value: '99' } })
    fireEvent.click(screen.getByRole('button', { name: 'Save settings' }))

    expect(await screen.findByText('Enter a number from 100 to 2000.')).toBeTruthy()
    expect(saveSettings).not.toHaveBeenCalled()
  })

  it('saves one skip pattern per line', async () => {
    renderSettings()

    fireEvent.change(screen.getByLabelText('Part size (MB)'), { target: { value: '200' } })
    fireEvent.change(screen.getByLabelText('Skip these files'), {
      target: { value: '*.log\n\n  wp-content/cache/*  \n' }
    })
    fireEvent.click(screen.getByRole('button', { name: 'Save settings' }))

    await waitFor(() =>
      expect(saveSettings).toHaveBeenCalledWith({
        partSizeMb: 200,
        skipPatterns: ['*.log', 'wp-content/cache/*'],
        encrypt: false
      })
    )
  })

  it('shows the warning next to the encryption switch', () => {
    renderSettings()

    expect(encryptSwitch()).toBeTruthy()
    expect(screen.getByText(WARNING)).toBeTruthy()
  })

  it('asks for the passphrase twice and blocks a mismatch', async () => {
    renderSettings()

    fireEvent.click(encryptSwitch())
    type('Passphrase', 'a long passphrase 1')
    type('Repeat the passphrase', 'a long passphrase 2')
    save()

    expect(await screen.findByText('The two passphrases do not match.')).toBeTruthy()
    expect(saveSettings).not.toHaveBeenCalled()
  })

  it('needs a passphrase to turn encryption on', async () => {
    renderSettings()

    fireEvent.click(encryptSwitch())
    save()

    expect(await screen.findByText('Set a passphrase to turn on encryption.')).toBeTruthy()
    expect(saveSettings).not.toHaveBeenCalled()
  })

  it('does not trim the passphrase', async () => {
    renderSettings()

    fireEvent.click(encryptSwitch())
    type('Passphrase', '  a b c d e f g h  ')
    type('Repeat the passphrase', '  a b c d e f g h  ')
    save()

    await waitFor(() =>
      expect(saveSettings).toHaveBeenCalledWith({
        partSizeMb: 500,
        skipPatterns: ['*.log'],
        encrypt: true,
        passphrase: '  a b c d e f g h  '
      })
    )
  })

  it('keeps a set passphrase until Change is used', async () => {
    renderSettings({ encrypt: true, passphraseStatus: 'set' })

    expect(screen.getByText('A passphrase is set.')).toBeTruthy()
    expect(screen.queryByLabelText('Passphrase')).toBeNull()
    save()
    await waitFor(() =>
      expect(saveSettings).toHaveBeenCalledWith({
        partSizeMb: 500,
        skipPatterns: ['*.log'],
        encrypt: true
      })
    )

    fireEvent.click(screen.getByRole('button', { name: 'Change' }))
    expect(screen.getByLabelText('Passphrase')).toBeTruthy()
    expect(screen.getByText('A new passphrase is used for new backups only.')).toBeTruthy()
  })

  it('removes the passphrase after a confirm', async () => {
    renderSettings({ encrypt: true, passphraseStatus: 'set' })

    fireEvent.click(screen.getByRole('button', { name: 'Remove' }))
    fireEvent.click(await screen.findByRole('button', { name: 'Yes, remove' }))

    await waitFor(() =>
      expect(saveSettings).toHaveBeenCalledWith({
        partSizeMb: 500,
        skipPatterns: ['*.log'],
        encrypt: false,
        removePassphrase: true
      })
    )
  })

  it('tells when the saved passphrase cannot be read', () => {
    renderSettings({ encrypt: true, passphraseStatus: 'unreadable' })

    expect(screen.getByText('The saved passphrase cannot be read. Set it again.')).toBeTruthy()
    expect(screen.getByLabelText('Passphrase')).toBeTruthy()
  })

  it('turns the switch off with the reason when sodium is missing', () => {
    renderSettings({ encryptionAvailable: false })

    expect(encryptSwitch().disabled).toBe(true)
    expect(
      screen.getByText('Encryption needs the PHP sodium extension, which this server does not have.')
    ).toBeTruthy()
  })

  it('backup settings show the Zoho part note', () => {
    renderSettings()

    expect(screen.getAllByText('Zoho WorkDrive drives use backup parts of at most 20 MB.')).toHaveLength(
      1
    )
    expect(screen.queryByText(/S3-compatible drives use/)).toBeNull()
    expect(screen.queryByText(/Google Drive drives use/)).toBeNull()
  })
})
