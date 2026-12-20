import request from '@common/helpers/request'
import { type DriveUser } from '@pages/Drives/DriveTypes'
import { keepPreviousData, useQuery } from '@tanstack/react-query'

/** Finds users by login, name or email for a drive's access rules; searches only once some text is typed. */
export default function useSearchDriveUsers(search: string) {
  const { data, isFetching } = useQuery({
    refetchOnWindowFocus: false,
    enabled: search.trim() !== '',
    placeholderData: keepPreviousData,
    queryKey: ['drives/users', search],
    queryFn: async ({ signal }) =>
      request<{ users: DriveUser[] }>({
        action: 'drives/users',
        method: 'GET',
        queryParam: { search },
        signal
      })
  })

  return { users: data?.data.users ?? [], isFetching }
}
