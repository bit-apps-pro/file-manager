import request from '@common/helpers/request'
import { type BackupSettingsValue } from '@pages/Backups/BackupTypes'
import { useMutation, useQueryClient } from '@tanstack/react-query'

import { BACKUP_STATE_KEY } from './backupKeys'

/** Saves the part size and the skip patterns. */
export default function useSaveBackupSettings() {
  const queryClient = useQueryClient()
  const { mutateAsync, isPending } = useMutation({
    mutationFn: async (settings: BackupSettingsValue) =>
      request<BackupSettingsValue>({ action: 'backups/settings', data: settings }),
    onSuccess: () => queryClient.invalidateQueries({ queryKey: BACKUP_STATE_KEY })
  })

  return { saveSettings: mutateAsync, isSaving: isPending }
}
