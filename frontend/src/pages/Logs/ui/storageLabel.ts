import { __ } from '@common/helpers/i18nwrap'

/** Driver class short names (new and pre-7.0 log rows) mapped to the label users see. */
const KNOWN_STORAGE_LABELS: Record<string, string> = {
  LocalFileSystemDriver: __('Local'),
  elFinderVolumeLocalFileSystem: __('Local')
}

/** Cloud drive service ids mapped to the label users see. */
const KNOWN_SERVICE_LABELS: Record<string, string> = {
  s3: __('S3-compatible'),
  google: __('Google Drive'),
  onedrive: __('OneDrive'),
  dropbox: __('Dropbox'),
  zoho: __('Zoho WorkDrive')
}

/** Returns a short, readable storage name for a log row: the drive service when saved, else the driver class. */
export default function storageLabel(driver?: string, service?: string): string {
  if (service) {
    return Object.hasOwn(KNOWN_SERVICE_LABELS, service) ? KNOWN_SERVICE_LABELS[service] : service
  }

  const driverName = driver?.split('\\').at(-1)

  return driverName && Object.hasOwn(KNOWN_STORAGE_LABELS, driverName)
    ? KNOWN_STORAGE_LABELS[driverName]
    : (driverName ?? '')
}
