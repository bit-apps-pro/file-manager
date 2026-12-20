import { type Mock, afterEach, beforeEach, describe, expect, it, vi } from 'vitest'

import registerZipJobDownload, {
  type CommandDeferred,
  type DownloadCommand,
  type ElFinderFile,
  type ZipJobFinder,
  needsZipJob
} from './zipJobDownloadCommand'

vi.mock('@config/serverVariables', () => ({
  getServerVariable: (_key: string, fallback: unknown) => fallback
}))

type FakeDeferred = CommandDeferred & { state: () => 'pending' | 'resolved' | 'rejected' }

type Answer = Record<string, unknown> | 'hang'

const AJAX_URL = 'https://example.test/wp-admin/admin-ajax.php'
const FILES: Record<string, ElFinderFile> = {
  f1: { hash: 'f1', mime: 'text/plain' },
  f2: { hash: 'f2', mime: 'image/png' },
  d1: { hash: 'd1', mime: 'directory' }
}

/** Returns a minimal jQuery Deferred stand-in. */
function fakeDeferred(): FakeDeferred {
  let state: 'pending' | 'resolved' | 'rejected' = 'pending'
  const done: Array<() => unknown> = []
  const fail: Array<() => unknown> = []
  const deferred: FakeDeferred = {
    resolve: () => {
      state = 'resolved'
      done.forEach(callback => callback())
    },
    reject: () => {
      state = 'rejected'
      fail.forEach(callback => callback())
    },
    done: callback => {
      if (state === 'resolved') callback()
      else done.push(callback)
      return deferred
    },
    fail: callback => {
      if (state === 'rejected') callback()
      else fail.push(callback)
      return deferred
    },
    state: () => state
  }
  return deferred
}

/** Returns a job answer with the given bytes done out of 100. */
function jobAnswer(bytesDone: number): Record<string, unknown> {
  return {
    status: 'success',
    code: 'SUCCESS',
    data: {
      id: 'job1',
      status: bytesDone >= 100 ? 'finished' : 'running',
      zipName: 'photos.zip',
      progress: {
        bytesDone,
        bytesTotal: 100,
        entriesDone: 0,
        entriesTotal: 2,
        finished: bytesDone >= 100
      }
    }
  }
}

/** Returns an error answer with the given code. */
function errorAnswer(code: string, message: string): Record<string, unknown> {
  return { status: 'error', code, message }
}

/** Stubs fetch with answers per zip job route, in order; 'hang' waits until the request is aborted. */
function stubRoutes(answers: Record<string, Answer[]>) {
  const fetchSpy = vi.fn(async (_url: string, init: RequestInit) => {
    const route = String((init.body as URLSearchParams).get('action')).replace(
      /^bitapps_fm_zip-job\/(front\/)?/,
      ''
    )
    const answer = answers[route]?.shift() ?? { status: 'success', code: 'SUCCESS', data: {} }
    if (answer === 'hang') {
      return new Promise<Response>((_resolve, reject) => {
        init.signal?.addEventListener('abort', () => reject(new DOMException('Aborted', 'AbortError')))
      })
    }
    return new Response(JSON.stringify(answer))
  })
  vi.stubGlobal('fetch', fetchSpy)
  return fetchSpy
}

/** Returns the zip job routes fetch was called with, in order. */
function calledRoutes(fetchSpy: ReturnType<typeof stubRoutes>): string[] {
  return fetchSpy.mock.calls.map(([, init]) => String((init.body as URLSearchParams).get('action')))
}

/** Returns a fake elFinder instance. */
function fakeFinder(action = 'bitapps_fm_connector') {
  return {
    options: { url: AJAX_URL },
    customData: { action, nonce: 'n1' },
    notify: vi.fn(),
    error: vi.fn(),
    trigger: vi.fn(),
    isCommandEnabled: vi.fn(() => true),
    pauseUnloadCheck: vi.fn()
  } satisfies ZipJobFinder
}

let directExec: Mock<(select?: unknown, options?: unknown) => CommandDeferred>
let clickedLinks: Array<{ href: string; download: string }>

