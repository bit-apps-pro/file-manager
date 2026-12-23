import { type Response } from '@common/helpers/request'

const LOGIN_ERROR_CODES = [
  'NOT_AUTHORIZED',
  'rest_cookie_invalid_nonce',
  'rest_not_logged_in',
  'rest_forbidden'
]

const LOGIN_HTTP_STATUSES = [401, 403]

/** Tells whether a failed answer means the login is gone, as after a restore puts back an older users table. */
export default function isLoginLost(response: Response<unknown> | null): boolean {
  if (response === null || response.code === 'SUCCESS') {
    return false
  }

  const status = (response.data as { status?: unknown } | null | undefined)?.status

  return (
    LOGIN_ERROR_CODES.includes(String(response.code)) || LOGIN_HTTP_STATUSES.includes(Number(status))
  )
}
