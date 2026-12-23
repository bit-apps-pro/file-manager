import { afterEach, describe, expect, it, vi } from 'vitest'

import { ZipJobError, createZipJobApi, zipJobAction } from './zipJobClient'

vi.mock('@config/serverVariables', () => ({
  getServerVariable: (_key: string, fallback: unknown) => fallback
}))

const AJAX_URL = 'https://example.test/wp-admin/admin-ajax.php'
const JOB = {
  id: 'abc123',
  status: 'running',
  zipName: 'photos.zip',
  progress: { bytesDone: 0, bytesTotal: 10, entriesDone: 0, entriesTotal: 2, finished: false }
}

/** Stubs fetch with one JSON answer and returns the spy. */
function answerWith(body: unknown) {
  const fetchSpy = vi.fn<typeof fetch>(async () => new Response(JSON.stringify(body)))
  vi.stubGlobal('fetch', fetchSpy)
  return fetchSpy
}

/** Returns the form body of the n-th fetch call. */
function sentForm(fetchSpy: ReturnType<typeof answerWith>, call = 0): URLSearchParams {
  return fetchSpy.mock.calls[call][1]?.body as URLSearchParams
}

const adminApi = () => createZipJobApi({ url: AJAX_URL, action: 'bitapps_fm_connector', nonce: 'n1' })

afterEach(() => {
  vi.unstubAllGlobals()
})

describe('zipJobAction', () => {
  it('uses the admin routes for the admin connector', () => {
    expect(zipJobAction('bitapps_fm_connector', 'start')).toBe('bitapps_fm_zip-job/start')
    expect(zipJobAction('bitapps_fm_connector', 'download')).toBe('bitapps_fm_zip-job/download')
  })

  it('uses the shortcode routes for the shortcode connector', () => {
    expect(zipJobAction('bitapps_fm_connector_front', 'step')).toBe('bitapps_fm_zip-job/front/step')
    expect(zipJobAction('bitapps_fm_connector_front', 'cancel')).toBe('bitapps_fm_zip-job/front/cancel')
  })

  it('knows no route for an action that is not a connector', () => {
    expect(zipJobAction('something_else', 'start')).toBeUndefined()
    expect(createZipJobApi({ url: AJAX_URL, action: 'something_else', nonce: 'n1' })).toBeUndefined()
  })
})

describe('createZipJobApi', () => {
  it('posts the targets, action and nonce to start a job', async () => {
    const fetchSpy = answerWith({ status: 'success', code: 'SUCCESS', data: JOB })

    await expect(adminApi()?.start(['l1_a', 'l1_b'])).resolves.toEqual(JOB)

    expect(fetchSpy.mock.calls[0][0]).toBe(AJAX_URL)
    expect(fetchSpy.mock.calls[0][1]?.method).toBe('POST')
    const form = sentForm(fetchSpy)
    expect(form.getAll('targets[]')).toEqual(['l1_a', 'l1_b'])
    expect(form.get('action')).toBe('bitapps_fm_zip-job/start')
    expect(form.get('nonce')).toBe('n1')
  })

  it('posts the job id to the shortcode step and cancel routes', async () => {
    const fetchSpy = answerWith({ status: 'success', code: 'SUCCESS', data: JOB })
    const api = createZipJobApi({ url: AJAX_URL, action: 'bitapps_fm_connector_front', nonce: 'p1' })

    await api?.step('abc123')
    await api?.cancel('abc123')

    expect(sentForm(fetchSpy, 0).get('action')).toBe('bitapps_fm_zip-job/front/step')
    expect(sentForm(fetchSpy, 0).get('id')).toBe('abc123')
    expect(sentForm(fetchSpy, 1).get('action')).toBe('bitapps_fm_zip-job/front/cancel')
    expect(sentForm(fetchSpy, 1).get('nonce')).toBe('p1')
  })

  it('builds an encoded download URL that keeps the URL query', () => {
    const api = createZipJobApi({
      url: `${AJAX_URL}?lang=de`,
      action: 'bitapps_fm_connector',
      nonce: 'a&b'
    })
    const link = new URL(api?.downloadUrl('abc 123') ?? '')

    expect(link.origin + link.pathname).toBe(AJAX_URL)
    expect(link.searchParams.get('lang')).toBe('de')
    expect(link.searchParams.get('action')).toBe('bitapps_fm_zip-job/download')
    expect(link.searchParams.get('id')).toBe('abc 123')
    expect(link.searchParams.get('nonce')).toBe('a&b')
  })

  it('throws the server code and message of an error answer', async () => {
    answerWith({ status: 'error', code: 'NOT_SUPPORTED', message: 'Use the normal download.' })

    const error = await adminApi()
      ?.start(['l1_a'])
      .catch((e: unknown) => e)

    expect(error).toBeInstanceOf(ZipJobError)
    expect(error).toMatchObject({ code: 'NOT_SUPPORTED', message: 'Use the normal download.' })
  })

  it('throws the server message of a bad nonce answer', async () => {
    answerWith({
      status: 'error',
      code: 'INVALID_NONCE',
      message: 'Token expired. please reload the page'
    })

    await expect(adminApi()?.step('abc123')).rejects.toMatchObject({ code: 'INVALID_NONCE' })
  })

  it('throws the generic failure for an answer that is not JSON', async () => {
    vi.stubGlobal(
      'fetch',
      vi.fn(async () => new Response('<html>Fatal error</html>'))
    )

    await expect(adminApi()?.step('abc123')).rejects.toMatchObject({
      code: 'BAD_ANSWER',
      message: 'The zip could not be created. Please try again.'
    })
  })

  it('throws the generic failure when the connection is lost', async () => {
    vi.stubGlobal(
      'fetch',
      vi.fn(async () => {
        throw new TypeError('Failed to fetch')
      })
    )

    await expect(adminApi()?.step('abc123')).rejects.toMatchObject({ code: 'BAD_ANSWER' })
  })

  it('keeps an abort as an abort', async () => {
    const controller = new AbortController()
    controller.abort()
    vi.stubGlobal(
      'fetch',
      vi.fn(async () => {
        throw new DOMException('Aborted', 'AbortError')
      })
    )

    await expect(adminApi()?.step('abc123', controller.signal)).rejects.toMatchObject({
      name: 'AbortError'
    })
  })
})
