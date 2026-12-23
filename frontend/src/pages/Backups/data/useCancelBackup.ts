import request from '@common/helpers/request'
import { type BackupJob } from '@pages/Backups/BackupTypes'
import { useMutation, useQueryClient } from '@tanstack/react-query'

import { storeJob } from './backupKeys'
import { backupPauseHeaders } from './pauseHeaders'

/** Cancels the running backup; parts already on the drive are deleted. */
export default function useCancelBackup() {
  const queryClient = useQueryClient()
  const { mutateAsync, isPending } = useMutation({
    mutationFn: async () =>
      request<BackupJob | null>({
        action: 'backups/cancel',
        headers: backupPauseHeaders(queryClient)
      }),
    onSuccess: response => {
      if (response.code === 'SUCCESS') {
        storeJob(queryClient, response.data ?? null)
      }
    }
  })

  return { cancelBackup: mutateAsync, isCancelling: isPending }
}
