// eslint-disable-next-line @typescript-eslint/ban-ts-comment
// @ts-ignore
const serverVariables = typeof window.bitapps_fm === 'undefined' ? {} : window.bitapps_fm
const options = serverVariables?.options ?? {}

/** Returns a value the server localized into `window.bitapps_fm`, or the fallback when it is missing. */
export function getServerVariable(key: string, fallback?: unknown) {
  if (!(key in serverVariables) || !serverVariables[key]) {
    console.error('🚥🚥🚥 Missing server variable: ', key) // eslint-disable-line no-console
    return fallback
  }
  return serverVariables[key]
}

/** Returns one elFinder option the server localized, or the fallback when it is missing. */
export function getOptionVariable(key: string, fallback?: unknown) {
  if (!(key in options) || options[key] === undefined || options[key] === null) {
    console.error('🚥🚥🚥 Missing option: ', key) // eslint-disable-line no-console
    return fallback
  }
  return options[key]
}
