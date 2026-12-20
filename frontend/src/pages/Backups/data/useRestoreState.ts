import request from '@common/helpers/request'
import { type RestoreState } from '@pages/Backups/BackupTypes'
import { useQuery } from '@tanstack/react-query'

import { RESTORE_STATE_KEY } from './backupKeys'
import isLoginLost from './loginLost'
import usePageVisible, { HIDDEN_POLL_MS } from './usePageVisible'

const ACTIVE_STATUSES = ['running', 'waiting', 'stalled']

/** Loads the current restore, its warnings and the pending restore request; polls every 10 s while a restore runs in a hidden tab. */
export default function useRestoreState() {
  const visible = usePageVisible()
  const { data, isLoading } = useQuery({
    refetchOnWindowFocus: false,
    queryKey: RESTORE_STATE_KEY,
    queryFn: async () => request<RestoreState>({ action: 'restore/get', method: 'GET' }),
    refetchInterval: query =>
      !visible && query.state.data?.data?.job?.status === 'running' ? HIDDEN_POLL_MS : false,
    refetchIntervalInBackground: true
  })
  const job = data?.data?.job ?? null

  return {
    isLoading,
    visible,
    job,
    active: job !== null && ACTIVE_STATUSES.includes(job.status),
    request: data?.data?.request ?? null,
    warnings: data?.data?.warnings ?? [],
    loginLost: isLoginLost(data ?? null)
  }
}
