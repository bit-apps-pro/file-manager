/**
 * @vitest-environment jsdom
 */
import { cleanup, fireEvent, render, screen } from '@testing-library/react'
import { afterEach, describe, expect, it, vi } from 'vitest'

import SignInGuide from './SignInGuide'

vi.mock('@config/serverVariables', () => ({
  getServerVariable: (_key: string, fallback: unknown) => fallback
}))

const URL_TO_COPY = 'https://example.com/wp-admin/admin.php?page=file-manager'

describe('SignInGuide', () => {
  afterEach(() => {
    cleanup()
    vi.unstubAllGlobals()
  })

  it('shows the redirect URL with a copy button for OAuth services', async () => {
    const writeText = vi.fn(() => Promise.resolve())
    Object.assign(navigator, { clipboard: { writeText } })
    vi.stubGlobal('isSecureContext', true)
    render(<SignInGuide steps={['Open the console.', 'Create a client.']} redirectUrl={URL_TO_COPY} />)

    expect(screen.getAllByRole('listitem').map(item => item.textContent)).toEqual([
      'Open the console.',
      'Create a client.'
    ])
    expect((screen.getByLabelText('Redirect URL') as HTMLInputElement).value).toBe(URL_TO_COPY)
    expect((screen.getByLabelText('Redirect URL') as HTMLInputElement).readOnly).toBe(true)

    fireEvent.click(screen.getByRole('button', { name: 'Copy' }))

    expect(writeText).toHaveBeenCalledWith(URL_TO_COPY)
    expect(await screen.findByRole('button', { name: 'Copied' })).toBeTruthy()
  })
  it('copies the redirect URL on a site without https', async () => {
    const execCommand = vi.fn(() => true)
    Object.assign(document, { execCommand })
    vi.stubGlobal('isSecureContext', false)
    render(<SignInGuide steps={[]} redirectUrl={URL_TO_COPY} />)

    fireEvent.click(screen.getByRole('button', { name: 'Copy' }))

    expect(execCommand).toHaveBeenCalledWith('copy')
    expect(await screen.findByRole('button', { name: 'Copied' })).toBeTruthy()
  })
})
