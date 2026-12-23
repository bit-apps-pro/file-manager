import { __ } from '@common/helpers/i18nwrap'
import request from '@common/helpers/request'
import { resolveNotification } from '@common/notificationInstance'
import { useMutation } from '@tanstack/react-query'

/** Asks the server for a drive's sign-in address and sends the browser there; resolves false when it could not. */
export default function useConnectDrive() {
  const { mutateAsync, isPending } = useMutation({
    mutationFn: async (id: number) =>
      request<{ url: string }>({ action: 'drives/connect', data: { id } })
  })

  const signIn = (id: number) =>
    mutateAsync(id).then(response => {
      if (response.code === 'SUCCESS') {
        window.location.assign(response.data.url)
        return true
      }
      resolveNotification().error({
        message: response.message ?? __('Something went wrong. Please try again.')
      })
      return false
    })

  return { signIn, isConnecting: isPending }
}
