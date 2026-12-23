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

  it('offers only the database and wp-content', () => {
    renderNow()

    expect(screen.getByLabelText('Database')).toBeTruthy()
    expect(screen.getByLabelText('Files in wp-content')).toBeTruthy()
    expect(screen.queryByLabelText('WordPress core files')).toBeNull()
    expect(screen.queryByLabelText('wp-config.php')).toBeNull()
  })

  it('sends the chosen parts', () => {
    renderNow()

    fireEvent.click(screen.getByLabelText('Files in wp-content'))
    fireEvent.click(screen.getByLabelText('Pause the site during the database export'))
    fireEvent.click(startButton())

    expect(startBackup).toHaveBeenCalledWith({
      driveId: 1,
      database: true,
      files: false,
      pauseSite: true
    })
  })

  it('explains the pause in visible text once it is chosen', () => {
    renderNow()
    const explanation = /Visitors see a maintenance message only while the database is read/

    expect(screen.queryByText(explanation)).toBeNull()
    fireEvent.click(screen.getByLabelText('Pause the site during the database export'))

    expect(screen.getByText(explanation)).toBeTruthy()
  })
})
