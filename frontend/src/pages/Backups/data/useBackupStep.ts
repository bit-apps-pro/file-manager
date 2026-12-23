import { type BackupJob } from '@pages/Backups/BackupTypes'
import { useQueryClient } from '@tanstack/react-query'

import { BACKUP_LIST_KEY, storeJob } from './backupKeys'
import { backupPauseHeaders } from './pauseHeaders'
import useStepLoop from './useStepLoop'

/** Steps the running backup while `active`, keeps the screen state current, and reloads the list when it ends. */
export default function useBackupStep(jobId: string | undefined, active: boolean) {
  const queryClient = useQueryClient()

  useStepLoop<BackupJob>('backups/step', jobId, active, {
    onAnswer: job => {
      storeJob(queryClient, job)
      return job?.status === 'running'
    },
    headers: () => backupPauseHeaders(queryClient),
    onEnd: () => queryClient.invalidateQueries({ queryKey: BACKUP_LIST_KEY })
  })
}
