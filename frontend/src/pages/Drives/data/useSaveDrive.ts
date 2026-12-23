import request from '@common/helpers/request'
import { type Drive, type DriveSavePayload } from '@pages/Drives/DriveTypes'
import { useMutation, useQueryClient } from '@tanstack/react-query'

/** Creates or changes a drive; the server tests the connection first. */
export default function useSaveDrive() {
  const queryClient = useQueryClient()
  const { mutateAsync, isPending } = useMutation({
    mutationFn: async (payload: DriveSavePayload) =>
      request<Drive>({ action: 'drives/save', data: payload }),
    onSuccess: () => queryClient.invalidateQueries({ queryKey: ['fetch_drives'] })
  })

  return { saveDrive: mutateAsync, isSaving: isPending }
}
