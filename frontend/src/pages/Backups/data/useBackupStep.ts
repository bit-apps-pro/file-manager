import { useEffect, useRef } from 'react'

import request from '@common/helpers/request'
import { type BackupJob } from '@pages/Backups/BackupTypes'
import { useQueryClient } from '@tanstack/react-query'

import { BACKUP_LIST_KEY, storeJob } from './backupKeys'

const RETRY_MS = 10_000

/** Waits for some milliseconds. */
const wait = (ms: number) =>
  new Promise(resolve => {
    setTimeout(resolve, ms)
  })

/** Runs backups/step again as soon as the last call returns while `active`; never two calls at once, and waits 10 s after an error. */
export default function useBackupStep(jobId: string | undefined, active: boolean) {
  const queryClient = useQueryClient()
  const lastCall = useRef<Promise<unknown>>(Promise.resolve())

  useEffect(() => {
    if (!active || !jobId) {
      return undefined
    }

    let stopped = false
    const stepOnce = async (): Promise<boolean> => {
      const call = request<BackupJob | null>({ action: 'backups/step' })
      lastCall.current = call.catch(() => undefined)
      const response = await call.catch(() => null)
      if (stopped) {
        return false
      }
      if (response?.code !== 'SUCCESS') {
        await wait(RETRY_MS)
        return true
      }
      storeJob(queryClient, response.data ?? null)
      return response.data?.status === 'running'
    }

    const loop = async (): Promise<void> => {
      if (!stopped && (await stepOnce())) {
        return loop()
      }
      if (!stopped) {
        queryClient.invalidateQueries({ queryKey: BACKUP_LIST_KEY })
      }
      return undefined
    }

    lastCall.current.then(loop)
    return () => {
      stopped = true
    }
  }, [jobId, active, queryClient])
}
