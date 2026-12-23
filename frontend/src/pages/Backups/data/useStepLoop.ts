import { useEffect, useRef } from 'react'

import { sleep } from '@common/helpers/globalHelpers'
import request, { type Response } from '@common/helpers/request'

import STEP_MIN_GAP_MS from './stepPacing'

const RETRY_MS = 10_000

export interface StepLoopHandlers<T> {
  /** Stores a successful answer and tells whether to step again. */
  onAnswer: (job: T | null) => boolean
  /** Tells whether a failed answer (null when the call threw) ends the loop; otherwise the loop waits and tries again. */
  onFailure?: (response: Response<T> | null) => boolean
  /** Gives extra headers for the next call. */
  headers?: () => Record<string, string> | undefined
  /** Runs once when the loop ends by itself. */
  onEnd?: () => void
}

/** Calls the step `action` again when the last call returns while `active`: never two calls at once, starts at least STEP_MIN_GAP_MS apart, and waits 10 s after a failure. */
export default function useStepLoop<T>(
  action: string,
  jobId: string | undefined,
  active: boolean,
  handlers: StepLoopHandlers<T>
) {
  const lastCall = useRef<Promise<unknown>>(Promise.resolve())
  const latest = useRef(handlers)

  useEffect(() => {
    latest.current = handlers
  })

  useEffect(() => {
    if (!active || !jobId) {
      return undefined
    }

    let stopped = false
    const stepOnce = async (): Promise<boolean> => {
      const startedAt = Date.now()
      const call = request<T | null>({ action, headers: latest.current.headers?.() })
      lastCall.current = call.catch(() => undefined)
      const response = await call.catch(() => null)
      if (stopped) {
        return false
      }
      if (response?.code !== 'SUCCESS') {
        if (latest.current.onFailure?.(response as Response<T> | null)) {
          return false
        }
        await sleep(RETRY_MS)
        return true
      }
      if (!latest.current.onAnswer(response.data ?? null)) {
        return false
      }
      await sleep(STEP_MIN_GAP_MS - (Date.now() - startedAt))
      return true
    }

    const loop = async (): Promise<void> => {
      if (!stopped && (await stepOnce())) {
        return loop()
      }
      if (!stopped) {
        latest.current.onEnd?.()
      }
      return undefined
    }

    lastCall.current.then(loop)
    return () => {
      stopped = true
    }
  }, [action, jobId, active])
}
