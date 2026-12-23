/**
 * @vitest-environment jsdom
 */
import { type ReactNode } from 'react'

import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'

import { type RestoreRequest } from '../BackupTypes'
import RestoreRequestBanner from './RestoreRequestBanner'

const request = vi.fn()

vi.mock('@config/serverVariables', () => ({
  getServerVariable: (_key: string, fallback: unknown) => fallback,
  getOptionVariable: (_key: string, fallback: unknown) => fallback
}))
vi.mock('@common/helpers/request', () => ({ default: (options: unknown) => request(options) }))

const PENDING: RestoreRequest = {
  driveId: 1,
  backupId: '20261220-153000-a1b2c3',
  createdAt: '2026-12-20T15:30:00Z',
  size: 3072,
  siteUrl: 'https://example.com',
  requestedBy: 7,
  requestedAt: 1
}

const success = <T,>(data: T) => ({ code: 'SUCCESS', status: 'success', data, message: undefined })

const wrapper = ({ children }: { children: ReactNode }) => (
  <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}>
    {children}
  </QueryClientProvider>
)

const calls = (action: string) => request.mock.calls.filter(([options]) => options.action === action)

describe('RestoreRequestBanner', () => {
  beforeEach(() => {
    request.mockImplementation(async ({ action }: { action: string }) =>
      action === 'restore/get'
        ? success({ job: null, request: PENDING, warnings: [] })
        : success({ request: null })
    )
  })

  afterEach(() => {
    cleanup()
    request.mockReset()
  })

  it('names the backup and its size', async () => {
    render(<RestoreRequestBanner onReview={vi.fn()} />, { wrapper })

    expect(
      await screen.findByText(
        `An AI tool asked to restore the backup from ${new Date(PENDING.createdAt).toLocaleString()} (3.0 KB).`
      )
    ).toBeTruthy()
  })

  it('Reject calls the route', async () => {
    render(<RestoreRequestBanner onReview={vi.fn()} />, { wrapper })

    fireEvent.click(await screen.findByRole('button', { name: 'Reject' }))

    await waitFor(() => expect(calls('restore/request/reject')).toHaveLength(1))
  })

  it('Review opens the dialog for the requested backup', async () => {
    const onReview = vi.fn()
    render(<RestoreRequestBanner onReview={onReview} />, { wrapper })

    fireEvent.click(await screen.findByRole('button', { name: 'Review and restore' }))

    expect(onReview).toHaveBeenCalledWith({ driveId: 1, backupId: PENDING.backupId, fromRequest: true })
  })
})
