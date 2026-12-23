/**
 * @vitest-environment jsdom
 */
import { type ReactNode } from 'react'

import { type Response } from '@common/helpers/request'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { cleanup, renderHook, waitFor } from '@testing-library/react'
import { afterEach, describe, expect, it, vi } from 'vitest'

import isLoginLost from './loginLost'
import useBackupState from './useBackupState'
import useRestoreState from './useRestoreState'

const request = vi.fn()

vi.mock('@common/helpers/request', () => ({ default: (options: unknown) => request(options) }))

const cookieFailure = {
  code: 'rest_cookie_invalid_nonce',
  message: 'Cookie check failed',
  data: { status: 403 }
}

const wrapper = ({ children }: { children: ReactNode }) => (
  <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}>
    {children}
  </QueryClientProvider>
)

describe('login loss', () => {
  afterEach(() => {
    cleanup()
    request.mockReset()
  })

  it('never reads a successful answer as a lost login', () => {
    const answer: Response<{ status: number }> = {
      code: 'SUCCESS',
      status: 'success',
      data: { status: 403, created_at: '', updated_at: '' },
      message: undefined
    }

    expect(isLoginLost(answer)).toBe(false)
  })

  it('the backup state reports a lost login instead of an empty drive list', async () => {
    request.mockResolvedValue(cookieFailure)

    const { result } = renderHook(() => useBackupState(), { wrapper })

    await waitFor(() => expect(result.current.loginLost).toBe(true))
  })

  it('the restore state reports a lost login', async () => {
    request.mockResolvedValue(cookieFailure)

    const { result } = renderHook(() => useRestoreState(), { wrapper })

    await waitFor(() => expect(result.current.loginLost).toBe(true))
  })
})
