import request from '@common/helpers/request'
import { type Drive } from '@pages/Drives/DriveTypes'
import { useMutation, useQueryClient } from '@tanstack/react-query'

/** Turns a drive on (after a new connection test) or off. */
export default function useToggleDrive() {
  const queryClient = useQueryClient()
  const { mutateAsync, isPending } = useMutation({
    mutationFn: async ({ id, enabled }: { id: number; enabled: boolean }) =>
      request<Drive>({ action: 'drives/toggle', data: { id, enabled } }),
    onSuccess: () => queryClient.invalidateQueries({ queryKey: ['fetch_drives'] })
  })

  return { toggleDrive: mutateAsync, isToggling: isPending }
}
