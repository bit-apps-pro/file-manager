import { type BackupSettingsValue, type BackupState } from '@pages/Backups/BackupTypes'
import { useQueryClient } from '@tanstack/react-query'

import { BACKUP_STATE_KEY } from './backupKeys'
import { backupPauseHeaders } from './pauseHeaders'
import useJobStateQuery from './useJobStateQuery'

const LOADING_SETTINGS: BackupSettingsValue = {
  partSizeMb: 500,
  skipPatterns: [],
  encrypt: false,
  passphraseStatus: 'none',
  encryptionAvailable: true
}

/** Loads the drives, the backup settings and the current job; polls every 10 s while a job runs in a hidden tab. */
export default function useBackupState() {
  const queryClient = useQueryClient()
  const { state, isLoading, visible, loginLost } = useJobStateQuery<BackupState>(
    BACKUP_STATE_KEY,
    'backups/get',
    () => backupPauseHeaders(queryClient)
  )

  return {
    isLoading,
    visible,
    drives: state?.drives ?? [],
    settings: state?.settings ?? LOADING_SETTINGS,
    job: state?.job ?? null,
    loginLost
  }
}
