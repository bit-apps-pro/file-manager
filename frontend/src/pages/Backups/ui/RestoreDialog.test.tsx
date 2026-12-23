/**
 * @vitest-environment jsdom
 */
import { type ReactNode } from 'react'

import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'

import { type RestorePreview, type RestoreTarget } from '../BackupTypes'
import RestoreDialog from './RestoreDialog'

const request = vi.fn()

vi.mock('@config/serverVariables', () => ({
  getServerVariable: (_key: string, fallback: unknown) => fallback,
  getOptionVariable: (_key: string, fallback: unknown) => fallback
}))
vi.mock('@common/helpers/request', () => ({ default: (options: unknown) => request(options) }))

const ID = '20261220-153000-a1b2c3'

const UNSIGNED =
  'This backup was changed or was made with other site keys. Type the backup ID to restore it anyway.'

const preview = (changes: Partial<RestorePreview> = {}): RestorePreview => ({
  backup: {
    id: ID,
    createdAt: '2026-12-20T15:30:00Z',
    size: 3072,
    siteUrl: 'https://example.com',
    wordpressVersion: '7.2',
    warningCount: 0
  },
  signed: true,
  sameSite: true,
  encrypted: false,
  passphraseFits: null,
  contents: { database: true, files: true },
  defaults: { database: true, sources: ['wp-content'], safetyBackup: true, trustUnsigned: false },
  needsBytes: 1024,
  freeBytes: 1_000_000,
  refusal: null,
  ...changes
})

const success = <T,>(data: T) => ({ code: 'SUCCESS', status: 'success', data, message: undefined })

const failure = (message: string) => ({ code: 'ERROR', status: 'error', data: [], message })

const WRONG = 'The passphrase is wrong.'

const wrapper = ({ children }: { children: ReactNode }) => (
  <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}>
    {children}
  </QueryClientProvider>
)

const target = (fromRequest = false): RestoreTarget => ({ driveId: 1, backupId: ID, fromRequest })

const restoreButton = () => screen.getByRole('button', { name: 'Restore' }) as HTMLButtonElement

const checkbox = (name: string) => screen.getByRole('checkbox', { name }) as HTMLInputElement

const calls = (action: string) => request.mock.calls.filter(([options]) => options.action === action)

