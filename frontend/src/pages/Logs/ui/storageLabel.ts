import { __ } from '@common/helpers/i18nwrap'

/** Driver class short names (new and pre-7.0 log rows) mapped to the label users see. */
const KNOWN_STORAGE_LABELS: Record<string, string> = {
  LocalFileSystemDriver: __('Local'),
  elFinderVolumeLocalFileSystem: __('Local')
}

/** Returns a short, readable storage name for the driver class saved in a log row. */
export default function storageLabel(driver?: string): string {
  const driverName = driver?.split('\\').at(-1)

  return driverName && Object.hasOwn(KNOWN_STORAGE_LABELS, driverName)
    ? KNOWN_STORAGE_LABELS[driverName]
    : (driverName ?? '')
}
