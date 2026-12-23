/**
 * @vitest-environment jsdom
 */
import { cleanup, fireEvent, render, screen, waitFor, within } from '@testing-library/react'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'

import { type BackupSummary } from '../BackupTypes'
import BackupList from './BackupList'

const deleteBackup = vi.fn(() => Promise.resolve({ code: 'SUCCESS', data: {} }))
const openDownload = vi.fn()

vi.mock('@config/serverVariables', () => ({
  getServerVariable: (_key: string, fallback: unknown) => fallback,
  getOptionVariable: (_key: string, fallback: unknown) => fallback
}))
vi.mock('./browserDownload', () => ({
  openDownload: (url: string) => openDownload(url),
  pause: () => Promise.resolve()
}))

const COMPLETE: BackupSummary = {
  id: '20261220-153000-a1b2c3',
  createdAt: '2026-12-20T15:30:00Z',
  status: 'complete',
  size: 3072,
  contents: { database: true, files: true },
  warningCount: 0,
  files: [
    { name: 'manifest.json', size: 900 },
    { name: 'database-001.zip', size: 1024 },
    { name: 'uploads-001.zip', size: 2048 }
  ],
  format: 1,
  encrypted: false
}

const ENCRYPTED: BackupSummary = {
  ...COMPLETE,
  id: '20261221-090000-0e0e0e',
  files: [
    { name: 'manifest.json', size: 900 },
    { name: 'database-001.zip.enc', size: 1100 }
  ],
  format: 2,
  encrypted: true
}

let listed: BackupSummary[] = []

const INCOMPLETE: BackupSummary = {
  ...COMPLETE,
  id: '20261219-100000-ffffff',
  status: 'incomplete',
  contents: null,
  files: [{ name: 'database-001.zip', size: 10 }],
  format: null
}

vi.mock('@pages/Backups/data/useBackupList', () => ({
  default: () => ({ backups: listed, isLoading: false })
}))
vi.mock('@pages/Backups/data/useDeleteBackup', () => ({
  default: () => ({ deleteBackup, isDeleting: false })
}))

const rowOf = (backupId: string) =>
  screen.getAllByRole('row').find(row => row.getAttribute('data-row-key') === backupId) as HTMLElement

describe('BackupList', () => {
  beforeEach(() => {
    listed = [COMPLETE, INCOMPLETE]
  })

  afterEach(() => {
    cleanup()
    deleteBackup.mockClear()
    openDownload.mockClear()
  })

  it('tags incomplete backups', () => {
    render(<BackupList driveId={1} busy={false} onRestore={vi.fn()} />)

    expect(within(rowOf(INCOMPLETE.id)).getByText('Incomplete')).toBeTruthy()
    expect(within(rowOf(COMPLETE.id)).queryByText('Incomplete')).toBeNull()
  })

  it('marks encrypted backups and links the decrypt tool', () => {
    render(<BackupList driveId={1} busy={false} onRestore={vi.fn()} />)
    expect(screen.queryByText('Encrypted')).toBeNull()
    expect(screen.queryByRole('link', { name: 'Decrypt tool' })).toBeNull()
    cleanup()

    listed = [ENCRYPTED, COMPLETE]
    render(<BackupList driveId={1} busy={false} onRestore={vi.fn()} />)

    expect(within(rowOf(ENCRYPTED.id)).getByText('Encrypted')).toBeTruthy()
    expect(within(rowOf(COMPLETE.id)).queryByText('Encrypted')).toBeNull()
    const link = new URL(
      screen.getByRole('link', { name: 'Decrypt tool' }).getAttribute('href') ?? '',
      'https://example.com'
    )
    expect(link.searchParams.get('action')).toBe('bitapps_fm_backups/decrypt-tool')
    expect(link.searchParams.has('nonce')).toBe(true)
  })

  it('delete asks first', async () => {
    render(<BackupList driveId={1} busy={false} onRestore={vi.fn()} />)

    fireEvent.click(within(rowOf(COMPLETE.id)).getByRole('button', { name: 'Delete' }))

    expect(await screen.findByText('This deletes the backup from the drive for good.')).toBeTruthy()
    expect(deleteBackup).not.toHaveBeenCalled()

    fireEvent.click(screen.getByRole('button', { name: 'Yes, delete' }))

    await waitFor(() => expect(deleteBackup).toHaveBeenCalledWith({ driveId: 1, backupId: COMPLETE.id }))
  })

  it('offers Restore only for complete backups', () => {
    const onRestore = vi.fn()
    render(<BackupList driveId={1} busy={false} onRestore={onRestore} />)

    expect(within(rowOf(INCOMPLETE.id)).queryByRole('button', { name: 'Restore' })).toBeNull()
    fireEvent.click(within(rowOf(COMPLETE.id)).getByRole('button', { name: 'Restore' }))

    expect(onRestore).toHaveBeenCalledWith(COMPLETE)
  })

  it('turns Restore off while a backup or restore is active', () => {
    render(<BackupList driveId={1} busy onRestore={vi.fn()} />)

    expect(
      (within(rowOf(COMPLETE.id)).getByRole('button', { name: 'Restore' }) as HTMLButtonElement).disabled
    ).toBe(true)
  })

  it('download all opens every file once, the manifest last', async () => {
    render(<BackupList driveId={1} busy={false} onRestore={vi.fn()} />)

    fireEvent.click(within(rowOf(COMPLETE.id)).getByRole('button', { name: 'Download all' }))

    await waitFor(() => expect(openDownload).toHaveBeenCalledTimes(3))
    const files = openDownload.mock.calls.map(([url]) =>
      new URL(url, 'https://example.com').searchParams.get('file')
    )
    expect(files).toEqual(['database-001.zip', 'uploads-001.zip', 'manifest.json'])
    const first = new URL(openDownload.mock.calls[0][0], 'https://example.com').searchParams
    expect(first.get('action')).toBe('bitapps_fm_backups/download')
    expect(first.get('driveId')).toBe('1')
    expect(first.get('backupId')).toBe(COMPLETE.id)
  })
})
