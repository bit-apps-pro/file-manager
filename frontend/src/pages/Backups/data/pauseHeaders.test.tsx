/**
 * @vitest-environment jsdom
 */
import { type ReactNode } from 'react'

import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { cleanup, renderHook, waitFor } from '@testing-library/react'
import { afterEach, describe, expect, it, vi } from 'vitest'

import { BACKUP_STATE_KEY } from './backupKeys'
import useBackupList from './useBackupList'
import useBackupState from './useBackupState'
import useBackupStep from './useBackupStep'
import useCancelBackup from './useCancelBackup'
import useRestoreState from './useRestoreState'

const request = vi.fn()

vi.mock('@common/helpers/request', () => ({ default: (options: unknown) => request(options) }))

const PAUSE_HEADERS = { 'X-Bitapps-Fm-Pause-Key': 'a1'.repeat(16) }

const job = { id: 'job-1', status: 'running', pauseKey: 'a1'.repeat(16) }

const state = { code: 'SUCCESS', data: { drives: [], job } }

const renderWithState = <T,>(hook: () => T) => {
  const queryClient = new QueryClient({ defaultOptions: { queries: { retry: false } } })
  queryClient.setQueryData(BACKUP_STATE_KEY, state)

  return renderHook(hook, {
    wrapper: ({ children }: { children: ReactNode }) => (
      <QueryClientProvider client={queryClient}>{children}</QueryClientProvider>
    )
  })
}

describe('backup calls during the site pause', () => {
  afterEach(() => {
    cleanup()
    request.mockReset()
  })

  it('the first step sends the pause key', async () => {
    request.mockResolvedValue({ code: 'SUCCESS', data: null })

    renderWithState(() => useBackupStep('job-1', true))

    await waitFor(() =>
      expect(request).toHaveBeenCalledWith({ action: 'backups/step', headers: PAUSE_HEADERS })
    )
  })

  it('cancel sends the pause key', async () => {
    request.mockResolvedValue({ code: 'SUCCESS', data: null })
    const { result } = renderWithState(() => useCancelBackup())

    await result.current.cancelBackup()

    expect(request).toHaveBeenCalledWith({ action: 'backups/cancel', headers: PAUSE_HEADERS })
  })

  it.each([
    ['backups/list', () => useBackupList(1)],
    ['restore/get', () => useRestoreState()]
  ])('%s sends the pause key', async (action, hook) => {
    request.mockResolvedValue({ code: 'SUCCESS', data: null })

    renderWithState<unknown>(hook)

    await waitFor(() =>
      expect(request).toHaveBeenCalledWith(expect.objectContaining({ action, headers: PAUSE_HEADERS }))
    )
  })

  it('reading the backup state sends the key of the cached job', async () => {
    request.mockResolvedValue(state)

    renderWithState(() => useBackupState())

    await waitFor(() =>
      expect(request).toHaveBeenCalledWith({
        action: 'backups/get',
        method: 'GET',
        headers: PAUSE_HEADERS
      })
    )
  })
})
