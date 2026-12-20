import { __ } from '@common/helpers/i18nwrap'
import { type Response } from '@common/helpers/request'
import { resolveNotification } from '@common/notificationInstance'

/** Shows the server's message for a failed answer; tells whether the answer was a success. */
export default function notifyFailure(response: Response<unknown>): boolean {
  if (response.code === 'SUCCESS') {
    return true
  }

  resolveNotification().error({
    message: response.message ?? __('Something went wrong. Please try again.')
  })
  return false
}
