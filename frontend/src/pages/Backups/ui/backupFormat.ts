import { __ } from '@common/helpers/i18nwrap'
import config from '@config/config'
import { type BackupFile, type BackupPhase, type RestorePhase } from '@pages/Backups/BackupTypes'

const MANIFEST = 'manifest.json'

const SIZE_UNITS = ['B', 'KB', 'MB', 'GB', 'TB']

export const PHASE_LABELS: Record<BackupPhase, string> = {
  scan: __('Listing files'),
  database: __('Saving the database'),
  files: __('Saving files'),
  manifest: __('Finishing'),
  done: __('Finishing')
}

export const RESTORE_PHASE_LABELS: Record<RestorePhase, string> = {
  safety: __('Safety backup'),
  fetch: __('Downloading and checking'),
  import: __('Preparing the database'),
  apply_files: __('Restoring files'),
  swap: __('Swapping the database'),
  decide: __('Waiting for your choice'),
  keep: __('Keeping the restored site'),
  undo: __('Undoing the restore'),
  done: __('Finishing')
}

const CONTENT_LABELS: Record<string, string> = {
  database: __('Database'),
  files: __('Files')
}

/** Shows a byte count in the largest fitting unit, like "1.5 GB". */
export function formatSize(bytes: number): string {
  let size = bytes
  let unit = 0
  while (size >= 1024 && unit < SIZE_UNITS.length - 1) {
    size /= 1024
    unit += 1
  }

  return `${unit === 0 ? size : size.toFixed(1)} ${SIZE_UNITS[unit]}`
}

/** Names what a backup holds, like "Database, Files"; unknown for a backup without a manifest. */
export function contentsLabel(contents: Record<string, boolean> | null): string {
  if (contents === null) {
    return __('Unknown')
  }

  return Object.keys(CONTENT_LABELS)
    .filter(key => contents[key])
    .map(key => CONTENT_LABELS[key])
    .join(', ')
}

/** Returns the files of a backup with the manifest last, so a partly saved download is never mistaken for a full one. */
export function inDownloadOrder(files: BackupFile[]): BackupFile[] {
  return [
    ...files.filter(file => file.name !== MANIFEST),
    ...files.filter(file => file.name === MANIFEST)
  ]
}

/** Builds an admin-ajax URL for a backup download route, with the nonce and these query fields. */
function adminDownloadUrl(route: string, fields: Record<string, string> = {}): string {
  const params = new URLSearchParams({
    action: `${config.ROUTE_PREFIX}${route}`,
    nonce: config.NONCE,
    ...fields
  })

  return `${config.AJAX_URL.replace(/^https?:/, window.location.protocol)}?${params.toString()}`
}

/** Builds the admin-ajax URL that sends one backup file. */
export function backupFileUrl(driveId: number, backupId: string, file: string): string {
  return adminDownloadUrl('backups/download', { driveId: String(driveId), backupId, file })
}

/** Builds the admin-ajax URL that sends the command-line decrypt tool. */
export function decryptToolUrl(): string {
  return adminDownloadUrl('backups/decrypt-tool')
}
