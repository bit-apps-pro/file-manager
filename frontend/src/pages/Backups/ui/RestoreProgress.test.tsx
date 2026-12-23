/**
 * @vitest-environment jsdom
 */
import { type ReactNode } from 'react'

import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { cleanup, render, screen, waitFor } from '@testing-library/react'
import { afterEach, describe, expect, it, vi } from 'vitest'

import { type RestoreJob, type RestorePhase, type RestoreStatus } from '../BackupTypes'
import RestoreProgress from './RestoreProgress'

const request = vi.fn()

vi.mock('@config/serverVariables', () => ({
  getServerVariable: (key: string, fallback: unknown) =>
    key === 'loginURL' ? 'https://example.com/wp-login.php' : fallback,
  getOptionVariable: (_key: string, fallback: unknown) => fallback
}))
vi.mock('@common/helpers/request', () => ({ default: (options: unknown) => request(options) }))
vi.mock('@pages/Backups/data/stepPacing', () => ({ default: 40 }))

const job = (phase: RestorePhase, status: RestoreStatus = 'running'): RestoreJob => ({
  id: '20261220-160000-abcdef',
  backupId: '20261220-153000-a1b2c3',
  driveId: 1,
  status,
  phase,
  percent: 40,
  warningCount: 0,
  message: '',
  safetyBackupId: '',
  startedAt: 1,
  updatedAt: 2
})

const success = <T,>(data: T) => ({ code: 'SUCCESS', status: 'success', data, message: undefined })

const wrapper = ({ children }: { children: ReactNode }) => (
  <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}>
    {children}
  </QueryClientProvider>
)

/** Answers restore/get with this job and every step with `step`. */
function serve(current: RestoreJob, step: unknown = success(current)) {
  request.mockImplementation(async ({ action }: { action: string }) =>
    action === 'restore/get' ? success({ job: current, request: null, warnings: [] }) : step
  )
}

describe('RestoreProgress', () => {
  afterEach(() => {
    cleanup()
    request.mockReset()
  })

  it('offers Cancel while the backup is still being prepared', async () => {
    serve(job('fetch'))

    render(<RestoreProgress />, { wrapper })

    expect(await screen.findByText('Downloading and checking')).toBeTruthy()
    expect(screen.getByRole('button', { name: 'Cancel restore' })).toBeTruthy()
  })

  it('hides Cancel once files are being restored', async () => {
    serve(job('apply_files'))

    render(<RestoreProgress />, { wrapper })

    expect(await screen.findByText('Restoring files')).toBeTruthy()
    expect(screen.queryByRole('button', { name: 'Cancel restore' })).toBeNull()
  })

  it('reloads the restore state when the login is lost during the swap', async () => {
    serve(job('swap'), {
      code: 'rest_cookie_invalid_nonce',
      message: 'Cookie check failed',
      data: { status: 403 }
    })

    render(<RestoreProgress />, { wrapper })

    await waitFor(() =>
      expect(request.mock.calls.filter(([options]) => options.action === 'restore/get')).toHaveLength(2)
    )
  })

  it('sends the pause key back on the next step while the site is paused', async () => {
    serve(job('apply_files'), success({ ...job('apply_files'), pauseKey: 'k1' }))

    render(<RestoreProgress />, { wrapper })

    await waitFor(() => {
      const steps = request.mock.calls.filter(([options]) => options.action === 'restore/step')
      expect(steps.length).toBeGreaterThan(1)
      expect(steps[0][0].headers).toBeUndefined()
      expect(steps[1][0].headers).toEqual({ 'X-Bitapps-Fm-Pause-Key': 'k1' })
    })
  })

  it('shows how the restore ended', async () => {
    serve(job('done', 'undone'))

    render(<RestoreProgress />, { wrapper })

    expect(
      await screen.findByText('The restore was undone. The site is back as it was before.')
    ).toBeTruthy()
  })
})
