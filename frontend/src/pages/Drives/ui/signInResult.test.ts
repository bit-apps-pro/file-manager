/**
 * @vitest-environment jsdom
 */
import { afterEach, describe, expect, it, vi } from 'vitest'

import { readSignInNotice } from './signInResult'

vi.mock('@config/serverVariables', () => ({
  getServerVariable: (_key: string, fallback: unknown) => fallback
}))

describe('readSignInNotice', () => {
  afterEach(() => {
    window.location.hash = ''
  })

  it.each(['denied', 'refused'])('mentions the OneDrive tenant ID when the sign-in is %s', result => {
    window.location.hash = `#/drives?signin=${result}`

    expect(readSignInNotice()?.type).toBe('error')
    expect(readSignInNotice()?.message).toContain('tenant ID')
  })
})
