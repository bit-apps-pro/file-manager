import request from '@common/helpers/request'
import { type BackupJob, type BackupStartPayload } from '@pages/Backups/BackupTypes'
import { useMutation, useQueryClient } from '@tanstack/react-query'

import { storeJob } from './backupKeys'

/** Starts a backup; the server runs it in the background too. */
export default function useStartBackup() {
  const queryClient = useQueryClient()
  const { mutateAsync, isPending } = useMutation({
    mutationFn: async (payload: BackupStartPayload) =>
      request<BackupJob>({ action: 'backups/start', data: payload }),
    onSuccess: response => {
      if (response.code === 'SUCCESS') {
        storeJob(queryClient, response.data)
      }
    }
  })

  return { startBackup: mutateAsync, isStarting: isPending }
}
