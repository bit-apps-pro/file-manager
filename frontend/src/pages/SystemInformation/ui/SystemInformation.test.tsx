import { cleanup, render, screen } from '@testing-library/react'
import { afterEach, describe, expect, it, vi } from 'vitest'

import SystemInformation from './SystemInformation'

/**
 * @vitest-environment jsdom
 */

const sysInfo = vi.hoisted(() => ({ value: {} as Record<string, unknown> }))

vi.mock('@config/config', () => ({
  default: {
    get SYS_INFO() {
      return sysInfo.value
    }
  }
}))

vi.mock('@config/serverVariables', () => ({
  getServerVariable: (_key: string, fallback: unknown) => fallback
}))

describe('SystemInformation temp folder row', () => {
  afterEach(cleanup)

  it('shows the path and that it is writable', () => {
    sysInfo.value = { tempDir: '/uploads/file-manager/.tmp', tempDirWritable: true }
    render(<SystemInformation />)
    expect(screen.getByText('Temp folder:')).toBeTruthy()
    expect(screen.getByText(/\/uploads\/file-manager\/\.tmp \(writable\)/)).toBeTruthy()
  })

  it('shows that it is not writable', () => {
    sysInfo.value = { tempDir: '/uploads/file-manager/.tmp', tempDirWritable: false }
    render(<SystemInformation />)
    expect(screen.getByText(/\(not writable\)/)).toBeTruthy()
  })
})
