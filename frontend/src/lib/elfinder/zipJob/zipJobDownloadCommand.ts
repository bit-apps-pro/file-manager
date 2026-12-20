import { __, sprintf } from '@common/helpers/i18nwrap'

import { progressPercent, runZipJob } from './runZipJob'
import {
  ZIP_JOB_ERROR,
  type ZipJob,
  type ZipJobApi,
  ZipJobError,
  createZipJobApi,
  hasZipJobCode,
  zipJobFailure
} from './zipJobClient'

const FOLDER_MIME = 'directory'
const MIN_FILES_FOR_ZIP = 2
const NOTIFY_TYPE = 'zipdl'

export interface ElFinderFile {
  hash: string
  mime: string
}

/** The jQuery Deferred that elFinder expects from a command's exec(). */
export interface CommandDeferred {
  resolve: () => unknown
  reject: () => unknown
  done: (callback: () => unknown) => CommandDeferred
  fail: (callback: () => unknown) => CommandDeferred
}

/** The parts of the elFinder instance the zip job flow uses. */
export interface ZipJobFinder {
  options: { url: string }
  customData: Record<string, unknown>
  notify: (options: Record<string, unknown>) => unknown
  error: (message: string) => unknown
  trigger: (event: string, data: Record<string, unknown>) => unknown
  isCommandEnabled: (name: string, hash?: string) => boolean
  pauseUnloadCheck?: (state: boolean) => unknown
}

/** The parts of elFinder's `download` command instance that the wrapper uses. */
export interface DownloadCommand {
  fm: ZipJobFinder
  exec: (select?: unknown, options?: unknown) => CommandDeferred
  files: (hashes: string[]) => ElFinderFile[]
  hashes: (select?: unknown) => string[]
}

type CommandConstructor = (this: DownloadCommand) => void

type ZipJobOutcome = 'saved' | 'cancelled' | 'unsupported'

interface ProgressNotice {
  update: (job: ZipJob) => void
  close: () => void
}

type WindowWithElFinder = typeof window & {
  elFinder?: { prototype: { commands: Record<string, CommandConstructor | undefined> } }
  jQuery: { Deferred: () => CommandDeferred }
}

const wrappedCommands = new WeakSet<CommandConstructor>()

let noticeCount = 0

/** Tells whether a selection is zipped on the server: any folder, or several files. A single file stays direct. */
export function needsZipJob(files: ElFinderFile[]): boolean {
  return files.length >= MIN_FILES_FOR_ZIP || files.some(file => file.mime === FOLDER_MIME)
}

/** Returns the zip job client for the connector elFinder talks to, or undefined when it is not the plugin's. */
function finderZipJobApi(fm: ZipJobFinder): ZipJobApi | undefined {
  const { action, nonce } = fm.customData

  return typeof action === 'string' && typeof nonce === 'string'
    ? createZipJobApi({ url: fm.options.url, action, nonce })
    : undefined
}

/** Shows elFinder's progress notice with a Cancel button and returns its update and close actions. */
function openProgressNotice(fm: ZipJobFinder, onCancel: () => void): ProgressNotice {
  noticeCount += 1
  const notice = { type: NOTIFY_TYPE, id: `zipjob-${noticeCount}`, hideCnt: true }
  let shownPercent = 0

  fm.notify({ ...notice, cnt: 1, progress: 0, msg: __('Preparing the zip download'), cancel: onCancel })

  return {
    update: job => {
      const percent = progressPercent(job.progress)
      // elFinder adds each `progress` value to the bar, so send only the change.
      fm.notify({
        ...notice,
        cnt: 0,
        progress: percent - shownPercent,
        msg: `${sprintf(__('Preparing %s'), job.zipName)} (${percent}%)`
      })
      shownPercent = percent
    },
    close: () => {
      fm.notify({ ...notice, cnt: -1 })
    }
  }
}

/** Lets the browser save the URL as a file, through a hidden link, without leaving the page. */
function saveFile(fm: ZipJobFinder, url: string, fileName: string): void {
  const link = document.createElement('a')
  link.href = url
  link.download = fileName
  link.hidden = true
  document.body.append(link)
  fm.pauseUnloadCheck?.(true)
  link.click()
  link.remove()
}

/** Builds the zip on the server with progress and Cancel, then saves it; tells how the flow ended. */
async function zipAndSave(
  fm: ZipJobFinder,
  api: ZipJobApi,
  files: ElFinderFile[]
): Promise<ZipJobOutcome> {
  const controller = new AbortController()
  const notice = openProgressNotice(fm, () => controller.abort())

  let job: ZipJob | undefined
  try {
    job = await runZipJob(
      api,
      files.map(file => file.hash),
      { signal: controller.signal, onProgress: notice.update }
    )
  } catch (error) {
    notice.close()
    if (isDirectDownloadCase(error)) return 'unsupported'
    throw error
  }
  if (!job) return 'cancelled'

  notice.close()
  saveFile(fm, api.downloadUrl(job.id), job.zipName)
  fm.trigger('download', { files })

  return 'saved'
}

/** Runs the zip job flow as an elFinder command result; falls back to the direct download where jobs are not supported. */
function downloadThroughZipJob(
  fm: ZipJobFinder,
  api: ZipJobApi,
  files: ElFinderFile[],
  directDownload: () => CommandDeferred
): CommandDeferred {
  const result = (window as WindowWithElFinder).jQuery.Deferred()

  zipAndSave(fm, api, files).then(
    outcome => {
      if (outcome !== 'unsupported') {
        result.resolve()
        return
      }
      directDownload()
        .done(() => result.resolve())
        .fail(() => result.reject())
    },
    error => {
      fm.error(error instanceof ZipJobError ? error.message : zipJobFailure().message)
      result.reject()
    }
  )

  return result
}

/** Runs the zip job flow for folders and multi-file selections, and elFinder's own download otherwise. */
function execDownload(
  command: DownloadCommand,
  directDownload: () => CommandDeferred,
  select: unknown
): CommandDeferred {
  const { fm } = command
  const files = command.files(command.hashes(select))
  const api = finderZipJobApi(fm)

  if (!api || !needsZipJob(files) || !fm.isCommandEnabled('zipdl', files[0]?.hash))
    return directDownload()

  return downloadThroughZipJob(fm, api, files, directDownload)
}

/**
 * Wraps elFinder's `download` command, before elFinder starts, so folder and multi-file downloads are zipped by the
 * server's background job. Toolbar, context menu, shortcut and enable rules stay elFinder's own.
 */
export default function registerZipJobDownload(): void {
  const commands = (window as WindowWithElFinder).elFinder?.prototype.commands
  const directCommand = commands?.download
  if (!commands || !directCommand || wrappedCommands.has(directCommand)) return

  /** Builds elFinder's download command, then routes its exec() through the zip job flow. */
  function zipJobDownloadCommand(this: DownloadCommand): void {
    directCommand?.call(this)
    const directExec = this.exec
    this.exec = (select, options) =>
      execDownload(this, () => directExec.call(this, select, options), select)
  }

  zipJobDownloadCommand.prototype = directCommand.prototype
  wrappedCommands.add(zipJobDownloadCommand)
  commands.download = zipJobDownloadCommand
}

/** Tells whether the server asks for elFinder's own zip download: unsupported storage or guest, or files from several storages. */
function isDirectDownloadCase(error: unknown): boolean {
  return (
    hasZipJobCode(error, ZIP_JOB_ERROR.NOT_SUPPORTED) ||
    hasZipJobCode(error, ZIP_JOB_ERROR.MIXED_VOLUMES)
  )
}
