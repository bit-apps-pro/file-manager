/**
 * @vitest-environment jsdom
 */
import { cleanup, fireEvent, render, screen } from '@testing-library/react'
import { afterEach, describe, expect, it, vi } from 'vitest'

import StartFolderPicker from './StartFolderPicker'

const folderQuery = vi.fn()

vi.mock('@config/serverVariables', () => ({
  getServerVariable: (_key: string, fallback: unknown) => fallback
}))
vi.mock('@pages/Drives/data/useDriveFolders', () => ({
  default: (args: unknown) => folderQuery(args)
}))

const answer = (folders: { id: string; name: string; driveId?: string }[]) => ({
  folders,
  isLoading: false,
  errorMessage: ''
})

describe('StartFolderPicker', () => {
  afterEach(() => {
    cleanup()
    folderQuery.mockReset()
  })

  it('start folder picker lists roots then child folders', () => {
    const onChange = vi.fn()
    folderQuery.mockImplementation(({ parent }: { parent?: string }) =>
      parent === 'team'
        ? answer([{ id: 'plans', name: 'Plans' }])
        : answer([{ id: 'team', name: 'Team drive', driveId: 'd1' }])
    )
    render(<StartFolderPicker driveId={5} onChange={onChange} />)

    expect(screen.getByText('Main folder')).toBeTruthy()
    fireEvent.click(screen.getByRole('button', { name: 'Change' }))
    expect(folderQuery).toHaveBeenLastCalledWith({ id: 5, parent: undefined, driveId: undefined })

    fireEvent.click(screen.getByRole('button', { name: 'Team drive' }))
    expect(folderQuery).toHaveBeenLastCalledWith({ id: 5, parent: 'team', driveId: 'd1' })

    fireEvent.click(screen.getByRole('button', { name: 'Plans' }))
    fireEvent.click(screen.getByRole('button', { name: 'Use this folder' }))

    expect(onChange).toHaveBeenCalledWith({ id: 'plans', name: 'Plans', driveId: 'd1' })
  })

  it('shows plain loading and error words', () => {
    folderQuery.mockReturnValue({ folders: [], isLoading: true, errorMessage: '' })
    const { unmount } = render(
      <StartFolderPicker driveId={5} value={{ id: 'x', name: 'Backups' }} onChange={vi.fn()} />
    )

    expect(screen.getByText('Backups')).toBeTruthy()
    fireEvent.click(screen.getByRole('button', { name: 'Change' }))
    expect(screen.getByText('Loading folders...')).toBeTruthy()
    unmount()

    folderQuery.mockReturnValue({ folders: [], isLoading: false, errorMessage: 'No access' })
    render(<StartFolderPicker driveId={5} onChange={vi.fn()} />)
    fireEvent.click(screen.getByRole('button', { name: 'Change' }))
    expect(screen.getAllByText('No access').length).toBeGreaterThan(0)
  })
})
