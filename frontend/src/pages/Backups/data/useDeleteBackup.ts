import request from '@common/helpers/request'
import { useMutation, useQueryClient } from '@tanstack/react-query'

import { BACKUP_LIST_KEY } from './backupKeys'

/** Deletes one backup from a drive for good. */
export default function useDeleteBackup() {
  const queryClient = useQueryClient()
  const { mutateAsync, isPending } = useMutation({
    mutationFn: async (payload: { driveId: number; backupId: string }) =>
      request<{ backupId: string }>({ action: 'backups/delete', data: payload }),
    onSuccess: () => queryClient.invalidateQueries({ queryKey: BACKUP_LIST_KEY })
  })

  return { deleteBackup: mutateAsync, isDeleting: isPending }
}
