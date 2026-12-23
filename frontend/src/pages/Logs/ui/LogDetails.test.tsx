/**
 * @vitest-environment jsdom
 */
import { cleanup, render } from '@testing-library/react'
import { afterEach, describe, expect, it, vi } from 'vitest'

import LogDetails from './LogDetails'

vi.mock('@config/serverVariables', () => ({
  getServerVariable: (_key: string, fallback: unknown) => fallback
}))

describe('LogDetails', () => {
  afterEach(cleanup)

  it('shows the storage, drive name and notes of a drive event', () => {
    const { container } = render(
      <LogDetails
        details={{ service: 's3', drive: 'Backups', notes: ['The drive could not connect.'] }}
      />
    )

    expect(container.textContent).toContain('Storage: S3-compatible')
    expect(container.textContent).toContain('Drive: Backups')
    expect(container.textContent).toContain('The drive could not connect.')
    expect(container.textContent).not.toContain('Files:')
  })

  it('shows only the storage and files of a file event', () => {
    const { container } = render(
      <LogDetails
        details={{ driver: 'Vendor\\LocalFileSystemDriver', files: [{ path: '/a.txt', hash: 'h1' }] }}
      />
    )

    expect(container.textContent).toBe('Storage: LocalFiles:/a.txt')
  })
})
