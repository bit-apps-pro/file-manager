import { type Response } from '@common/helpers/request'
import { type BackupState } from '@pages/Backups/BackupTypes'
import { type QueryClient } from '@tanstack/react-query'

import { BACKUP_STATE_KEY } from './backupKeys'

const PAUSE_KEY_HEADER = 'X-Bitapps-Fm-Pause-Key'

/** Gives the header that lets a call through the site pause, or nothing without a key. */
export function pauseHeaders(pauseKey: string | null | undefined): Record<string, string> | undefined {
  return pauseKey ? { [PAUSE_KEY_HEADER]: pauseKey } : undefined
}

/** Gives the pause headers of the backup job in the cached screen state. */
export function backupPauseHeaders(queryClient: QueryClient) {
  const state = queryClient.getQueryData<Response<BackupState>>(BACKUP_STATE_KEY)

  return pauseHeaders(state?.data?.job?.pauseKey)
}