/** Builds the (wrapped) download command the way elFinder does. */
function buildCommand(fm: ZipJobFinder): DownloadCommand {
  const command = {
    fm,
    files: (hashes: string[]) => hashes.map(hash => FILES[hash]),
    hashes: (select?: unknown) => select as string[]
  } as DownloadCommand
  const { commands } = (
    window as unknown as { elFinder: { prototype: { commands: Record<string, () => void> } } }
  ).elFinder.prototype
  commands.download.call(command)
  return command
}

/** Waits until the command's result is settled. */
async function settled(result: CommandDeferred): Promise<void> {
  await vi.waitFor(() => expect((result as FakeDeferred).state()).not.toBe('pending'))
}

beforeEach(() => {
  directExec = vi.fn(() => {
    const result = fakeDeferred()
    result.resolve()
    return result
  })
  vi.stubGlobal('jQuery', { Deferred: fakeDeferred })
  vi.stubGlobal('elFinder', {
    prototype: {
      commands: {
        download: function directDownloadCommand(this: DownloadCommand) {
          this.exec = directExec
        }
      }
    }
  })
  clickedLinks = []
  vi.spyOn(HTMLAnchorElement.prototype, 'click').mockImplementation(function recordClick(
    this: HTMLAnchorElement
  ) {
    clickedLinks.push({ href: this.href, download: this.download })
  })
  registerZipJobDownload()
})

afterEach(() => {
  vi.unstubAllGlobals()
  vi.restoreAllMocks()
})

describe('needsZipJob', () => {
  it('keeps a single file direct', () => {
    expect(needsZipJob([FILES.f1])).toBe(false)
  })

  it('zips a folder or several files', () => {
    expect(needsZipJob([FILES.d1])).toBe(true)
    expect(needsZipJob([FILES.f1, FILES.f2])).toBe(true)
  })
})

