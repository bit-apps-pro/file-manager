import { type BackupState } from '@pages/Backups/BackupTypes'

import { BACKUP_STATE_KEY } from './backupKeys'
import useJobStateQuery from './useJobStateQuery'

/** Loads the drives, the backup settings and the current job; polls every 10 s while a job runs in a hidden tab. */
export default function useBackupState() {
  const { state, isLoading, visible, loginLost } = useJobStateQuery<BackupState>(
    BACKUP_STATE_KEY,
    'backups/get'
  )

  return {
    isLoading,
    visible,
    drives: state?.drives ?? [],
    settings: state?.settings ?? { partSizeMb: 500, skipPatterns: [] },
    job: state?.job ?? null,
    loginLost
  }
}
