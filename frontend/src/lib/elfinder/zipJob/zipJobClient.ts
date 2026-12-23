import { __ } from '@common/helpers/i18nwrap'

export type ZipJobRoute = 'start' | 'step' | 'cancel' | 'download'

export interface ZipJobProgress {
  bytesDone: number
  bytesTotal: number
  entriesDone: number
  entriesTotal: number
  finished: boolean
}

export interface ZipJob {
  id: string
  status: string
  zipName: string
  progress: ZipJobProgress
}

/** The admin-ajax URL and the connector's `action` and `nonce`, as elFinder sends them. */
export interface ConnectorEndpoint {
  url: string
  action: string
  nonce: string
}

export interface ZipJobApi {
  start: (targets: string[]) => Promise<ZipJob>
  step: (id: string, signal?: AbortSignal) => Promise<ZipJob>
  cancel: (id: string) => Promise<void>
  downloadUrl: (id: string) => string
}

export const ZIP_JOB_ERROR = {
  NOT_SUPPORTED: 'NOT_SUPPORTED',
  MIXED_VOLUMES: 'MIXED_VOLUMES',
  BUSY: 'BUSY',
  BAD_ANSWER: 'BAD_ANSWER'
} as const

interface ApiAnswer {
  status?: string
  code?: string
  message?: string
  data?: unknown
}

/** A failed zip job request: the server's error `code` and its translated `message`. */
export class ZipJobError extends Error {
  /** Keeps the server's error code next to the message. */
  constructor(
    readonly code: string,
    message: string
  ) {
    super(message)
    this.name = 'ZipJobError'
  }
}

/** Matches the connector action of either twin: `<prefix>connector` or `<prefix>connector_front`. */
const CONNECTOR_ACTION = /^(?<prefix>.+)connector(?<frontend>_front)?$/

/** Tells whether an error is a zip job error with the given code. */
export function hasZipJobCode(error: unknown, code: string): boolean {
  return error instanceof ZipJobError && error.code === code
}

/** Returns the zip job action prefix of the same twin (admin or shortcode) as the connector action, if it is one. */
function zipJobActionPrefix(connectorAction: string): string | undefined {
  const groups = CONNECTOR_ACTION.exec(connectorAction)?.groups

  return groups && `${groups.prefix}zip-job/${groups.frontend ? 'front/' : ''}`
}

/** Returns the zip job action of the same twin (admin or shortcode) as the connector action, if it is one. */
export function zipJobAction(connectorAction: string, route: ZipJobRoute): string | undefined {
  const prefix = zipJobActionPrefix(connectorAction)

  return prefix && prefix + route
}

/** Returns the generic failure, for a lost connection or an answer that carries no server message. */
export function zipJobFailure(): ZipJobError {
  return new ZipJobError(ZIP_JOB_ERROR.BAD_ANSWER, __('The zip could not be created. Please try again.'))
}

/** Reads a JSON answer and returns its `data`, or throws its error code and message. */
async function readAnswer(response: Response): Promise<unknown> {
  let answer: ApiAnswer
  try {
    answer = (await response.json()) as ApiAnswer
  } catch {
    throw zipJobFailure()
  }
  if (answer?.status !== 'success') {
    throw answer?.code && answer.message ? new ZipJobError(answer.code, answer.message) : zipJobFailure()
  }

  return answer.data
}

/** Posts a form to admin-ajax and returns the answer's `data`; a lost connection becomes the generic failure. */
async function postForm(url: string, body: URLSearchParams, signal?: AbortSignal): Promise<unknown> {
  let response: Response
  try {
    response = await fetch(url, { method: 'POST', body, credentials: 'same-origin', signal })
  } catch (error) {
    if (signal?.aborted) throw error
    throw zipJobFailure()
  }

  return readAnswer(response)
}

/** Checks that an answer's data has the job fields the flow reads. */
function toZipJob(data: unknown): ZipJob {
  const job = data as Partial<ZipJob> | undefined
  if (typeof job?.id !== 'string' || typeof job.progress?.finished !== 'boolean') throw zipJobFailure()

  return job as ZipJob
}

/** Creates the client of the zip job routes of the connector's twin, or undefined for an unknown action. */
export function createZipJobApi({ url, action, nonce }: ConnectorEndpoint): ZipJobApi | undefined {
  const prefix = zipJobActionPrefix(action)
  if (!prefix) return undefined

  const routeAction = (route: ZipJobRoute) => prefix + route

  const post = (route: ZipJobRoute, body: URLSearchParams, signal?: AbortSignal) => {
    body.set('action', routeAction(route))
    body.set('nonce', nonce)

    return postForm(url, body, signal)
  }

  return {
    start: async targets => {
      const body = new URLSearchParams()
      targets.forEach(hash => body.append('targets[]', hash))

      return toZipJob(await post('start', body))
    },
    step: async (id, signal) => toZipJob(await post('step', new URLSearchParams({ id }), signal)),
    cancel: async id => {
      await post('cancel', new URLSearchParams({ id }))
    },
    downloadUrl: id => {
      const link = new URL(url, window.location.href)
      link.searchParams.set('action', routeAction('download'))
      link.searchParams.set('id', id)
      link.searchParams.set('nonce', nonce)

      return link.toString()
    }
  }
}
