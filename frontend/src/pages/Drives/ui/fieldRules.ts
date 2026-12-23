import { __ } from '@common/helpers/i18nwrap'

/** Same limit as StorageFactory::MAX_SECRET_LENGTH on the server. */
export const MAX_SECRET_LENGTH = 256

const ENDPOINT_SCHEMES = ['http:', 'https:']

/** Tells whether the value is an http or https address with a host; one-word hosts such as "minio" are fine. */
function isEndpoint(value: string): boolean {
  try {
    const { protocol, hostname } = new URL(value)
    return ENDPOINT_SCHEMES.includes(protocol) && hostname !== ''
  } catch {
    return false
  }
}

/** Form rule for an address field, matching the server check: a full http or https address. */
export const addressRule = {
  validator: (_rule: unknown, value: string | undefined) =>
    !value || isEndpoint(value)
      ? Promise.resolve()
      : Promise.reject(new Error(__('Type a full address, like https://example.com.')))
}
