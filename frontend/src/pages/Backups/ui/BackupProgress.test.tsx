/**
 * @vitest-environment jsdom
 */
import { type ReactNode } from 'react'

import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { cleanup, render, screen } from '@testing-library/react'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'

import { type BackupJob, type BackupJobStatus } from '../BackupTypes'
import BackupProgress from './BackupProgress'

const request = vi.fn()

vi.mock('@config/serverVariables', () => ({
  getServerVariable: (_key: string, fallback: unknown) => fallback,
  getOptionVariable: (_key: string, fallback: unknown) => fallback
}))
vi.mock('@common/helpers/request', () => ({ default: (options: unknown) => request(options) }))
vi.mock('@pages/Backups/data/stepPacing', () => ({ default: 40 }))

const job = (
  status: BackupJobStatus,
  percent: number,
  phase: BackupJob['phase'] = 'files'
): BackupJob => ({
  id: '20261220-153000-a1b2c3',
  driveId: 1,
  status,
  phase,
  percent,
  warningCount: status === 'complete' ? 2 : 0,
  message: '',
  startedAt: 1,
  updatedAt: 2,
  pauseKey: null
})

const success = <T,>(data: T) => ({ code: 'SUCCESS', status: 'success', data, message: undefined })

const later = <T,>(value: T) =>
  new Promise<T>(resolve => {
    setTimeout(() => resolve(value), 5)
  })

const wrapper = ({ children }: { children: ReactNode }) => (
  <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}>
    {children}
  </QueryClientProvider>
)

describe('BackupProgress', () => {
  let inFlight = 0
  let maxInFlight = 0
  let steps: BackupJob[] = []
  let stepStarts: number[] = []

  beforeEach(() => {
    inFlight = 0
    maxInFlight = 0
    steps = [job('running', 30), job('running', 60), job('complete', 100, 'done')]
    stepStarts = []
    request.mockImplementation(async ({ action }: { action: string }) => {
      if (action === 'backups/get') {
        return success({
          drives: [],
          settings: {
            partSizeMb: 500,
            skipPatterns: [],
            encrypt: false,
            passphraseStatus: 'none',
            encryptionAvailable: true
          },
          job: job('running', 10, 'database')
        })
      }
      if (action === 'backups/step') {
        stepStarts.push(Date.now())
        inFlight += 1
        maxInFlight = Math.max(maxInFlight, inFlight)
        const answer = await later(success(steps.shift() ?? job('complete', 100, 'done')))
        inFlight -= 1
        return answer
      }
      return success([])
    })
  })

  afterEach(() => {
    cleanup()
    request.mockReset()
  })

  const stepCalls = () =>
    request.mock.calls.filter(([options]) => options.action === 'backups/step').length

  it('steps again after each answer until the backup is complete, one call at a time', async () => {
    render(<BackupProgress />, { wrapper })

    expect(await screen.findByText('The backup is complete. Warnings: 2')).toBeTruthy()
    await later(null)
    await later(null)

    expect(stepCalls()).toBe(3)
    expect(maxInFlight).toBe(1)
  })

  it('waits the minimum gap between the starts of two quick steps', async () => {
    render(<BackupProgress />, { wrapper })

    expect(await screen.findByText('The backup is complete. Warnings: 2')).toBeTruthy()

    const gaps = stepStarts.slice(1).map((start, index) => start - stepStarts[index])
    expect(gaps.every(gap => gap >= 35)).toBe(true)
  })

  it('shows the phase while it runs', async () => {
    steps = [job('running', 30, 'database')]
    render(<BackupProgress />, { wrapper })

    expect(await screen.findByText('Saving the database')).toBeTruthy()
  })
})
