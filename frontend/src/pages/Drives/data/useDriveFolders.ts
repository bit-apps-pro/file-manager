import { __ } from '@common/helpers/i18nwrap'
import request from '@common/helpers/request'
import { type DriveFolder } from '@pages/Drives/DriveTypes'
import { useQuery } from '@tanstack/react-query'

interface FolderQuery {
  id: number
  parent?: string
  driveId?: string
}

/** Lists the start folder choices of a sign-in drive, or the folders inside the given parent. */
export default function useDriveFolders({ id, parent, driveId }: FolderQuery) {
  const { data, isLoading, isError } = useQuery({
    refetchOnWindowFocus: false,
    queryKey: ['drives/folders', id, parent, driveId],
    queryFn: async ({ signal }) =>
      request<{ folders: DriveFolder[] }>({
        action: 'drives/folders',
        method: 'GET',
        queryParam: { id, ...(parent && { parent }), ...(driveId && { driveId }) },
        signal
      })
  })
  const failed = isError || data?.code === 'ERROR'

  return {
    isLoading,
    folders: data?.data.folders ?? [],
    errorMessage: failed
      ? (data?.message ?? __('The folders could not be loaded. Please try again.'))
      : ''
  }
}
