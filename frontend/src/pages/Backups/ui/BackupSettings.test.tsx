/**
 * @vitest-environment jsdom
 */
import { cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react'
import { afterEach, describe, expect, it, vi } from 'vitest'

import BackupSettings from './BackupSettings'

const saveSettings = vi.fn(() => Promise.resolve({ code: 'SUCCESS', data: {} }))

vi.mock('@config/serverVariables', () => ({
  getServerVariable: (_key: string, fallback: unknown) => fallback,
  getOptionVariable: (_key: string, fallback: unknown) => fallback
}))
vi.mock('@pages/Backups/data/useSaveBackupSettings', () => ({
  default: () => ({ saveSettings, isSaving: false })
}))

const renderSettings = () =>
  render(<BackupSettings settings={{ partSizeMb: 500, skipPatterns: ['*.log'] }} />)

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
        skipPatterns: ['*.log', 'wp-content/cache/*']
      })
    )
  })
})
