import { useState } from 'react'

import { type RestoreJob } from '@pages/Backups/BackupTypes'
import { useQueryClient } from '@tanstack/react-query'

import { BACKUP_LIST_KEY, BACKUP_STATE_KEY, RESTORE_STATE_KEY, storeRestore } from './backupKeys'
import isLoginLost from './loginLost'
import useStepLoop from './useStepLoop'

/** Steps the restore while `active` and keeps the screen state current; stops for good and reports it when the login is gone. */
export default function useRestoreStep(jobId: string | undefined, active: boolean) {
  const queryClient = useQueryClient()
  const [loginLost, setLoginLost] = useState(false)

  useStepLoop<RestoreJob>('restore/step', jobId, active && !loginLost, {
    onAnswer: job => {
      storeRestore(queryClient, job)
      return job?.status === 'running'
    },
    onFailure: response => {
      const lost = isLoginLost(response)
      if (lost) {
        setLoginLost(true)
      }
      return lost
    },
    onEnd: () => {
      queryClient.invalidateQueries({ queryKey: RESTORE_STATE_KEY })
      queryClient.invalidateQueries({ queryKey: BACKUP_STATE_KEY })
      queryClient.invalidateQueries({ queryKey: BACKUP_LIST_KEY })
    }
  })

  return { loginLost }
}
