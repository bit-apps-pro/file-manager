/**
 * @vitest-environment jsdom
 */
import { type ReactNode } from 'react'

import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'

import { type RestoreJob } from '../BackupTypes'
import RestoreDecision from './RestoreDecision'

const request = vi.fn()

vi.mock('@config/serverVariables', () => ({
  getServerVariable: (_key: string, fallback: unknown) => fallback,
  getOptionVariable: (_key: string, fallback: unknown) => fallback
}))
vi.mock('@common/helpers/request', () => ({ default: (options: unknown) => request(options) }))

const WAITING: RestoreJob = {
  id: '20261220-160000-abcdef',
  backupId: '20261220-153000-a1b2c3',
  driveId: 1,
  status: 'waiting',
  phase: 'decide',
  percent: 100,
  warningCount: 1,
  message: '',
  safetyBackupId: '20261220-155900-123456',
  startedAt: 1,
  updatedAt: 2
}

const success = <T,>(data: T) => ({ code: 'SUCCESS', status: 'success', data, message: undefined })

const wrapper = ({ children }: { children: ReactNode }) => (
  <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}>
    {children}
  </QueryClientProvider>
)

const calls = (action: string) => request.mock.calls.filter(([options]) => options.action === action)

describe('RestoreDecision', () => {
  beforeEach(() => {
    request.mockImplementation(async ({ action }: { action: string }) =>
      action === 'restore/get'
        ? success({
            job: WAITING,
            request: null,
            warnings: ['Not restored (protected): wp-content/plugins/file-manager']
          })
        : success({ ...WAITING, status: 'running', phase: 'keep' })
    )
  })

  afterEach(() => {
    cleanup()
    request.mockReset()
  })

  it('asks to check the site and lists the warnings', async () => {
    render(<RestoreDecision />, { wrapper })

    expect(
      await screen.findByText(
        'The restore is done. Check your site, then keep the restored site or undo the restore.'
      )
    ).toBeTruthy()
    expect(screen.getByText('Not restored (protected): wp-content/plugins/file-manager')).toBeTruthy()
  })

  it('Keep calls restore/keep', async () => {
    render(<RestoreDecision />, { wrapper })

    fireEvent.click(await screen.findByRole('button', { name: 'Keep restored site' }))

    await waitFor(() => expect(calls('restore/keep')).toHaveLength(1))
  })

  it('Undo asks first', async () => {
    render(<RestoreDecision />, { wrapper })

    fireEvent.click(await screen.findByRole('button', { name: 'Undo restore' }))

    expect(
      await screen.findByText(
        'Undo the restore? The site is paused while the old database and files are put back.'
      )
    ).toBeTruthy()
    expect(calls('restore/undo')).toHaveLength(0)

    fireEvent.click(screen.getByRole('button', { name: 'Yes, undo' }))

    await waitFor(() => expect(calls('restore/undo')).toHaveLength(1))
  })
})
