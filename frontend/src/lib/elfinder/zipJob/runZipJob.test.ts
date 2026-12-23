import { describe, expect, it, vi } from 'vitest'

import { BUSY_RETRY_DELAY_MS, MAX_BUSY_RETRIES, progressPercent, runZipJob } from './runZipJob'
import { type ZipJob, type ZipJobApi, ZipJobError } from './zipJobClient'

vi.mock('@config/serverVariables', () => ({
  getServerVariable: (_key: string, fallback: unknown) => fallback
}))

/** Returns a job snapshot with the given bytes done out of 100. */
function jobAt(bytesDone: number): ZipJob {
  return {
    id: 'job1',
    status: bytesDone >= 100 ? 'finished' : 'running',
    zipName: 'photos.zip',
    progress: { bytesDone, bytesTotal: 100, entriesDone: 0, entriesTotal: 4, finished: bytesDone >= 100 }
  }
}

/** Returns a fake client whose start and step answer the given snapshots or errors in order. */
function fakeApi(
  start: ZipJob,
  steps: Array<ZipJob | Error>
): ZipJobApi & { step: ReturnType<typeof vi.fn> } {
  const step = vi.fn()
  steps.forEach(answer => {
    step.mockImplementationOnce(async () => {
      if (answer instanceof Error) throw answer
      return answer
    })
  })
  return {
    start: vi.fn(async () => start),
    step,
    cancel: vi.fn(async () => undefined),
    downloadUrl: vi.fn(() => 'https://example.test/zip')
  }
}

const busy = () => new ZipJobError('BUSY', 'The zip is busy.')
const noSleep = vi.fn(async () => undefined)

