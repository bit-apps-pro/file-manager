import { type RestoreState } from '@pages/Backups/BackupTypes'
import { useQueryClient } from '@tanstack/react-query'

import { RESTORE_STATE_KEY } from './backupKeys'
import { backupPauseHeaders } from './pauseHeaders'
import useJobStateQuery from './useJobStateQuery'

const ACTIVE_STATUSES = ['running', 'waiting', 'stalled']

/** Loads the current restore, its warnings and the pending restore request; polls every 10 s while a restore runs in a hidden tab. */
export default function useRestoreState() {
  const queryClient = useQueryClient()
  const { state, isLoading, visible, loginLost } = useJobStateQuery<RestoreState>(
    RESTORE_STATE_KEY,
    'restore/get',
    () => backupPauseHeaders(queryClient)
  )
  const job = state?.job ?? null

  return {
    isLoading,
    visible,
    job,
    active: job !== null && ACTIVE_STATUSES.includes(job.status),
    request: state?.request ?? null,
    warnings: state?.warnings ?? [],
    loginLost
  }
}
