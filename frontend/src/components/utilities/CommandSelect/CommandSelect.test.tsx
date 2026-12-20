/**
 * @vitest-environment jsdom
 */
import { cleanup, fireEvent, render, screen } from '@testing-library/react'
import { afterEach, describe, expect, it, vi } from 'vitest'

import CommandSelect from './CommandSelect'

describe('CommandSelect', () => {
  afterEach(cleanup)

  it('shows the given commands and reports changes', async () => {
    const onChange = vi.fn()
    render(
      <CommandSelect
        aria-label="Commands"
        commands={['download', 'upload']}
        value={['download']}
        onChange={onChange}
      />
    )

    fireEvent.mouseDown(screen.getByRole('combobox', { name: 'Commands' }))
    fireEvent.click(await screen.findByTitle('upload'))

    expect(onChange.mock.calls[0][0]).toEqual(['download', 'upload'])
  })
})
