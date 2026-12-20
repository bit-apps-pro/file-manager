import { useEffect, useRef } from 'react'

import request from '@common/helpers/request'
import { type BackupJob } from '@pages/Backups/BackupTypes'
import { useQueryClient } from '@tanstack/react-query'

import { BACKUP_LIST_KEY, storeJob } from './backupKeys'
import STEP_MIN_GAP_MS from './stepPacing'

const RETRY_MS = 10_000

/** Waits for some milliseconds. */
const wait = (ms: number) =>
  new Promise(resolve => {
    setTimeout(resolve, ms)
  })

/** Runs backups/step again when the last call returns while `active`: never two calls at once, starts at least STEP_MIN_GAP_MS apart, and waits 10 s after an error. */
export default function useBackupStep(jobId: string | undefined, active: boolean) {
  const queryClient = useQueryClient()
  const lastCall = useRef<Promise<unknown>>(Promise.resolve())

  useEffect(() => {
    if (!active || !jobId) {
      return undefined
    }

    let stopped = false
    const stepOnce = async (): Promise<boolean> => {
      const startedAt = Date.now()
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
      if (response.data?.status !== 'running') {
        return false
      }
      await wait(STEP_MIN_GAP_MS - (Date.now() - startedAt))
      return true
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
