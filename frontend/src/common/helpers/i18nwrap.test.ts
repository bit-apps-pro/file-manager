import { describe, expect, it, vi } from 'vitest'

import { sprintf } from './i18nwrap'

vi.mock('@config/serverVariables', () => ({
  getServerVariable: (_key: string, fallback: unknown) => fallback
}))

describe('sprintf', () => {
  it('fills plain placeholders in order', () => {
    expect(sprintf('And %s of %s', 'one', 'two')).toBe('And one of two')
  })

  it('fills numbered placeholders by number, so a translation can change the order', () => {
    expect(sprintf('%2$s is free; needs %1$s', '5 MB', '9 GB')).toBe('9 GB is free; needs 5 MB')
  })

  it('keeps a placeholder or "$&" inside a value as text', () => {
    expect(sprintf('%s and %s', '%s', '$&')).toBe('%s and $&')
  })

  it('leaves text alone when there is no placeholder or no value', () => {
    expect(sprintf('100% done', 'x')).toBe('100% done')
    expect(sprintf('Needs %s')).toBe('Needs %s')
  })
})
