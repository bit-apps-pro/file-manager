import request from '@common/helpers/request'
import { type FetchDrivesType } from '@pages/Drives/DriveTypes'
import { useQuery } from '@tanstack/react-query'

/** Loads every drive with the services, roles and commands the drives screen offers. */
export default function useFetchDrives() {
  const { data, isLoading, refetch } = useQuery({
    refetchOnWindowFocus: false,
    queryKey: ['fetch_drives'],
    queryFn: async () => request<FetchDrivesType>({ action: 'drives/get', method: 'GET' })
  })

  return {
    isLoading,
    refetch,
    drives: data?.data.drives ?? [],
    services: data?.data.services ?? [],
    roles: data?.data.roles ?? [],
    commands: data?.data.commands ?? [],
    users: data?.data.users ?? [],
    redirectUrl: data?.data.redirectUrl ?? ''
  }
}
