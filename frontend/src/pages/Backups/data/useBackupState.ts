import request from '@common/helpers/request'
import { type BackupState } from '@pages/Backups/BackupTypes'
import { useQuery } from '@tanstack/react-query'

import { BACKUP_STATE_KEY } from './backupKeys'
import isLoginLost from './loginLost'
import usePageVisible, { HIDDEN_POLL_MS } from './usePageVisible'

/** Loads the drives, the backup settings and the current job; polls every 10 s while a job runs in a hidden tab. */
export default function useBackupState() {
  const visible = usePageVisible()
  const { data, isLoading } = useQuery({
    refetchOnWindowFocus: false,
    queryKey: BACKUP_STATE_KEY,
    queryFn: async () => request<BackupState>({ action: 'backups/get', method: 'GET' }),
    refetchInterval: query =>
      !visible && query.state.data?.data?.job?.status === 'running' ? HIDDEN_POLL_MS : false,
    refetchIntervalInBackground: true
  })

  return {
    isLoading,
    visible,
    drives: data?.data?.drives ?? [],
    settings: data?.data?.settings ?? { partSizeMb: 500, skipPatterns: [] },
    job: data?.data?.job ?? null,
    loginLost: isLoginLost(data ?? null)
  }
}
