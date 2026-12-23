import request from '@common/helpers/request'
import { type BackupSummary } from '@pages/Backups/BackupTypes'
import { useQuery, useQueryClient } from '@tanstack/react-query'

import { BACKUP_LIST_KEY } from './backupKeys'
import { backupPauseHeaders } from './pauseHeaders'

/** Lists this site's backups on a drive; waits until a drive is chosen. */
export default function useBackupList(driveId: number | undefined) {
  const queryClient = useQueryClient()
  const { data, isLoading, isFetching } = useQuery({
    refetchOnWindowFocus: false,
    enabled: driveId !== undefined,
    queryKey: [...BACKUP_LIST_KEY, driveId],
    queryFn: async () =>
      request<{ backups: BackupSummary[] }>({
        action: 'backups/list',
        method: 'GET',
        queryParam: { driveId: driveId ?? 0 },
        headers: backupPauseHeaders(queryClient)
      })
  })

  return {
    isLoading: isLoading || isFetching,
    error: data?.code === 'ERROR' ? data.message : undefined,
    backups: data?.data?.backups ?? []
  }
}