describe('registerZipJobDownload', () => {
  it('keeps the direct download for a single file', () => {
    const fetchSpy = stubRoutes({})
    const command = buildCommand(fakeFinder())

    command.exec(['f1'], { opt: 1 })

    expect(directExec).toHaveBeenCalledWith(['f1'], { opt: 1 })
    expect(fetchSpy).not.toHaveBeenCalled()
  })

  it('keeps the direct download when elFinder has zipdl disabled', () => {
    const fetchSpy = stubRoutes({})
    const fm = fakeFinder()
    fm.isCommandEnabled = vi.fn(() => false)

    buildCommand(fm).exec(['d1'])

    expect(fm.isCommandEnabled).toHaveBeenCalledWith('zipdl', 'd1')
    expect(directExec).toHaveBeenCalled()
    expect(fetchSpy).not.toHaveBeenCalled()
  })

  it('keeps the direct download when the connector action is unknown', () => {
    const fetchSpy = stubRoutes({})

    buildCommand(fakeFinder('other_action')).exec(['d1'])

    expect(directExec).toHaveBeenCalled()
    expect(fetchSpy).not.toHaveBeenCalled()
  })

  it('zips a folder in steps, shows progress, then saves the zip', async () => {
    const fetchSpy = stubRoutes({ start: [jobAnswer(0)], step: [jobAnswer(50), jobAnswer(100)] })
    const fm = fakeFinder()

    const result = buildCommand(fm).exec(['d1'])
    await settled(result)

    expect((result as FakeDeferred).state()).toBe('resolved')
    expect(directExec).not.toHaveBeenCalled()
    expect(calledRoutes(fetchSpy)).toEqual([
      'bitapps_fm_zip-job/start',
      'bitapps_fm_zip-job/step',
      'bitapps_fm_zip-job/step'
    ])
    expect(fm.notify).toHaveBeenNthCalledWith(
      1,
      expect.objectContaining({ type: 'zipdl', cnt: 1, progress: 0 })
    )
    expect(fm.notify).toHaveBeenCalledWith(
      expect.objectContaining({ cnt: 0, progress: 50, msg: 'Preparing photos.zip (50%)' })
    )
    expect(fm.notify).toHaveBeenLastCalledWith(expect.objectContaining({ cnt: -1 }))
    expect(clickedLinks).toHaveLength(1)
    const link = new URL(clickedLinks[0].href)
    expect(link.searchParams.get('action')).toBe('bitapps_fm_zip-job/download')
    expect(link.searchParams.get('id')).toBe('job1')
    expect(clickedLinks[0].download).toBe('photos.zip')
    expect(fm.trigger).toHaveBeenCalledWith('download', { files: [FILES.d1] })
    expect(fm.error).not.toHaveBeenCalled()
  })

  it('uses the shortcode routes on the shortcode page', async () => {
    const fetchSpy = stubRoutes({ start: [jobAnswer(100)] })

    await settled(buildCommand(fakeFinder('bitapps_fm_connector_front')).exec(['f1', 'f2']))

    expect(calledRoutes(fetchSpy)).toEqual(['bitapps_fm_zip-job/front/start'])
    expect(new URL(clickedLinks[0].href).searchParams.get('action')).toBe(
      'bitapps_fm_zip-job/front/download'
    )
  })

  it.each(['NOT_SUPPORTED', 'MIXED_VOLUMES'])(
    'falls back to the direct download, silently, on %s',
    async code => {
      stubRoutes({ start: [errorAnswer(code, 'Use the normal download.')] })
      const fm = fakeFinder('bitapps_fm_connector_front')

      const result = buildCommand(fm).exec(['d1'], { opt: 1 })
      await settled(result)

      expect(directExec).toHaveBeenCalledWith(['d1'], { opt: 1 })
      expect((result as FakeDeferred).state()).toBe('resolved')
      expect(fm.error).not.toHaveBeenCalled()
      expect(fm.notify).toHaveBeenLastCalledWith(expect.objectContaining({ cnt: -1 }))
      expect(clickedLinks).toHaveLength(0)
    }
  )

  it('shows the server message and stops at any other error', async () => {
    const fetchSpy = stubRoutes({
      start: [jobAnswer(0)],
      step: [
        errorAnswer('NO_SPACE', 'There is not enough disk space to create the zip.'),
        jobAnswer(100)
      ]
    })
    const fm = fakeFinder()

    const result = buildCommand(fm).exec(['d1'])
    await settled(result)

    expect((result as FakeDeferred).state()).toBe('rejected')
    expect(fm.error).toHaveBeenCalledWith('There is not enough disk space to create the zip.')
    expect(calledRoutes(fetchSpy)).toEqual(['bitapps_fm_zip-job/start', 'bitapps_fm_zip-job/step'])
    expect(directExec).not.toHaveBeenCalled()
    expect(clickedLinks).toHaveLength(0)
  })

  it('on Cancel sends the cancel request, stops stepping and shows no error', async () => {
    const fetchSpy = stubRoutes({ start: [jobAnswer(0)], step: ['hang'] })
    const fm = fakeFinder()

    const result = buildCommand(fm).exec(['d1'])
    await vi.waitFor(() => expect(calledRoutes(fetchSpy)).toContain('bitapps_fm_zip-job/step'))
    const { cancel } = fm.notify.mock.calls[0][0] as { cancel: () => void }
    cancel()
    await settled(result)

    expect((result as FakeDeferred).state()).toBe('resolved')
    expect(calledRoutes(fetchSpy)).toEqual([
      'bitapps_fm_zip-job/start',
      'bitapps_fm_zip-job/step',
      'bitapps_fm_zip-job/cancel'
    ])
    expect((fetchSpy.mock.calls[2][1].body as URLSearchParams).get('id')).toBe('job1')
    expect(fm.error).not.toHaveBeenCalled()
    expect(clickedLinks).toHaveLength(0)
  })

  it('wraps the command only once when elFinder is set up again', async () => {
    registerZipJobDownload()
    const fetchSpy = stubRoutes({ start: [errorAnswer('NOT_SUPPORTED', 'Use the normal download.')] })

    await settled(buildCommand(fakeFinder()).exec(['d1']))

    expect(calledRoutes(fetchSpy)).toEqual(['bitapps_fm_zip-job/start'])
    expect(directExec).toHaveBeenCalledTimes(1)
  })
})
