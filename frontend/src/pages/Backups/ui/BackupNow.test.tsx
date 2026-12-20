/**
 * @vitest-environment jsdom
 */
import { cleanup, fireEvent, render, screen } from '@testing-library/react'
import { afterEach, describe, expect, it, vi } from 'vitest'

import BackupNow from './BackupNow'

const startBackup = vi.fn(() => Promise.resolve({ code: 'SUCCESS', data: {} }))

vi.mock('@config/serverVariables', () => ({
  getServerVariable: (_key: string, fallback: unknown) => fallback,
  getOptionVariable: (_key: string, fallback: unknown) => fallback
}))
vi.mock('@pages/Backups/data/useStartBackup', () => ({
  default: () => ({ startBackup, isStarting: false })
}))

const DRIVES = [{ id: 1, name: 'Backups', status: 'connected' }]

const renderNow = (running = false) =>
  render(<BackupNow drives={DRIVES} driveId={1} onDriveChange={vi.fn()} running={running} />)

const startButton = () => screen.getByRole('button', { name: 'Back up now' }) as HTMLButtonElement

describe('BackupNow', () => {
  afterEach(() => {
    cleanup()
    startBackup.mockClear()
  })

  it('start is off when nothing is chosen', () => {
    renderNow()

    fireEvent.click(screen.getByLabelText('Database'))
    fireEvent.click(screen.getByLabelText('Files in wp-content'))

    expect(startButton().disabled).toBe(true)
  })

  it('start is off while a backup runs', () => {
    renderNow(true)

    expect(startButton().disabled).toBe(true)
  })

  it('core and wp-config are shown only when files are on', () => {
    renderNow()
    expect(screen.getByLabelText('WordPress core files')).toBeTruthy()
    expect(screen.getByLabelText('wp-config.php')).toBeTruthy()

    fireEvent.click(screen.getByLabelText('Files in wp-content'))

    expect(screen.queryByLabelText('WordPress core files')).toBeNull()
    expect(screen.queryByLabelText('wp-config.php')).toBeNull()
  })

  it('sends the chosen parts', () => {
    renderNow()

    fireEvent.click(screen.getByLabelText('WordPress core files'))
    fireEvent.click(screen.getByLabelText('Pause the site during the database export'))
    fireEvent.click(startButton())

    expect(startBackup).toHaveBeenCalledWith({
      driveId: 1,
      database: true,
      files: true,
      core: true,
      wpConfig: false,
      pauseSite: true
    })
  })

  it('never sends core or wp-config without files', () => {
    renderNow()

    fireEvent.click(screen.getByLabelText('wp-config.php'))
    fireEvent.click(screen.getByLabelText('Files in wp-content'))
    fireEvent.click(startButton())

    expect(startBackup).toHaveBeenCalledWith(
      expect.objectContaining({ files: false, core: false, wpConfig: false })
    )
  })
})
