/**
 * @vitest-environment jsdom
 */
import { type ReactNode } from 'react'

import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { renderHook, waitFor } from '@testing-library/react'
import { afterEach, describe, expect, it, vi } from 'vitest'

import useConnectDrive from './useConnectDrive'

const request = vi.fn()
const assign = vi.fn()

vi.mock('@config/serverVariables', () => ({
  getServerVariable: (_key: string, fallback: unknown) => fallback
}))
vi.mock('@common/helpers/request', () => ({ default: (args: unknown) => request(args) }))

const wrapper = ({ children }: { children: ReactNode }) => (
  <QueryClientProvider client={new QueryClient()}>{children}</QueryClientProvider>
)

describe('useConnectDrive', () => {
  afterEach(() => {
    request.mockReset()
    assign.mockReset()
    vi.unstubAllGlobals()
  })

  it('sends the browser to the sign-in URL', async () => {
    vi.stubGlobal('location', { ...window.location, assign })
    request.mockResolvedValue({ code: 'SUCCESS', data: { url: 'https://accounts.example.com/auth' } })
    const { result } = renderHook(() => useConnectDrive(), { wrapper })

    await result.current.signIn(9)

    await waitFor(() => expect(assign).toHaveBeenCalledWith('https://accounts.example.com/auth'))
    expect(request).toHaveBeenCalledWith({ action: 'drives/connect', data: { id: 9 } })
  })

  it('stays on the page and returns false when the server refuses', async () => {
    vi.stubGlobal('location', { ...window.location, assign })
    request.mockResolvedValue({ code: 'ERROR', message: 'No', data: [] })
    const { result } = renderHook(() => useConnectDrive(), { wrapper })

    expect(await result.current.signIn(9)).toBe(false)
    expect(assign).not.toHaveBeenCalled()
  })
})
