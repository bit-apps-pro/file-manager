import { type Response } from '@common/helpers/request'
import {
  type BackupJob,
  type BackupState,
  type RestoreJob,
  type RestoreState
} from '@pages/Backups/BackupTypes'
import { type QueryClient } from '@tanstack/react-query'

export const BACKUP_STATE_KEY = ['backup_state']

export const BACKUP_LIST_KEY = ['backup_list']

export const RESTORE_STATE_KEY = ['restore_state']

export const RESTORE_PREVIEW_KEY = ['restore_preview']

/** Puts a job answer from the server into the cached screen state. */
export function storeJob(queryClient: QueryClient, job: BackupJob | null) {
  queryClient.setQueryData<Response<BackupState>>(BACKUP_STATE_KEY, old =>
    old ? { ...old, data: { ...old.data, job } } : old
  )
}

/** Puts a restore answer from the server into the cached restore state. */
export function storeRestore(queryClient: QueryClient, job: RestoreJob | null) {
  queryClient.setQueryData<Response<RestoreState>>(RESTORE_STATE_KEY, old =>
    old ? { ...old, data: { ...old.data, job } } : old
  )
}
