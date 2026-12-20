import { useRef } from 'react'

import { type RestoreStepAnswer } from '@pages/Backups/BackupTypes'
import { useQueryClient } from '@tanstack/react-query'

import { BACKUP_LIST_KEY, BACKUP_STATE_KEY, RESTORE_STATE_KEY, storeRestore } from './backupKeys'
import isLoginLost from './loginLost'
import useStepLoop from './useStepLoop'

const PAUSE_KEY_HEADER = 'X-Bitapps-Fm-Pause-Key'

/** Steps the restore while `active`, passing the site pause with the key the last step gave; stops when the login is gone and reloads the state, which then reports it. */
export default function useRestoreStep(jobId: string | undefined, active: boolean) {
  const queryClient = useQueryClient()
  const pauseKey = useRef<string | null>(null)

  useStepLoop<RestoreStepAnswer>('restore/step', jobId, active, {
    onAnswer: answer => {
      pauseKey.current = answer?.pauseKey ?? null
      storeRestore(queryClient, answer)
      return answer?.status === 'running'
    },
    onFailure: isLoginLost,
    headers: () => (pauseKey.current ? { [PAUSE_KEY_HEADER]: pauseKey.current } : undefined),
    onEnd: () => {
      queryClient.invalidateQueries({ queryKey: RESTORE_STATE_KEY })
      queryClient.invalidateQueries({ queryKey: BACKUP_STATE_KEY })
      queryClient.invalidateQueries({ queryKey: BACKUP_LIST_KEY })
    }
  })
}
