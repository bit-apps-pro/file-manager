import request from '@common/helpers/request'
import { type RestorePreview, type RestoreTarget } from '@pages/Backups/BackupTypes'
import { useQuery } from '@tanstack/react-query'

import { RESTORE_PREVIEW_KEY } from './backupKeys'

/** Loads what a restore of the target backup would do; it reads only the backup's manifest. */
export default function useRestorePreview(target: RestoreTarget | null) {
  const { data, isLoading } = useQuery({
    refetchOnWindowFocus: false,
    enabled: target !== null,
    queryKey: [...RESTORE_PREVIEW_KEY, target?.driveId, target?.backupId],
    queryFn: async () =>
      request<RestorePreview>({
        action: 'restore/preview',
        method: 'GET',
        queryParam: { driveId: target?.driveId ?? 0, backupId: target?.backupId ?? '' }
      })
  })

  return {
    isLoading,
    error: data?.code === 'ERROR' ? data.message : undefined,
    preview: data?.code === 'SUCCESS' ? data.data : undefined
  }
}
