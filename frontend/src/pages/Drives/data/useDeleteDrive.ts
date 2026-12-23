import request from '@common/helpers/request'
import { useMutation, useQueryClient } from '@tanstack/react-query'

/** Removes a drive connection; files in the cloud stay. */
export default function useDeleteDrive() {
  const queryClient = useQueryClient()
  const { mutateAsync, isPending } = useMutation({
    mutationFn: async (id: number) => request<{ id: number }>({ action: 'drives/delete', data: { id } }),
    onSuccess: () => queryClient.invalidateQueries({ queryKey: ['fetch_drives'] })
  })

  return { deleteDrive: mutateAsync, isDeleting: isPending }
}