describe('runZipJob', () => {
  it('runs steps back to back until the job is finished', async () => {
    const api = fakeApi(jobAt(0), [jobAt(40), jobAt(80), jobAt(100)])
    const onProgress = vi.fn()

    const job = await runZipJob(api, ['l1_a'], {
      signal: new AbortController().signal,
      onProgress,
      sleep: noSleep
    })

    expect(job?.progress.finished).toBe(true)
    expect(api.start).toHaveBeenCalledWith(['l1_a'])
    expect(api.step).toHaveBeenCalledTimes(3)
    expect(api.step).toHaveBeenCalledWith('job1', expect.any(AbortSignal))
    expect(onProgress.mock.calls.map(([snapshot]) => snapshot.progress.bytesDone)).toEqual([
      0, 40, 80, 100
    ])
    expect(noSleep).not.toHaveBeenCalled()
  })

  it('does not step a job that the start already finished', async () => {
    const api = fakeApi(jobAt(100), [])

    const job = await runZipJob(api, ['l1_a'], {
      signal: new AbortController().signal,
      onProgress: vi.fn(),
      sleep: noSleep
    })

    expect(job?.id).toBe('job1')
    expect(api.step).not.toHaveBeenCalled()
  })

  it('waits about a second and retries the step while the job is busy', async () => {
    const api = fakeApi(jobAt(0), [busy(), busy(), jobAt(100)])
    const sleep = vi.fn(async () => undefined)

    const job = await runZipJob(api, ['l1_a'], {
      signal: new AbortController().signal,
      onProgress: vi.fn(),
      sleep
    })

    expect(job?.progress.finished).toBe(true)
    expect(api.step).toHaveBeenCalledTimes(3)
    expect(sleep).toHaveBeenCalledTimes(2)
    expect(sleep).toHaveBeenCalledWith(BUSY_RETRY_DELAY_MS)
  })

  it('stops retrying when Cancel comes during the busy wait', async () => {
    const controller = new AbortController()
    const api = fakeApi(jobAt(0), [busy(), jobAt(100)])
    const sleep = vi.fn(async () => controller.abort())

    const job = await runZipJob(api, ['l1_a'], { signal: controller.signal, onProgress: vi.fn(), sleep })

    expect(job).toBeUndefined()
    expect(api.step).toHaveBeenCalledTimes(1)
    expect(api.cancel).toHaveBeenCalledExactlyOnceWith('job1')
  })

  it('gives up after the busy retry limit', async () => {
    const api = fakeApi(
      jobAt(0),
      Array.from({ length: MAX_BUSY_RETRIES + 1 }, () => busy())
    )

    await expect(
      runZipJob(api, ['l1_a'], {
        signal: new AbortController().signal,
        onProgress: vi.fn(),
        sleep: noSleep
      })
    ).rejects.toMatchObject({ code: 'BUSY' })
    expect(api.step).toHaveBeenCalledTimes(MAX_BUSY_RETRIES + 1)
  })

  it('stops at the first other error and does not retry it', async () => {
    const api = fakeApi(jobAt(0), [jobAt(50), new ZipJobError('NO_SPACE', 'No disk space.'), jobAt(100)])

    await expect(
      runZipJob(api, ['l1_a'], {
        signal: new AbortController().signal,
        onProgress: vi.fn(),
        sleep: noSleep
      })
    ).rejects.toMatchObject({ code: 'NO_SPACE', message: 'No disk space.' })
    expect(api.step).toHaveBeenCalledTimes(2)
  })

  it('passes a start error on unchanged', async () => {
    const api = fakeApi(jobAt(0), [])
    api.start = vi.fn(async () => {
      throw new ZipJobError('NOT_SUPPORTED', 'Use the normal download.')
    })

    await expect(
      runZipJob(api, ['l1_a'], {
        signal: new AbortController().signal,
        onProgress: vi.fn(),
        sleep: noSleep
      })
    ).rejects.toMatchObject({ code: 'NOT_SUPPORTED' })
  })

  it('on Cancel sends the cancel request and runs no more steps', async () => {
    const controller = new AbortController()
    const api = fakeApi(jobAt(0), [jobAt(30), jobAt(60), jobAt(100)])
    const onProgress = vi.fn((snapshot: ZipJob) => {
      if (snapshot.progress.bytesDone === 30) controller.abort()
    })

    const job = await runZipJob(api, ['l1_a'], { signal: controller.signal, onProgress, sleep: noSleep })

    expect(job).toBeUndefined()
    expect(api.cancel).toHaveBeenCalledExactlyOnceWith('job1')
    expect(api.step).toHaveBeenCalledTimes(1)
  })

  it('stays quiet when Cancel aborts the running step', async () => {
    const controller = new AbortController()
    const api = fakeApi(jobAt(0), [])
    api.step.mockImplementationOnce(async () => {
      controller.abort()
      throw new DOMException('Aborted', 'AbortError')
    })

    const job = await runZipJob(api, ['l1_a'], {
      signal: controller.signal,
      onProgress: vi.fn(),
      sleep: noSleep
    })

    expect(job).toBeUndefined()
    expect(api.cancel).toHaveBeenCalledExactlyOnceWith('job1')
  })

  it('deletes a job whose start returned after Cancel', async () => {
    const controller = new AbortController()
    const api = fakeApi(jobAt(0), [jobAt(100)])
    api.start = vi.fn(async () => {
      controller.abort()
      return jobAt(0)
    })

    const job = await runZipJob(api, ['l1_a'], {
      signal: controller.signal,
      onProgress: vi.fn(),
      sleep: noSleep
    })

    expect(job).toBeUndefined()
    expect(api.cancel).toHaveBeenCalledExactlyOnceWith('job1')
    expect(api.step).not.toHaveBeenCalled()
  })
})

describe('progressPercent', () => {
  const progress = { bytesDone: 0, bytesTotal: 0, entriesDone: 0, entriesTotal: 0, finished: false }

  it('counts bytes', () => {
    expect(progressPercent({ ...progress, bytesDone: 25, bytesTotal: 200 })).toBe(12)
  })

  it('counts entries when there are no bytes', () => {
    expect(progressPercent({ ...progress, entriesDone: 3, entriesTotal: 4 })).toBe(75)
  })

  it('is 0 for an empty job and 100 for a finished one', () => {
    expect(progressPercent(progress)).toBe(0)
    expect(progressPercent({ ...progress, finished: true })).toBe(100)
  })
})
