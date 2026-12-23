import { sleep } from '@common/helpers/globalHelpers'

const DOWNLOAD_GAP_MS = 1500

/** Lets the browser save the URL as a file through a hidden link, without leaving the page. */
export function openDownload(url: string): void {
  const link = document.createElement('a')
  link.href = url
  link.download = ''
  link.hidden = true
  document.body.append(link)
  link.click()
  link.remove()
}

/** Waits between two downloads, so the browser does not drop one of them. */
export function pause(): Promise<void> {
  return sleep(DOWNLOAD_GAP_MS)
}
