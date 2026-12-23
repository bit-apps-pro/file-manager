import request, { type Response } from '@common/helpers/request'
import { useMutation, useQueryClient } from '@tanstack/react-query'

import { BACKUP_STATE_KEY, RESTORE_STATE_KEY } from './backupKeys'

export type RestoreAction =
  | 'restore/start'
  | 'restore/cancel'
  | 'restore/keep'
  | 'restore/undo'
  | 'restore/request/approve'
  | 'restore/request/reject'

interface RestoreActionCall {
  action: RestoreAction
  data?: Record<string, unknown>
}

/** Sends one restore action (start, cancel, keep, undo, approve or reject a request), then reloads the restore and backup state. */
export default function useRestoreAction() {
  const queryClient = useQueryClient()
  const { mutateAsync, isPending, variables } = useMutation({
    mutationFn: async ({ action, data }: RestoreActionCall): Promise<Response<unknown>> =>
      request<unknown>({ action, data: data ?? {} }),
    onSuccess: () => {
      queryClient.invalidateQueries({ queryKey: RESTORE_STATE_KEY })
      queryClient.invalidateQueries({ queryKey: BACKUP_STATE_KEY })
    }
  })

  return { runAction: mutateAsync, pendingAction: isPending ? variables?.action : undefined }
}
