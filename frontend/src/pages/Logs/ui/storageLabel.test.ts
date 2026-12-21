import { describe, expect, it, vi } from 'vitest'

import storageLabel from './storageLabel'

vi.mock('@config/serverVariables', () => ({
  getServerVariable: (_key: string, fallback: unknown) => fallback
}))

describe('storageLabel', () => {
  it('shows "Local" for the current local driver class', () => {
    expect(storageLabel('BitApps\\FM\\Providers\\FileManager\\LocalFileSystemDriver')).toBe('Local')
  })

  it('shows "Local" for the elFinder class stored by older versions', () => {
    expect(storageLabel('elFinderVolumeLocalFileSystem')).toBe('Local')
  })

  it('shows the last part of an unknown class name', () => {
    expect(storageLabel('Vendor\\Storage\\FtpDriver')).toBe('FtpDriver')
  })

  it('labels an S3 drive by its service', () => {
    expect(storageLabel('BitApps\\FM\\Drive\\Elfinder\\RemoteVolumeDriver', 's3')).toBe('S3-compatible')
  })

  it('labels the sign-in services', () => {
    expect(storageLabel('', 'google')).toBe('Google Drive')
    expect(storageLabel('', 'onedrive')).toBe('OneDrive')
    expect(storageLabel('', 'zoho')).toBe('Zoho WorkDrive')
    expect(storageLabel('', 'dropbox')).toBe('Dropbox')
  })

  it('shows the service id of an unknown drive service', () => {
    expect(storageLabel('BitApps\\FM\\Drive\\Elfinder\\RemoteVolumeDriver', 'ftp')).toBe('ftp')
  })

  it('returns an empty string when no driver is saved', () => {
    expect(storageLabel('')).toBe('')
    expect(storageLabel(undefined)).toBe('')
  })
})
