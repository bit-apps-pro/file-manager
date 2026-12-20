import {
  ZIP_JOB_ERROR,
  type ZipJob,
  type ZipJobApi,
  type ZipJobProgress,
  hasZipJobCode
} from './zipJobClient'

export const BUSY_RETRY_DELAY_MS = 1000

/** A step runs about 10 s, so a parallel step (e.g. another tab) frees the job well within this many retries. */
export const MAX_BUSY_RETRIES = 30

export interface RunZipJobOptions {
  signal: AbortSignal
  onProgress: (job: ZipJob) => void
  sleep?: (ms: number) => Promise<void>
}

/** Waits the given time. */
function wait(ms: number): Promise<void> {
  return new Promise(resolve => {
    setTimeout(resolve, ms)
  })
}

/** Asks the server to delete the job, without waiting for or reporting the answer. */
function cancelInBackground(api: ZipJobApi, id: string): void {
  // A failed cancel is harmless: cleanup deletes the job within the hour.
  api.cancel(id).catch(() => undefined)
}

/** Runs one step; while the job is busy, waits and tries again up to MAX_BUSY_RETRIES times. */
async function stepWithBusyRetry(
  api: ZipJobApi,
  id: string,
  { signal, sleep }: Required<Pick<RunZipJobOptions, 'signal' | 'sleep'>>,
  retries = 0
): Promise<ZipJob> {
  try {
    return await api.step(id, signal)
  } catch (error) {
    if (!hasZipJobCode(error, ZIP_JOB_ERROR.BUSY) || retries >= MAX_BUSY_RETRIES) throw error
    await sleep(BUSY_RETRY_DELAY_MS)
    signal.throwIfAborted()

    return stepWithBusyRetry(api, id, { signal, sleep }, retries + 1)
  }
}

/** Runs the next step as soon as the previous one returns, until the job is finished or cancelled. */
async function stepUntilFinished(
  api: ZipJobApi,
  job: ZipJob,
  options: Required<RunZipJobOptions>
): Promise<ZipJob | undefined> {
  if (options.signal.aborted) return undefined
  if (job.progress.finished) return job

  const next = await stepWithBusyRetry(api, job.id, options)
  if (!options.signal.aborted) options.onProgress(next)

  return stepUntilFinished(api, next, options)
}

/** Returns the share of the job that is done, 0 to 100: by bytes, or by entries when there are no bytes. */
export function progressPercent({
  bytesDone,
  bytesTotal,
  entriesDone,
  entriesTotal,
  finished
}: ZipJobProgress): number {
  if (finished) return 100
  if (bytesTotal > 0) return Math.floor((bytesDone / bytesTotal) * 100)
  if (entriesTotal > 0) return Math.floor((entriesDone / entriesTotal) * 100)

  return 0
}

/**
 * Starts a zip job and runs its steps back to back until it is finished.
 * Resolves with the finished job, or undefined when the signal cancels it (the job is then deleted on the server).
 */
export async function runZipJob(
  api: ZipJobApi,
  targets: string[],
  { signal, onProgress, sleep = wait }: RunZipJobOptions
): Promise<ZipJob | undefined> {
  // The start is never aborted: the job ID it returns is needed to delete the job.
  const job = await api.start(targets)
  const cancelJob = () => cancelInBackground(api, job.id)
  if (signal.aborted) {
    cancelJob()
    return undefined
  }

  signal.addEventListener('abort', cancelJob, { once: true })
  try {
    onProgress(job)

    return await stepUntilFinished(api, job, { signal, onProgress, sleep })
  } catch (error) {
    if (signal.aborted) return undefined
    throw error
  } finally {
    signal.removeEventListener('abort', cancelJob)
  }
}