describe('RestoreDialog', () => {
  let answer: RestorePreview

  beforeEach(() => {
    answer = preview()
    request.mockImplementation(async ({ action }: { action: string }) =>
      action === 'restore/preview' ? success(answer) : success({ id: 'r1', status: 'running' })
    )
  })

  afterEach(() => {
    cleanup()
    request.mockReset()
  })

  it('ticks the database, the files and the safety backup by default', async () => {
    render(<RestoreDialog target={target()} onClose={vi.fn()} />, { wrapper })

    await screen.findByRole('checkbox', { name: 'Database' })
    expect(checkbox('Database').checked).toBe(true)
    expect(checkbox('Files (wp-content)').checked).toBe(true)
    expect(checkbox('Make a safety backup first').checked).toBe(true)
    expect(
      screen.getByText(
        "Restore replaces this site's database and files with the backup. The site is paused while files and tables are swapped. You will likely need to log in again."
      )
    ).toBeTruthy()
  })

  it('does not offer a content the backup does not hold', async () => {
    answer = preview({ contents: { database: true, files: false } })

    render(<RestoreDialog target={target()} onClose={vi.fn()} />, { wrapper })

    await screen.findByRole('checkbox', { name: 'Database' })
    expect(screen.queryByRole('checkbox', { name: 'Files (wp-content)' })).toBeNull()
  })

  it('starts the restore with the chosen parts', async () => {
    render(<RestoreDialog target={target()} onClose={vi.fn()} />, { wrapper })

    fireEvent.click(await screen.findByRole('checkbox', { name: 'Files (wp-content)' }))
    fireEvent.click(restoreButton())

    await waitFor(() => expect(calls('restore/start')).toHaveLength(1))
    expect(calls('restore/start')[0][0].data).toEqual({
      driveId: 1,
      backupId: ID,
      options: { database: true, files: false, safetyBackup: true, trustUnsigned: false },
      typedId: ''
    })
  })

  it('an unsigned backup needs its typed ID', async () => {
    answer = preview({ signed: false })

    render(<RestoreDialog target={target()} onClose={vi.fn()} />, { wrapper })

    expect(await screen.findByText(UNSIGNED)).toBeTruthy()
    expect(restoreButton().disabled).toBe(true)

    fireEvent.change(screen.getByRole('textbox', { name: 'Backup ID' }), { target: { value: ID } })
    expect(restoreButton().disabled).toBe(false)
    fireEvent.click(restoreButton())

    await waitFor(() => expect(calls('restore/start')).toHaveLength(1))
    expect(calls('restore/start')[0][0].data.typedId).toBe(ID)
    expect(calls('restore/start')[0][0].data.options.trustUnsigned).toBe(true)
  })

  it('a refusal turns the button off and shows why', async () => {
    answer = preview({ refusal: 'Not enough free disk space. The restore needs about 9 MB.' })

    render(<RestoreDialog target={target()} onClose={vi.fn()} />, { wrapper })

    expect(
      await screen.findByText('Not enough free disk space. The restore needs about 9 MB.')
    ).toBeTruthy()
    expect(restoreButton().disabled).toBe(true)
  })

  it('a request is approved with the default choices, for the backup shown', async () => {
    render(<RestoreDialog target={target(true)} onClose={vi.fn()} />, { wrapper })

    await screen.findByRole('checkbox', { name: 'Database' })
    expect(checkbox('Database').disabled).toBe(true)
    fireEvent.click(restoreButton())

    await waitFor(() => expect(calls('restore/request/approve')).toHaveLength(1))
    expect(calls('restore/request/approve')[0][0].data).toEqual({ driveId: 1, backupId: ID })
    expect(calls('restore/start')).toHaveLength(0)
  })

  it('asks for the passphrase when the saved one does not fit', async () => {
    answer = preview({ encrypted: true, passphraseFits: false })

    render(<RestoreDialog target={target()} onClose={vi.fn()} />, { wrapper })

    const field = await screen.findByLabelText('Passphrase')
    expect(screen.getByText('This backup is encrypted. Enter its passphrase.')).toBeTruthy()
    expect(restoreButton().disabled).toBe(true)
    fireEvent.change(field, { target: { value: '  my pass phrase  ' } })
    expect(restoreButton().disabled).toBe(false)
    fireEvent.click(restoreButton())

    await waitFor(() => expect(calls('restore/start')).toHaveLength(1))
    expect(calls('restore/start')[0][0].data.passphrase).toBe('  my pass phrase  ')
  })

  it('shows a wrong passphrase under the field and keeps the dialog open', async () => {
    answer = preview({ encrypted: true, passphraseFits: false })
    const onClose = vi.fn()
    request.mockImplementation(async ({ action }: { action: string }) =>
      action === 'restore/preview' ? success(answer) : failure(WRONG)
    )

    render(<RestoreDialog target={target()} onClose={onClose} />, { wrapper })

    fireEvent.change(await screen.findByLabelText('Passphrase'), { target: { value: 'not it at all' } })
    fireEvent.click(restoreButton())

    expect(await screen.findByText(WRONG)).toBeTruthy()
    expect(onClose).not.toHaveBeenCalled()
  })

  it('sends no passphrase field when the saved one fits', async () => {
    answer = preview({ encrypted: true, passphraseFits: true })

    render(<RestoreDialog target={target()} onClose={vi.fn()} />, { wrapper })

    await screen.findByRole('checkbox', { name: 'Database' })
    expect(screen.queryByLabelText('Passphrase')).toBeNull()
    fireEvent.click(restoreButton())

    await waitFor(() => expect(calls('restore/start')).toHaveLength(1))
    expect(calls('restore/start')[0][0].data).not.toHaveProperty('passphrase')
  })

  it('a request for an encrypted backup whose passphrase does not fit cannot be approved', async () => {
    answer = preview({ encrypted: true, passphraseFits: false })

    render(<RestoreDialog target={target(true)} onClose={vi.fn()} />, { wrapper })

    expect(
      await screen.findByText(
        'This backup needs its passphrase. Start the restore from the Backups screen.'
      )
    ).toBeTruthy()
    expect(screen.queryByLabelText('Passphrase')).toBeNull()
    expect(restoreButton().disabled).toBe(true)
  })

  it('an unsigned backup from a request cannot be approved', async () => {
    answer = preview({ signed: false })

    render(<RestoreDialog target={target(true)} onClose={vi.fn()} />, { wrapper })

    expect(await screen.findByText(UNSIGNED)).toBeTruthy()
    expect(screen.queryByRole('textbox', { name: 'Backup ID' })).toBeNull()
    expect(restoreButton().disabled).toBe(true)
  })
})
